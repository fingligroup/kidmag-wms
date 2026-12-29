<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

enum OzonOperation: string
{
    case ListShipments = '/v4/posting/fbs/list';
    case GetShipment = '/v3/posting/fbs/get';
    case ProductInfo = '/v3/product/info/list';
    case Ship = '/v4/posting/fbs/ship';
    case GetExemplars = '/v6/fbs/posting/product/exemplar/create-or-get';
    case SetExemplars = '/v6/fbs/posting/product/exemplar/set';
    case ExemplarStatus = '/v5/fbs/posting/product/exemplar/status';
    case CreateLabel = '/v3/posting/fbs/package-label/create';
    case GetLabel = '/v2/posting/fbs/package-label/get';

    public function isLabelRequest(): bool
    {
        return $this === self::CreateLabel || $this === self::GetLabel;
    }
}

final class Marketplace
{
    private const OZON_URL = 'https://api-seller.ozon.ru';

    public function __construct(private Journal $journal) {}

    public function testMode(): bool
    {
        return (bool) DB::table('wms_settings')->where('id', 1)->value('test_mode');
    }

    public function setTestMode(bool $enabled): void
    {
        $this->withModeLock(LOCK_EX, function () use ($enabled) {
            DB::table('wms_settings')->where('id', 1)->update(['test_mode' => $enabled]);
        });
    }

    public function shipments(object $account, string $cursor = ''): ?array
    {
        return $this->dispatch($account, OzonOperation::ListShipments, [
            'filter' => [
                'since' => now()->subDays(7)->toIso8601String(),
                'to' => now()->toIso8601String(),
            ],
            'limit' => 100,
            'sort_dir' => 'DESC',
            'cursor' => $cursor,
        ], 'Прочитать список отправлений Ozon')['data'] ?? null;
    }

    public function shipment(object $account, string $posting, ?int $actorId = null): ?array
    {
        return $this->dispatch($account, OzonOperation::GetShipment, ['posting_number' => $posting],
            'Прочитать статус отправления Ozon', actorId: $actorId)['data'] ?? null;
    }

    public function productCards(object $account, array $articles): array
    {
        $result = $this->dispatch($account, OzonOperation::ProductInfo, ['offer_id' => $articles],
            'Прочитать карточки товаров Ozon');
        if ($result['outcome'] === 'simulated') {
            return [];
        }
        $response = $result['data'];
        if (!is_array($response['items'] ?? null)) {
            throw new RuntimeException('Ozon вернул некорректный список карточек товаров.');
        }

        return $response['items'];
    }

    public function ship(object $account, string $posting, array $products, string $operationId, ?int $actorId = null, array $marks = []): array
    {
        $actorId ??= request()->user()?->id;
        $payload = [
            'posting_number' => $posting,
            'packages' => [['products' => array_map(fn (array $product) => [
                'product_id' => $product['id'],
                'quantity' => $product['quantity'],
            ], $products)]],
        ];
        $description = "Подтвердить сборку отправления Ozon №{$posting}";
        return $this->withModeLock(LOCK_SH, function () use ($account, $posting, $products, $operationId, $actorId, $marks, $payload, $description) {
            if ($this->testModeForDispatch()) {
                if ($marks === [] || $account->client_id === 'demo') {
                    return $this->recordTest($account, OzonOperation::Ship, $payload, $description, $operationId, $actorId, $marks);
                }
                return $this->recordTest($account, OzonOperation::SetExemplars, [
                    'posting_number' => $posting,
                    'products' => collect($marks)->map(fn ($codes, $id) => [
                        'product_id' => $id,
                        'exemplars' => array_map(fn ($code) => ['marks' => [$this->ozonMark($code)]], $codes),
                    ])->values()->all(),
                ], "Передать маркировку отправления Ozon №{$posting}", $operationId, $actorId);
            }
            if ($account->client_id !== 'demo') {
                $remote = $this->send($account, OzonOperation::GetShipment, ['posting_number' => $posting],
                    'Прочитать статус отправления Ozon', $operationId, $actorId)['data'];
                $status = $remote['result']['status'] ?? $remote['status'] ?? null;
                if ($status === 'cancelled') {
                    return ['outcome' => 'canceled'];
                }
                abort_unless($status === 'awaiting_packaging', 409, 'Ozon изменил статус отправления.');
                if ($marks !== []) {
                    $this->saveMarks($account, $posting, $marks, $operationId, $actorId);
                } else {
                    abort_unless(collect($products)->every(fn (array $product) => ($product['marked'] ?? null) === false),
                        422, 'Рабочая сборка недоступна без подтверждения требований маркировки.');
                }
            }
            return $this->send($account, OzonOperation::Ship, $payload, $description, $operationId, $actorId);
        });
    }

