<?php

namespace App\Http\Controllers;

use App\Services\Journal;
use App\Services\Marking;
use App\Services\Marketplace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

class TerminalController extends Controller
{
    public function __construct(private Journal $journal, private Marking $marking) {}

    public function login(Request $request): array
    {
        $fields = $request->validate(['email' => 'required|email', 'password' => 'required|string|max:72']);
        $workers = DB::table('users')->where('email', $fields['email'])->where('role', 'worker')->whereNull('deleted_at');
        $worker = $workers->first();
        $invalidCredentials = 'Проверьте логин и пароль кладовщика.';
        abort_unless($worker && Hash::check($fields['password'], $worker->password), 401, $invalidCredentials);
        $token = Str::random(64);
        DB::table('terminal_tokens')->where('expires_at', '<=', now())->delete();

        $session = DB::transaction(function () use ($workers, $worker, $token, $invalidCredentials) {
            $current = $workers->where('id', $worker->id)->lockForUpdate()->first();
            abort_unless($current && $current->password === $worker->password, 401, $invalidCredentials);
            DB::table('terminal_tokens')->insert([
                'user_id' => $current->id,
                'digest' => hash('sha256', $token),
                'expires_at' => now()->addDays(7),
            ]);

            return ['token' => $token, 'worker' => $current->name, 'worker_id' => $current->id];
        }, 3);
        $this->journal->record([
            'description' => 'Вход на ТСД', 'actor_id' => $session['worker_id'],
            'actor' => $session['worker'], 'actor_role' => 'worker', 'outcome' => 'done',
        ]);
        return $session;
    }

    public function sheet(Request $request, int $number, Marketplace $marketplace): array
    {
        $worker = $this->workerId($request);
        $list = DB::table('picking_lists')->find($number);
        abort_unless($list, 404, 'Сборочный лист не найден.');
        abort_if($list->deleted_at, 410, 'Сборочный лист удалён менеджером.');
        $snapshots = collect(json_decode($list->snapshot ?? '[]', true, flags: JSON_THROW_ON_ERROR))->keyBy('id');
        $rows = DB::table('shipments as s')->join('marketplace_accounts as a', 'a.id', '=', 's.account_id')
            ->where('s.list_id', $number)->orderBy('s.id')
            ->get(['s.*', 'a.name as account', 'a.entity'])
            ->map(function ($row) use ($snapshots) {
                $snapshot = $snapshots->get($row->id, []);
                $row->account = $snapshot['account'] ?? $row->account;
                $row->entity = $snapshot['entity'] ?? $row->entity;
                $row->products = json_decode($row->products, true, flags: JSON_THROW_ON_ERROR);
                $row->code = "L{$row->list_id}-{$row->id}";
                return $row;
            });
        $this->journal->record([
            'description' => "ТСД загрузил сборочный лист №{$number}", 'actor_id' => $worker,
            'details' => ['Строк' => $rows->count()], 'outcome' => 'done',
        ]);
        return ['number' => $number, 'test_mode' => $marketplace->testMode(), 'rows' => $rows];
    }

