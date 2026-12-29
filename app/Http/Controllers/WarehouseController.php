<?php

namespace App\Http\Controllers;

use App\Services\Catalog;
use App\Services\Journal;
use App\Services\Marking;
use App\Services\Marketplace;
use App\Services\OrderSync;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class WarehouseController extends Controller
{
    public function managerLogin(Request $request): array
    {
        $fields = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        abort_unless(Auth::attempt($fields + ['role' => 'manager']), 401, 'Проверьте логин и пароль менеджера.');
        $request->session()->regenerate();

        return ['csrf' => csrf_token()];
    }

    public function logout(Request $request): array
    {
        $this->manager($request);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ['csrf' => csrf_token()];
    }

    public function workspace(Request $request, Marketplace $marketplace, Journal $journal): array
    {
        $this->manager($request);
        $orders = DB::table('shipments as s')->join('marketplace_accounts as a', 'a.id', '=', 's.account_id')
            ->select('s.*', 'a.name as account', 'a.client_id', 'a.entity', 'a.deleted_at')->orderBy('s.id')->get()->map(function ($shipment) {
                $shipment->products = json_decode($shipment->products, true, flags: JSON_THROW_ON_ERROR);
                return $shipment;
            });

        return [
            'user' => $request->user()->name,
            'test_mode' => $marketplace->testMode(),
            'journal_enabled' => $journal->enabled(),
            'orders_sync_interval' => (int) DB::table('wms_settings')->where('id', 1)->value('orders_sync_interval'),
            'git_updates' => (bool) config('wms.git_updates'),
            'catalog' => DB::table('wms_settings')->where('id', 1)->first([
                'catalog_url', 'catalog_synced_at', 'catalog_count', 'catalog_error',
            ]),
            'orders' => $orders,
            'lists' => DB::table('picking_lists')->whereNull('deleted_at')->orderByDesc('id')->get()->map(function ($list) use ($orders) {
                $attached = $orders->where('list_id', $list->id);
                $list->rows = $list->snapshot ? json_decode($list->snapshot, true, flags: JSON_THROW_ON_ERROR)
                    : $attached->values()->map(fn ($row) => (array) $row)->all();
                foreach ($list->rows as &$row) {
                    $current = $orders->firstWhere('id', $row['id']);
                    $row['status'] = $current && $current->list_id == $list->id ? $current->status : 'withdrawn';
                    $row['issue'] = $current && $current->list_id == $list->id ? $current->issue : null;
                    $row['can_edit_status'] = $current && $this->canEditListRow($current, (int) $list->id);
                    $row['picking_revision'] = $current?->picking_revision ?? 0;
                }
                unset($row);
                $list->can_delete = $this->canDeleteList($list, $attached);
                unset($list->snapshot, $list->deleted_at);
                return $list;
            }),
            'marking_accounts' => DB::table('marking_accounts')->orderBy('name')->get(['id', 'inn', 'name']),
            'accounts' => DB::table('marketplace_accounts')->whereNull('deleted_at')->orderBy('id')->get()->map(fn ($account) => [
                'name' => $account->name, 'client_id' => $account->client_id, 'has_key' => $account->api_key !== null,
                'id' => $account->id, 'entity' => $account->entity, 'synced_at' => $account->synced_at,
                'marking_inn' => $account->marking_inn,
                'sync_error' => $account->sync_error,
            ]),
            'workers' => DB::table('users')->where('role', 'worker')->whereNull('deleted_at')
                ->orderBy('name')->orderBy('id')->get(['id', 'name', 'email']),
            'events' => DB::table('picking_events as e')->join('shipments as s', 's.id', '=', 'e.shipment_id')
                ->select('e.id', 'e.description', 'e.created_at', 's.posting')->orderByDesc('e.created_at')->limit(20)->get(),
        ];
    }

    public function settings(Request $request, Marketplace $marketplace): array
    {
        $this->manager($request);
        $request->validate(['test_mode' => 'required|boolean']);
        $marketplace->setTestMode($request->boolean('test_mode'));

        return ['test_mode' => $marketplace->testMode()];
    }

    public function journalSettings(Request $request): array
    {
        $this->manager($request);
        $request->validate(['journal_enabled' => 'required|boolean']);
        $enabled = $request->boolean('journal_enabled');
        DB::table('wms_settings')->where('id', 1)->update(['journal_enabled' => $enabled]);

        return ['journal_enabled' => $enabled];
    }

    public function orderSyncSettings(Request $request): array
    {
        $this->manager($request);
        $interval = (int) $request->validate(['interval' => 'required|integer|min:1|max:2147483647'])['interval'];
        DB::table('wms_settings')->where('id', 1)->update(['orders_sync_interval' => $interval]);

        return ['interval' => $interval];
    }

    public function journal(Request $request, Journal $journal): array
    {
        $this->manager($request);
        abort_unless($journal->enabled(), 404, 'Раздел «Журнал» выключен.');
        $filters = $request->validate([
            'source' => 'sometimes|in:activity,picking,test',
            'cursor' => 'sometimes|integer|min:0|max:'.PHP_INT_MAX,
        ]);
        $cursor = isset($filters['cursor']) ? (int) $filters['cursor'] : null;

        return $journal->page($filters['source'] ?? 'activity', $cursor);
    }

    public function catalogSettings(Request $request): array
    {
        $this->manager($request);
        $url = $request->validate(['catalog_url' => 'required|string|url:https|max:1024'])['catalog_url'];
        abort_if(parse_url($url, PHP_URL_USER) !== null || (parse_url($url, PHP_URL_PORT) ?? 443) !== 443,
            422, 'Укажите HTTPS-адрес файла без логина и пароля.');
        DB::table('wms_settings')->where('id', 1)->where('catalog_url', '!=', $url)
            ->update(['catalog_url' => $url, 'catalog_error' => null]);
        return ['saved' => true];
    }

    public function catalogSync(Request $request, Catalog $catalog): array
    {
        $this->manager($request);
        set_time_limit(360);
        try {
            return ['count' => $catalog->sync()];
        } catch (Throwable $error) {
            report($error);
            abort(502, get_class($error) === \RuntimeException::class ? $error->getMessage() : 'Ошибка загрузки каталога.');
        }
    }

    public function account(Request $request, ?int $id = null): array
    {
        $this->manager($request);
        $existing = $id ? DB::table('marketplace_accounts')->whereNull('deleted_at')->find($id) : null;
        abort_if($id && !$existing, 404, 'Кабинет удалён.');
        $demo = $existing?->client_id === 'demo';
        $fields = $request->validate([
            'client_id' => $demo ? 'required|in:demo' : 'required|string|regex:/^[0-9]+$/|max:32',
            'name' => 'required|string|max:100',
            'entity' => 'nullable|string|max:180',
            'marking_inn' => 'nullable|string|exists:marking_accounts,inn',
            'api_key' => $existing ? 'nullable|string|max:512' : 'required|string|max:512',
        ]);
        if ($existing && $existing->client_id !== $fields['client_id']) {
            abort_if(DB::table('shipments')->where('account_id', $id)->exists(), 409,
                'У кабинета есть заказы. Для другого Client ID добавьте отдельный кабинет.');
            abort_unless($request->filled('api_key'), 422, 'Введите ключ для нового Client ID.');
        }
        $patch = ['name' => $fields['name'], 'entity' => $fields['entity'] ?? null, 'client_id' => $fields['client_id']];
        if (array_key_exists('marking_inn', $fields)) {
            $patch['marking_inn'] = $fields['marking_inn'];
        }
        if (!$demo && $request->filled('api_key')) {
            $patch['api_key'] = Crypt::encryptString($fields['api_key']);
            $patch['sync_error'] = null;
        }
        $match = DB::table('marketplace_accounts')->where('client_id', $fields['client_id'])->first();
        $restorePreviousMarking = false;
        if ($match && $match->id != $id) {
            abort_if($id || !$match->deleted_at, 409, 'Этот Client ID уже существует.');
            $id = $match->id;
            $patch['deleted_at'] = null;
            $restorePreviousMarking = !array_key_exists('marking_inn', $patch);
            $patch += ['marking_inn' => $match->marking_inn];
        }
        DB::transaction(function () use ($id, $patch, $restorePreviousMarking) {
            if (isset($patch['marking_inn'])) {
                $organization = DB::table('marking_accounts')->where('inn', $patch['marking_inn'])->lockForUpdate()->first(['id']);
                if (!$organization) {
                    abort_unless($restorePreviousMarking, 422, 'Учётная запись маркировки не найдена.');
                    $patch['marking_inn'] = null;
                }
            }
            if ($id) {
                DB::table('marketplace_accounts')->where('id', $id)->update($patch);
            } else {
                DB::table('marketplace_accounts')->insert($patch);
            }
        });
        return ['saved' => true];
    }

    public function deleteAccount(Request $request, int $id): array
    {
        $this->manager($request);
        abort_if(DB::table('shipments')->where('account_id', $id)->whereIn('status', ['working', 'assigned', 'deferred'])->exists(),
            409, 'Завершите сборку активных листов этого кабинета.');
        DB::table('marketplace_accounts')->where('id', $id)->update([
            'deleted_at' => now(), 'api_key' => null, 'sync_error' => null,
        ]);
        return ['saved' => true];
    }

    public function markingAccount(Request $request, ?int $id = null): array
    {
        $this->manager($request);
        $accounts = DB::table('marking_accounts');
        $existing = $id ? (clone $accounts)->find($id, ['inn']) : null;
        abort_if($id && !$existing, 404, 'Учётная запись маркировки не найдена.');
        $uniqueInn = Rule::unique('marking_accounts', 'inn');
        if ($id) {
            $uniqueInn->ignore($id);
        }
        $fields = $request->validate([
            'inn' => ['bail', 'required', 'string', 'regex:/\A(?:[0-9]{10}|[0-9]{12})\z/', $uniqueInn],
            'name' => 'required|string|max:180',
            'api_key' => $id ? 'nullable|string|max:8192' : 'required|string|max:8192',
        ], [
            'inn.regex' => 'Введите 10 цифр для организации или 12 цифр для ИП.',
            'inn.unique' => 'Учётная запись с таким ИНН уже добавлена.',
            'api_key.required' => 'Введите API-ключ.',
        ]);
        if ($existing && $existing->inn !== $fields['inn']) {
            abort_unless($request->filled('api_key'), 422, 'Введите API-ключ для нового ИНН.');
        }
        $patch = ['inn' => $fields['inn'], 'name' => $fields['name']];
        if ($request->filled('api_key')) {
            $patch['api_key'] = Crypt::encryptString($fields['api_key']);
        }
        if ($id) {
            $accounts->where('id', $id)->update($patch);
        } else {
            $accounts->insert($patch);
        }
        return ['saved' => true];
    }

    public function markingAccountKey(Request $request, int $id): JsonResponse
    {
        $this->manager($request);
        $account = DB::table('marking_accounts')->find($id, ['api_key']);
        abort_unless($account, 404, 'Учётная запись маркировки не найдена.');

        try {
            $key = Crypt::decryptString($account->api_key);
        } catch (DecryptException) {
            abort(422, 'Не удалось прочитать сохранённый API-ключ. Замените его в настройках организации.');
        }

        return response()->json(['api_key' => $key])->header('Cache-Control', 'no-store');
    }

    public function deleteMarkingAccount(Request $request, int $id): array
    {
        $this->manager($request);

        return DB::transaction(function () use ($id) {
            $accounts = DB::table('marking_accounts');
            $account = (clone $accounts)->lockForUpdate()->find($id, ['inn']);
            if (!$account) {
                return ['deleted' => true];
            }

            $linked = DB::table('marketplace_accounts')->where('marking_inn', $account->inn)->whereNull('deleted_at')->exists();
            abort_if($linked, 409, 'Сначала смените или снимите привязку к этой организации в настройках кабинета Ozon.');
            $accounts->where('id', $id)->delete();

            return ['deleted' => true];
        });
    }

    public function checkMarkingConnection(Request $request, Marking $marking, int $id): JsonResponse
    {
        $this->manager($request);
        $account = DB::table('marking_accounts')->find($id, ['inn', 'api_key']);
        abort_unless($account, 404, 'Учётная запись маркировки не найдена.');

        return response()->json($marking->checkConnection($account))->header('Cache-Control', 'no-store');
    }

    public function worker(Request $request, ?int $id = null): array
    {
        $this->manager($request);
        $uniqueEmail = Rule::unique('users', 'email');
        if ($id !== null) {
            $uniqueEmail->ignore($id);
        }
        $duplicateEmail = 'Этот логин уже используется или закреплён за удалённой учётной записью.';
        $fields = $request->validate([
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', 'max:254', $uniqueEmail],
            'password' => ($id === null ? 'required' : 'nullable').'|string|min:8|max:72',
        ], ['email.unique' => $duplicateEmail]);
        $patch = ['name' => $fields['name'], 'email' => $fields['email'], 'updated_at' => now()];
        if (isset($fields['password'])) {
            $patch['password'] = Hash::make($fields['password']);
        }

        try {
            if ($id === null) {
                DB::table('users')->insert($patch + ['role' => 'worker', 'created_at' => now()]);
            } else {
                DB::transaction(function () use ($id, $patch) {
                    $query = DB::table('users')->where('id', $id)->where('role', 'worker')->whereNull('deleted_at');
                    $worker = $query->lockForUpdate()->first(['email']);
                    abort_unless($worker, 404, 'Кладовщик не найден.');
                    $query->update($patch);
                    if (isset($patch['password']) || $patch['email'] !== $worker->email) {
                        DB::table('terminal_tokens')->where('user_id', $id)->delete();
                    }
                }, 3);
            }
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => $duplicateEmail]);
        }

        return ['saved' => true];
    }

    public function deleteWorker(Request $request, int $id): array
    {
        $this->manager($request);
        DB::transaction(function () use ($id) {
            $updated = DB::table('users')->where('id', $id)->where('role', 'worker')->whereNull('deleted_at')
                ->update(['deleted_at' => now(), 'updated_at' => now()]);
            abort_unless($updated, 404, 'Кладовщик не найден.');
            DB::table('terminal_tokens')->where('user_id', $id)->delete();
        }, 3);

        return ['saved' => true];
    }

    public function createList(Request $request): array
    {
        $this->manager($request);
        $fields = $request->validate([
            'ids' => 'required|array|min:1|max:100', 'ids.*' => 'required|integer|distinct',
            'pick_date' => 'sometimes|date_format:Y-m-d', 'delivery' => 'sometimes|in:FBS,realFBS',
        ]);
        return DB::transaction(function () use ($fields) {
            $ids = $fields['ids'];
            $rows = DB::table('shipments as s')->join('marketplace_accounts as a', 'a.id', '=', 's.account_id')
                ->whereNull('a.deleted_at')->whereIn('s.id', $ids)->orderBy('s.id')
                ->select('s.*', 'a.name as account', 'a.entity')->lockForUpdate()->get();
            $delivery = $fields['delivery'] ?? $rows->first()?->delivery;
            abort_if($rows->count() !== count($ids) || $rows->where('delivery', $delivery)->count() !== count($ids),
                409, 'Проверьте кабинеты и тип доставки выбранных заказов.');
            foreach ($rows as $row) {
                $row->products = json_decode($row->products, true, flags: JSON_THROW_ON_ERROR);
            }
            $number = DB::table('picking_lists')->insertGetId([
                'created_at' => now(), 'pick_date' => $fields['pick_date'] ?? now('Europe/Moscow')->toDateString(),
                'delivery' => $delivery, 'snapshot' => $rows->toJson(JSON_THROW_ON_ERROR),
            ]);
            $query = DB::table('shipments')->whereIn('id', $ids)->where('status', 'new')->whereNull('list_id');
            abort_unless($query->update(['status' => 'assigned', 'list_id' => $number, 'updated_at' => now()]) === count($ids),
                409, 'Часть отправлений уже распределена. Обновите список заказов.');

            return ['number' => $number];
        });
    }

    public function deleteList(Request $request, int $number): array
    {
        $this->manager($request);

        return DB::transaction(function () use ($number) {
            $query = DB::table('picking_lists')->where('id', $number)->whereNull('deleted_at');
            abort_unless($query->update(['deleted_at' => now()]), 404, 'Сборочный лист не найден.');
            $list = DB::table('picking_lists')->find($number);
            $shipments = DB::table('shipments')->where('list_id', $number);
            $rows = (clone $shipments)->orderBy('id')->lockForUpdate()->get(['id', 'status']);
            abort_unless($this->canDeleteList($list, $rows), 409, 'На листе есть заказы в работе или с результатами рабочей сборки.');

            (clone $shipments)->whereIn('status', ['assigned', 'simulated'])->update([
                'list_id' => null, 'status' => 'new', 'issue' => null, 'updated_at' => now(),
                'picking_revision' => DB::raw('picking_revision + 1'),
            ]);
            $shipments->where('status', 'canceled')->update(['list_id' => null]);

            return ['deleted' => true];
        }, 3);
    }

    private function canDeleteList(object $list, Collection $rows): bool
    {
        if (!$rows->every(fn ($row) => in_array($row->status, ['assigned', 'simulated', 'canceled'], true))) {
            return false;
        }
        $canceled = $rows->where('status', 'canceled')->pluck('id');
        return $canceled->isEmpty() || !DB::table('picking_events')->whereIn('shipment_id', $canceled)
            ->where('created_at', '>=', $list->created_at)->exists();
    }

    private function canEditListRow(object $row, int $number): bool
    {
        if ($row->external_status === 'cancelled') {
            return false;
        }
        if ($row->list_id === null) {
            return $row->status === 'new';
        }
        return (int) $row->list_id === $number
            && in_array($row->status, ['assigned', 'working', 'deferred', 'issue', 'simulated'], true);
    }

    public function setListRowStatus(Request $request, int $number, int $id): array
    {
        $this->manager($request);
        $fields = $request->validate([
            'status' => 'required|in:assigned,new,deferred,issue',
            'reason' => 'required_if:status,issue|nullable|in:Брак,Товар не найден',
            'picking_revision' => 'required|integer|min:0',
            'current_status' => 'required|string|max:32',
        ]);

        return DB::transaction(function () use ($request, $number, $id, $fields) {
            $listQuery = DB::table('picking_lists')->where('id', $number)->whereNull('deleted_at');
            if (DB::getDriverName() === 'sqlite') {
                $listQuery->update(['deleted_at' => null]);
            }
            $list = $listQuery->lockForUpdate()->first();
            abort_unless($list, 404, 'Сборочный лист не найден.');

            $query = DB::table('shipments')->where('id', $id);
            $row = $query->lockForUpdate()->first();
            $attached = $row && (int) $row->list_id === $number;
            abort_unless($row && ($attached || collect(json_decode($list->snapshot ?? '[]', true, flags: JSON_THROW_ON_ERROR))->contains('id', $id)),
                409, 'Строка не относится к этому листу.');
            abort_unless($this->canEditListRow($row, $number), 409, 'Статус отправления больше нельзя изменить.');
            $currentStatus = $attached ? $row->status : 'withdrawn';
            abort_unless($currentStatus === $fields['current_status'] && (int) $row->picking_revision === (int) $fields['picking_revision'],
                409, 'Статус изменился. Обновите лист и повторите действие.');
            abort_if(!$attached && $fields['status'] === 'new', 409, 'Отправление уже в очереди заказов.');

            $status = $fields['status'];
            $revision = (int) $row->picking_revision + 1;
            $query->update([
                'status' => $status,
                'list_id' => $status === 'new' ? null : $number,
                'issue' => $status === 'issue' ? $fields['reason'] : null,
                'picking_revision' => $revision,
                'updated_at' => now(),
            ]);
            $description = match ($status) {
                'assigned' => $attached ? "Менеджер сбросил сборку строки листа №{$number}"
                    : "Менеджер вернул отправление на лист №{$number}",
                'new' => "Менеджер вернул отправление из листа №{$number} в очередь заказов",
                'deferred' => 'Менеджер отложил задание',
                'issue' => 'Менеджер указал причину: '.$fields['reason'],
            };
            DB::table('picking_events')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'shipment_id' => $id,
                'worker_id' => $request->user()->id,
                'description' => $description,
                'result' => json_encode(['status' => $status, 'picking_revision' => $revision], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
            return ['status' => $status, 'picking_revision' => $revision];
        }, 3);
    }

    public function reopen(Request $request, int $id): array
    {
        $this->manager($request);
        abort_unless(DB::table('shipments')->where('id', $id)->whereIn('status', ['simulated', 'deferred', 'issue'])
            ->update(['status' => 'new', 'list_id' => null, 'issue' => null, 'updated_at' => now()]), 409, 'Заказ недоступен для повторной сборки.');

        return ['saved' => true];
    }

    public function barcodes(Request $request, int $id): array
    {
        $this->manager($request);
        $codes = $request->validate(['codes' => 'required|array', 'codes.*' => 'nullable|string|max:50',
            'products' => 'sometimes|array', 'products.*' => 'array:oneArticle,oneName,variant,category,photo,gtin,article',
            'products.*.*' => 'nullable|string|max:512', 'products.*.photo' => 'nullable|url:https'])['codes'];

        return DB::transaction(function () use ($id, $codes, $request) {
            $query = DB::table('shipments')->where('id', $id)->where('status', 'new');
            $shipment = $query->lockForUpdate()->first();
            abort_unless($shipment, 409, 'Штрихкоды можно менять до выпуска листа.');
            $products = json_decode($shipment->products, true, flags: JSON_THROW_ON_ERROR);
            foreach ($products as &$product) {
                $product = array_replace($product, $request->input('products.'.$product['id'], []));
                $product['barcode'] = trim($codes[$product['id']] ?? $product['barcode']);
            }
            $query->update(['products' => json_encode($products, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            return ['saved' => true];
        });
    }

    public function sync(Request $request, OrderSync $orders): array
    {
        $this->manager($request);
        $result = $orders->run();
        abort_if($result === null, 409, 'Обновление заказов уже выполняется.');
        abort_if($result['no_accounts'] ?? false, 422, 'Добавьте кабинет Ozon в настройках.');

        return $result;
    }

    private function manager(Request $request): void
    {
        abort_unless($request->user()?->role === 'manager', 403, 'Требуется учётная запись менеджера.');
    }
}