    private function ozonMark(string $code): array
    {
        return ['mark' => $code, 'mark_type' => 'mandatory_mark'];
    }

    private function saveMarks(object $account, string $posting, array $marks, string $operationId, ?int $actorId): void
    {
        $postingBody = ['posting_number' => $posting];
        $data = $this->send($account, OzonOperation::GetExemplars, $postingBody,
            'Получить экземпляры товаров Ozon', $operationId, $actorId)['data'];
        $remote = collect($data['products'] ?? [])->keyBy('product_id');
        abort_if(array_diff_key($marks, $remote->all()), 409, 'Ozon изменил состав экземпляров отправления.');

        $products = [];
        $changed = false;
        foreach ($remote as $id => $product) {
            $codes = $marks[$id] ?? null;
            $exemplars = collect($product['exemplars'] ?? [])->sortBy('exemplar_id')->values();
            abort_if($codes !== null && $exemplars->count() !== count($codes), 409, 'Ozon изменил состав экземпляров отправления.');
            $items = [];
            foreach ($exemplars as $index => $exemplar) {
                abort_unless(($exemplar['exemplar_id'] ?? 0) > 0, 502, 'Ozon не вернул идентификатор экземпляра.');
                $patch = array_intersect_key($exemplar, array_flip([
                    'exemplar_id', 'gtd', 'is_gtd_absent', 'rnpt', 'is_rnpt_absent', 'weight', 'marks',
                ]));
                if ($codes !== null) {
                    $mark = $this->ozonMark($codes[$index]);
                    $previous = collect($exemplar['marks'] ?? []);
                    if (!$previous->contains(fn ($item) => ($item['mark_type'] ?? '') === $mark['mark_type']
                        && ($item['mark'] ?? '') === $mark['mark'])) {
                        $patch['marks'] = $previous->reject(fn ($item) => ($item['mark_type'] ?? '') === 'mandatory_mark')
                            ->push($mark)->values()->all();
                        $changed = true;
                    }
                }
                $items[] = $patch;
            }
            $products[] = ['product_id' => $id, 'exemplars' => $items];
        }
        if ($changed) {
            $this->send($account, OzonOperation::SetExemplars, $postingBody + [
                'multi_box_qty' => $data['multi_box_qty'] ?? 0,
                'products' => $products,
            ], 'Передать маркировку в Ozon', $operationId, $actorId);
        }
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $validation = $this->send($account, OzonOperation::ExemplarStatus, $postingBody,
                'Проверить приём маркировки Ozon', $operationId, $actorId)['data'];
            $status = $validation['status'] ?? $validation['result']['status'] ?? null;
            if ($status === 'ship_available') {
                return;
            }
            abort_if($status === 'ship_not_available', 422, 'Ozon не принял данные экземпляров. Проверьте коды маркировки и требования заказа.');
            if ($attempt < 2) {
                sleep(1);
            }
        }
        abort(503, 'Ozon ещё проверяет маркировку. Повторите синхронизацию.');
    }

    public function createLabel(object $account, string $posting, int $worker): int
    {
        $result = $this->dispatch($account, OzonOperation::CreateLabel, ['posting_numbers' => [$posting]],
            'Запросить этикетку Ozon', actorId: $worker);
        $tasks = collect($result['data']['tasks'] ?? []);
        $task = $tasks->firstWhere('task_type', 'big_label') ?? $tasks->first();
        abort_unless(($task['task_id'] ?? 0) > 0, 502, 'Ozon не вернул задание на этикетку.');
        return (int) $task['task_id'];
    }

    public function label(object $account, int $task, int $worker): array
    {
        $result = $this->dispatch($account, OzonOperation::GetLabel, ['task_id' => $task], 'Получить этикетку Ozon', actorId: $worker);
        $data = $result['data'];
        $status = $data['status']['code'] ?? null;
        if (in_array($status, ['pending', 'in_progress'], true)) {
            return ['state' => 'pending'];
        }
        if ($status === 'error' || !empty($data['status']['unprinted_postings']) || !empty($data['unprinted_postings'])) {
            return ['state' => 'error'];
        }
        $url = $data['file_url'] ?? '';
        abort_unless($status === 'completed' && filter_var($url, FILTER_VALIDATE_URL)
            && parse_url($url, PHP_URL_SCHEME) === 'https', 502, 'Ozon не вернул PDF этикетки.');
        return ['state' => 'ready', 'pdf_url' => $url];
    }

    private function dispatch(
        object $account,
        OzonOperation $operation,
        array $payload,
        string $description,
        ?int $actorId = null,
    ): array {
        $actorId ??= request()->user()?->id;
        return $this->withModeLock(LOCK_SH, fn () => !$operation->isLabelRequest() && $this->testModeForDispatch()
            ? $this->recordTest($account, $operation, $payload, $description, null, $actorId)
            : $this->send($account, $operation, $payload, $description, null, $actorId));
    }

    private function testModeForDispatch(): bool
    {
        // Use the current setting even if the caller opened its database transaction before a mode switch.
        return (bool) DB::table('wms_settings')->where('id', 1)->sharedLock()->value('test_mode');
    }

    private function recordTest(
        object $account,
        OzonOperation $operation,
        array $payload,
        string $description,
        ?string $operationId,
        ?int $actorId,
        array $marks = [],
    ): array {
        $entry = [
            'timestamp' => now()->toIso8601String(),
            'operation_id' => $operationId,
            'actor_id' => $actorId,
            'description' => $description,
            'account' => $account->name,
            'request' => [
                'method' => 'POST',
                'url' => self::OZON_URL.$operation->value,
                'headers' => ['Content-Type' => 'application/json', 'Client-Id' => $account->client_id, 'Api-Key' => '[скрыт]'],
                'body' => $payload,
            ],
        ];
        if ($marks !== []) {
            $entry['details'] = ['Коды маркировки' => $marks];
        }
        $line = json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL;

        if (file_put_contents(storage_path('logs/marketplace-test.log'), $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('Не удалось записать запрос в журнал тестового режима.');
        }

        return ['outcome' => 'simulated'];
    }

    private function send(
        object $account,
        OzonOperation $operation,
        array $payload,
        string $description,
        ?string $operationId,
        ?int $actorId,
    ): array {
        if ($account->client_id === 'demo') {
            return ['outcome' => 'demo', 'data' => []];
        }

        $entry = [
            'timestamp' => now()->toIso8601String(),
            'operation_id' => $operationId,
            'actor_id' => $actorId,
            'description' => $description,
            'account' => $account->name,
            'request' => [
                'method' => 'POST',
                'url' => self::OZON_URL.$operation->value,
                'body' => $payload,
            ],
        ];

        $client = Http::asJson()->acceptJson()
            ->withOptions([
                'allow_redirects' => false,
                'curl' => PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')
                    ? [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA] : [],
            ])
            ->timeout(12)
            ->withHeaders(['Client-Id' => $account->client_id, 'Api-Key' => Crypt::decryptString($account->api_key)]);

        try {
            $response = $client->post($entry['request']['url'], $payload);
        } catch (Throwable $error) {
            $this->journal->record($entry + ['outcome' => 'unconfirmed']);
            throw $error;
        }

        $data = $response->json();
        if ($operation === OzonOperation::SetExemplars && $response->body() === '') {
            $data = [];
        }
        if (!$response->successful() || !is_array($data)
            || ($operation !== OzonOperation::GetLabel && !empty($data['error'])) || !empty($data['code'])) {
            $this->journal->record($entry + ['outcome' => 'failed', 'http_status' => $response->status()]);
            abort_if($operation === OzonOperation::SetExemplars && in_array($response->status(), [400, 422], true),
                422, 'Ozon отклонил данные маркировки. Проверьте коды экземпляров.');
            abort_if($operation === OzonOperation::CreateLabel && in_array($response->status(), [400, 409, 422], true),
                409, 'Ozon пока не выдаёт этикетку для этого отправления. Проверьте его статус в кабинете Ozon.');
            $message = match ($response->status()) {
                401 => 'Проверьте Client ID и API-ключ.',
                403 => str_contains(strtolower((string) $response->json('message')), 'deactivated')
                    ? 'API-ключ деактивирован. Замените ключ в настройках кабинета.'
                    : 'Доступ запрещён. Проверьте права ключа.',
                429 => 'Превышен лимит запросов. Повторите позже.',
                default => 'Не удалось получить корректный ответ.',
            };
            throw new RuntimeException('Ozon HTTP '.$response->status().' — '.$message);
        }

        $this->journal->record($entry + ['outcome' => 'sent', 'http_status' => $response->status()]);
        return ['outcome' => 'sent', 'data' => $data];
    }

    private function withModeLock(int $mode, Closure $action): mixed
    {
        $lock = fopen(storage_path('app/marketplace-mode.lock'), 'c');
        if (!$lock) {
            throw new RuntimeException('Не удалось открыть блокировку тестового режима.');
        }

        try {
            if (!flock($lock, $mode)) {
                throw new RuntimeException('Не удалось проверить тестовый режим.');
            }
            return $action();
        } finally {
            fclose($lock);
        }
    }
}
