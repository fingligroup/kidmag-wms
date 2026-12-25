<?php

namespace App\Http\Controllers;

use App\Services\Journal;
use App\Services\Marketplace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

class TerminalController extends Controller
{
    public function __construct(private Journal $journal) {}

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
                'Менеджер изменил состояние задания. Обновите лист и отсканируйте строку заново.');
            $existing = DB::table('picking_events')->where('id', $body['id'])->first();
            if ($existing) {
                abort_unless((int) $existing->worker_id === $worker && (int) $existing->shipment_id === (int) $row->id,
                    409, 'Идентификатор события уже используется.');
                return json_decode($existing->result, true, flags: JSON_THROW_ON_ERROR);
            }
            abort_unless($row->list_id && $body['row_code'] === "L{$row->list_id}-{$row->id}", 409, 'Строка относится к другому листу.');
            abort_unless(in_array($row->status, ['assigned', 'working'], true), 409, 'Статус отправления изменился. Обновите лист.');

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
            if ($product['marked'] === true) {
                $mark = $scan['mark'] ?? '';
                abort_unless(preg_match('/^01'.preg_quote($product['gtin'], '/').'21.+/s', $mark)
                    && !in_array($mark, $marks, true), 422, 'Проверьте Data Matrix и уникальность кода.');
                $marks[] = $mark;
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
            $response = $marketplace->ship($account, $row->posting, $products, $body['id'], $worker);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            abort(502, 'Не удалось обработать запрос к Ozon или записать его в журнал.');
        }

        return [
            'status' => $response['outcome'] === 'simulated' ? 'simulated' : 'done',
            'outcome' => $response['outcome'],
        ];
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
