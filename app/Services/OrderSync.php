<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class OrderSync
{
    public function __construct(private Marketplace $marketplace, private Catalog $catalog) {}

    public function run(bool $scheduled = false): ?array
    {
        $lock = fopen(storage_path('app/order-sync.lock'), 'c');
        if (!$lock) {
            throw new RuntimeException('Не удалось открыть блокировку обновления заказов.');
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                if ($wouldBlock) {
                    return null;
                }
                throw new RuntimeException('Не удалось получить блокировку обновления заказов.');
            }
            $settings = DB::table('wms_settings')->where('id', 1);
            if ($scheduled) {
                $saved = $settings->first(['orders_sync_interval', 'orders_sync_started_at']);
                if ($saved->orders_sync_started_at
                    && Carbon::parse($saved->orders_sync_started_at)->isAfter(now()->subMinutes($saved->orders_sync_interval))) {
                    return null;
                }
            }

            $accounts = DB::table('marketplace_accounts')->whereNull('deleted_at')->whereNotNull('api_key')->get();
            if ($accounts->isEmpty()) {
                return $scheduled ? null : ['updated' => 0, 'errors' => [], 'no_accounts' => true];
            }
            $settings->update(['orders_sync_started_at' => now()]);

            return $this->syncAccounts($accounts);
        } finally {
            fclose($lock);
        }
    }

    private function syncAccounts(Collection $accounts): array
    {
        $updated = 0;
        $errors = [];
        $simulated = false;
        foreach ($accounts as $account) {
            $cabinet = DB::table('marketplace_accounts')->where('id', $account->id);
            try {
                $cursor = '';
                $seen = [];
                do {
                    $response = $this->marketplace->shipments($account, $cursor);
                    if ($response === null) {
                        $simulated = true;
                        continue 2;
                    }
                    $page = $response['result'] ?? $response;
                    foreach ($page['postings'] ?? [] as $posting) {
                        $this->import($account, $posting);
                        $updated++;
                    }
                    $cursor = ($page['has_next'] ?? false) ? ($page['cursor'] ?? '') : '';
                    if ($cursor && isset($seen[$cursor])) {
                        $errors[] = $account->name.': Ozon повторил курсор выгрузки.';
                        break;
                    }
                    $seen[$cursor] = true;
                } while ($cursor);
                $cabinet->update(['synced_at' => now(), 'sync_error' => null]);
                try {
                    $this->refreshProductCards($account);
                } catch (Throwable $error) {
                    report($error);
                    $message = 'Карточки товаров не обновлены. Заказы загружены.';
                    if (str_starts_with($error->getMessage(), 'Ozon HTTP ')) {
                        $message .= ' '.$error->getMessage();
                    }
                    $cabinet->update(['sync_error' => $message]);
                    $errors[] = $account->name.': '.$message;
                }
            } catch (Throwable $error) {
                report($error);
                $message = str_starts_with($error->getMessage(), 'Ozon HTTP ') ? $error->getMessage()
                    : ($error instanceof ConnectionException
                        ? 'Ошибка соединения с Ozon. Проверьте сеть и сертификаты.' : 'Ошибка обработки данных Ozon.');
                $cabinet->update(['sync_error' => $message]);
                $errors[] = $account->name.': '.$message;
            }
        }

        return ['updated' => $updated, 'errors' => $errors, 'simulated' => $simulated];
    }

    private function refreshProductCards(object $account): void
    {
        $orders = DB::table('shipments')->where('account_id', $account->id)->where('status', 'new');
        $articles = (clone $orders)->pluck('products')->flatMap(
            fn ($json) => array_column(json_decode($json, true, flags: JSON_THROW_ON_ERROR), 'article')
        )->map(fn ($article) => trim((string) $article))->filter(fn ($article) => $article !== '')->unique()->values();

        $cards = [];
        foreach ($articles->chunk(1000) as $batch) {
            foreach ($this->marketplace->productCards($account, $batch->values()->all()) as $item) {
                if (!isset($item['offer_id'])) {
                    continue;
                }
                $images = array_merge((array) ($item['primary_image'] ?? []), (array) ($item['images'] ?? []));
                $photo = collect($images)->first(fn ($url) => is_string($url)
                    && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL)) ?? '';
                $barcodes = array_values(array_unique(array_filter($item['barcodes'] ?? [],
                    fn ($value) => is_string($value) && trim($value) !== '')));
                $cards[(string) $item['offer_id']] = ['barcodes' => array_map('trim', $barcodes), 'photo' => $photo];
            }
        }

        if (!$cards) {
            return;
        }

        (clone $orders)->select('id')->chunkById(100, function ($batch) use ($orders, $cards) {
            DB::transaction(function () use ($batch, $orders, $cards) {
                $rows = (clone $orders)->whereIn('id', $batch->pluck('id'))->orderBy('id')->lockForUpdate()->get();
                foreach ($rows as $row) {
                    $original = json_decode($row->products, true, flags: JSON_THROW_ON_ERROR);
                    $products = $original;
                    foreach ($products as &$product) {
                        $article = trim((string) ($product['article'] ?? ''));
                        if (isset($cards[$article])) {
                            $product['ozon_card'] = $cards[$article];
                        }
                    }
                    unset($product);
                    $products = $this->catalog->enrich($products);
                    if ($products !== $original) {
                        (clone $orders)->where('id', $row->id)->update([
                            'products' => json_encode($products, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                            'updated_at' => now(),
                        ]);
                    }
                }
            }, 3);
        });
    }

    private function import(object $account, array $posting): void
    {
        $query = DB::table('shipments')->where('account_id', $account->id)->where('posting', $posting['posting_number']);
        $external = $posting['status'];
        $orderNumber = $posting['order_number'] ?? null;
        $existing = $query->first();
        if ($existing) {
            $patch = ['external_status' => $external, 'updated_at' => now()];
            if ($orderNumber) {
                $patch['order_number'] = $orderNumber;
            }
            if ($external === 'cancelled') {
                $patch['status'] = 'canceled';
            }
            $query->update($patch);
            return;
        }
        if ($external !== 'awaiting_packaging') {
            return;
        }
        $products = array_map(fn (array $row) => [
            'id' => $row['sku'], 'name' => $row['name'], 'category' => $row['category'] ?? '', 'article' => $row['offer_id'] ?? '',
            'barcode' => '', 'gtin' => '', 'marked' => null, 'quantity' => $row['quantity'],
        ], $posting['products'] ?? []);
        if (!$products) {
            return;
        }
        DB::table('shipments')->insertOrIgnore([
            'account_id' => $account->id,
            'posting' => $posting['posting_number'],
            'order_number' => $orderNumber,
            'external_status' => $external,
            'delivery' => !empty($posting['is_real_fbs']) || !empty($posting['is_rfbs']) ? 'realFBS' : 'FBS',
            'status' => 'new',
            'products' => json_encode($this->catalog->enrich($products), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'deadline' => empty($posting['shipment_date']) ? null : Carbon::parse($posting['shipment_date'])->utc(),
            'updated_at' => now(),
        ]);
    }
}
