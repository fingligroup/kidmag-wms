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

    public function changesData(): bool
    {
        return $this === self::Ship;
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

    public function shipments(object $account, string $cursor = ''): array
    {
        return $this->dispatch($account, OzonOperation::ListShipments, [
            'filter' => [
                'since' => now()->subDays(7)->toIso8601String(),
                'to' => now()->toIso8601String(),
            ],
            'limit' => 100,
            'sort_dir' => 'DESC',
            'cursor' => $cursor,
        ], 'Прочитать список отправлений Ozon')['data'];
    }

    public function shipment(object $account, string $posting, ?int $actorId = null, ?string $operationId = null): array
    {
        return $this->dispatch($account, OzonOperation::GetShipment, ['posting_number' => $posting],
            'Прочитать статус отправления Ozon', $operationId, actorId: $actorId)['data'];
    }

    public function productCards(object $account, array $articles): array
    {
        $response = $this->dispatch($account, OzonOperation::ProductInfo, ['offer_id' => $articles],
            'Прочитать карточки товаров Ozon')['data'];
        if (!is_array($response['items'] ?? null)) {
            throw new RuntimeException('Ozon вернул некорректный список карточек товаров.');
        }

        return $response['items'];
    }

    public function ship(object $account, string $posting, array $products, string $operationId, ?int $actorId = null): array
    {
        return $this->dispatch($account, OzonOperation::Ship, [
            'posting_number' => $posting,
            'packages' => [['products' => array_map(fn (array $product) => [
                'product_id' => $product['id'],
                'quantity' => $product['quantity'],
            ], $products)]],
        ], "Подтвердить сборку отправления Ozon №{$posting}", $operationId,
            $account->client_id === 'demo' || collect($products)->every(fn (array $product) => $product['marked'] === false), $actorId);
    }

    private function dispatch(
        object $account,
        OzonOperation $operation,
        array $payload,
        string $description,
        ?string $operationId = null,
        bool $liveAllowed = false,
        ?int $actorId = null,
    ): array {
        $actorId ??= request()->user()?->id;
        if (!$operation->changesData()) {
            return $this->send($account, $operation, $payload, $description, $operationId, $actorId);
        }

        return $this->withModeLock(LOCK_SH, function () use ($account, $operation, $payload, $description, $operationId, $liveAllowed, $actorId) {
            if (!$this->testMode()) {
                abort_unless($liveAllowed, 422, 'Рабочая сборка недоступна без подтверждения требований маркировки.');
                return $this->send($account, $operation, $payload, $description, $operationId, $actorId);
            }

            $line = json_encode([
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
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL;

            if (file_put_contents(storage_path('logs/marketplace-test.log'), $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
                throw new RuntimeException('Не удалось записать запрос в журнал тестового режима.');
            }

            return ['outcome' => 'simulated'];
        });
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

        if (!$response->successful() || !is_array($response->json()) || isset($response->json()['error'])) {
            $this->journal->record($entry + ['outcome' => 'failed', 'http_status' => $response->status()]);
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
        return ['outcome' => 'sent', 'data' => $response->json()];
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