    public function event(Request $request, Marketplace $marketplace): array
    {
        $worker = $this->workerId($request);
        $body = $request->validate([
            'id' => 'required|uuid',
            'shipment_id' => 'required|integer',
            'row_code' => 'required|string|max:100',
            'picking_revision' => 'sometimes|integer|min:0',
            'event' => 'required|in:working,complete,deferred,issue',
            'reason' => 'required_if:event,issue|nullable|in:Брак,Товар не найден',
            'scans' => 'required_if:event,complete|array|max:100',
            'scans.*.barcode' => 'required|string|max:50',
            'scans.*.mark' => 'nullable|string|max:512',
        ]);

        return DB::transaction(function () use ($body, $worker, $marketplace) {
            $query = DB::table('shipments')->where('id', $body['shipment_id']);
            if (DB::getDriverName() === 'sqlite') {
                // Reserve the write lock before reading the revision or calling Ozon.
                $query->update(['picking_revision' => DB::raw('picking_revision')]);
            }
            $row = $query->lockForUpdate()->first();
            abort_unless($row, 404, 'Строка не найдена.');
            abort_unless((int) $row->picking_revision === (int) ($body['picking_revision'] ?? 0), 409,
                'Менеджер изменил статус задания. Обновите лист и отсканируйте строку заново.');
            $existing = DB::table('picking_events')->where('id', $body['id'])->first();
            if ($existing) {
                abort_unless((int) $existing->worker_id === $worker && (int) $existing->shipment_id === (int) $row->id,
                    409, 'Идентификатор события уже используется.');
                return json_decode($existing->result, true, flags: JSON_THROW_ON_ERROR);
            }
            abort_unless($row->list_id && $body['row_code'] === "L{$row->list_id}-{$row->id}", 409, 'Строка относится к другому листу.');
            $allowed = $body['event'] === 'working' ? ['assigned', 'working', 'deferred'] : ['assigned', 'working'];
            abort_unless(in_array($row->status, $allowed, true), 409, 'Статус отправления изменился. Обновите лист.');

            $result = ['status' => $body['event']];
            $description = match ($body['event']) {
                'working' => 'ТСД открыл строку',
                'deferred' => 'Отправление отложено',
                'issue' => 'Проблема на складе: '.$body['reason'],
                'complete' => 'Отправление собрано',
            };
            if ($body['event'] === 'complete') {
                $result = $this->complete($body, $row, $marketplace, $worker);
                $description = match ($result['status']) {
                    'simulated' => 'Тестовый режим: запрос сборки записан в журнал',
                    'canceled' => 'Отправление отменено Ozon',
                    default => $description,
                };
            }

            $query->update([
                'status' => $result['status'],
                'issue' => $body['reason'] ?? null,
                'updated_at' => now(),
            ]);
            DB::table('picking_events')->insert([
                'id' => $body['id'],
                'shipment_id' => $row->id,
                'worker_id' => $worker,
                'description' => $description,
                'result' => json_encode($result, JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return $result;
        });
    }

    private function complete(array $body, object $row, Marketplace $marketplace, int $worker): array
    {
        $products = json_decode($row->products, true, flags: JSON_THROW_ON_ERROR);
        $scans = $body['scans'];
        $expected = [];
        $codes = [];
        $marks = [];
        foreach ($products as $product) {
            abort_if(!$product['barcode'], 422, 'Менеджеру нужно заполнить товарный штрихкод.');
            for ($unit = 0; $unit < $product['quantity']; $unit++) {
                $expected[] = $product;
            }
        }
        abort_unless(count($expected) === count($scans), 422, 'Отсканируйте все единицы товара.');
        foreach ($expected as $index => $product) {
            $scan = $scans[$index];
            abort_unless($scan['barcode'] === $product['barcode'], 422, 'Товарный штрихкод не совпадает.');
            if (($product['marked'] ?? null) !== false) {
                $mark = $scan['mark'] ?? '';
                $code = $this->markForProduct($mark, $product);
                abort_if(in_array($code, $codes, true), 422, 'Код маркировки уже отсканирован.');
                $codes[$index] = $code;
                $marks[$product['id']][] = $mark;
            }
        }
        $account = DB::table('marketplace_accounts')->find($row->account_id);
        try {
            if ($account->client_id !== 'demo') {
                $remote = $marketplace->shipment($account, $row->posting, $worker, $body['id']);
                $remoteStatus = $remote['result']['status'] ?? $remote['status'] ?? null;
                if ($remoteStatus === 'cancelled') {
                    return ['status' => 'canceled'];
                }
                abort_unless($remoteStatus === 'awaiting_packaging', 409, 'Ozon изменил статус отправления.');
            }
            $markingMessage = $codes === [] ? null : $this->marking->verify($account, $codes, $this->orderEntity($row, $account));
            $response = $marketplace->ship($account, $row->posting, $products, $body['id'], $worker, $marks);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            abort(502, 'Не удалось обработать запрос к Ozon или записать его в журнал.');
        }

        return [
            'status' => $response['outcome'] === 'simulated' ? 'simulated' : 'done',
            'outcome' => $response['outcome'],
            'marks_verified' => $codes !== [] && $account->client_id !== 'demo',
            'marking_message' => $markingMessage,
        ];
    }

    public function checkMark(Request $request): array
    {
        $this->workerId($request);
        $body = $request->validate([
            'shipment_id' => 'required|integer',
            'row_code' => 'required|string|max:100',
            'picking_revision' => 'required|integer|min:0',
            'unit' => 'required|integer|min:0|max:99',
            'mark' => 'required|string|max:512',
        ]);
        $row = $this->currentRow($body);
        abort_unless(in_array($row->status, ['assigned', 'working', 'deferred'], true), 409, 'Статус отправления изменился.');
        $index = (int) $body['unit'];
        foreach (json_decode($row->products, true, flags: JSON_THROW_ON_ERROR) as $product) {
            if ($index < $product['quantity']) {
                abort_if(($product['marked'] ?? null) === false, 422, 'Для этой единицы код маркировки не требуется.');
                $account = DB::table('marketplace_accounts')->find($row->account_id);
                $message = $this->marking->verify($account, [$body['unit'] => $this->markForProduct($body['mark'], $product)],
                    $this->orderEntity($row, $account));
                return ['demo' => $account->client_id === 'demo', 'marking_message' => $message];
            }
            $index -= $product['quantity'];
        }
        abort(422, 'Единица товара не найдена.');
    }

    private function markForProduct(string $mark, array $product): string
    {
        $code = Marking::identificationCode($mark);
        abort_unless(preg_match('/\A01([0-9]{14})21[^\x00-\x1f]{1,56}\z/', $code, $parts),
            422, 'Отсканируйте Data Matrix с GTIN товара.');
        $expectedGtin = (string) ($product['gtin'] ?? '');
        abort_if($expectedGtin !== '' && $expectedGtin !== $parts[1], 422, 'GTIN в Data Matrix не совпадает с GTIN товара.');
        return $code;
    }

    private function orderEntity(object $row, object $account): ?string
    {
        $snapshot = DB::table('picking_lists')->where('id', $row->list_id)->value('snapshot');
        $order = collect(json_decode($snapshot ?? '[]', true, flags: JSON_THROW_ON_ERROR))->firstWhere('id', $row->id);
        return filled($order['entity'] ?? null) ? $order['entity'] : $account->entity;
    }

    public function label(Request $request, Marketplace $marketplace): array
    {
        $worker = $this->workerId($request);
        $body = $request->validate([
            'shipment_id' => 'required|integer',
            'row_code' => 'required|string|max:100',
            'picking_revision' => 'required|integer|min:0',
        ]);
        $row = $this->currentRow($body);
        abort_unless($row->delivery === 'FBS' && in_array($row->status, ['done', 'simulated'], true),
            409, 'Этикетка доступна для завершённого отправления FBS.');
        $account = DB::table('marketplace_accounts')->find($row->account_id);
        try {
            if ($account->client_id !== 'demo') {
                $data = $marketplace->shipment($account, $row->posting, $worker);
                $status = $data['result']['status'] ?? $data['status'] ?? null;
                if ($status === 'cancelled') {
                    DB::table('shipments')->where('id', $row->id)->update(['status' => 'canceled', 'updated_at' => now()]);
                    abort(409, 'Отправление отменено Ozon. Печать заблокирована.');
                }
                abort_unless(is_string($status) && $status !== '', 502, 'Ozon не подтвердил статус отправления.');
            }
            $row = $this->currentRow($body);
            if ($row->status === 'simulated' || $account->client_id === 'demo') {
                return ['state' => 'test', 'posting' => $row->posting];
            }
            abort_unless($row->status === 'done', 409, 'Печать больше недоступна.');
            $task = $row->label_task_id ?? DB::transaction(function () use ($body, $marketplace, $worker, $account) {
                $locked = $this->currentRow($body, lock: true);
                abort_unless($locked->status === 'done', 409, 'Печать больше недоступна.');
                if ($locked->label_task_id !== null) {
                    return $locked->label_task_id;
                }
                $task = $marketplace->createLabel($account, $locked->posting, $worker);
                DB::table('shipments')->where('id', $locked->id)->update(['label_task_id' => $task]);
                return $task;
            });
            $result = $marketplace->label($account, (int) $task, $worker);
            if ($result['state'] === 'error') {
                DB::table('shipments')->where('id', $row->id)->where('label_task_id', $task)->update(['label_task_id' => null]);
                abort(502, 'Ozon не сформировал этикетку. Повторите печать.');
            }
            abort_unless($this->currentRow($body)->status === 'done', 409, 'Печать больше недоступна.');
            return $result;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            abort(502, 'Не удалось получить этикетку Ozon. Повторите печать.');
        }
    }

    private function currentRow(array $body, bool $lock = false): object
    {
        $query = DB::table('shipments')->where('id', $body['shipment_id']);
        if ($lock && DB::getDriverName() === 'sqlite') {
            $query->update(['picking_revision' => DB::raw('picking_revision')]);
        }
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row && $row->list_id && $body['row_code'] === "L{$row->list_id}-{$row->id}"
            && (int) $body['picking_revision'] === (int) $row->picking_revision, 409, 'Задание изменилось. Обновите лист.');
        abort_if(DB::table('picking_lists')->where('id', $row->list_id)->whereNotNull('deleted_at')->exists(),
            410, 'Сборочный лист удалён менеджером.');
        return $row;
    }

    private function workerId(Request $request): int
    {
        $token = $request->bearerToken();
        abort_unless($token, 401, 'Войдите на ТСД.');
        $worker = DB::table('terminal_tokens')->join('users', 'users.id', '=', 'terminal_tokens.user_id')
            ->where('digest', hash('sha256', $token))->where('expires_at', '>', now())
            ->where('users.role', 'worker')->whereNull('users.deleted_at')->value('user_id');
        abort_unless($worker, 401, 'Войдите на ТСД повторно.');

        return (int) $worker;
    }
}
