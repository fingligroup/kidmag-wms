<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;
use XMLReader;

final class Catalog
{
    public function __construct(private Journal $journal) {}

    public function sync(): int
    {
        $lock = fopen(storage_path('app/catalog.lock'), 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Обновление каталога уже выполняется.');
        }
        $url = DB::table('wms_settings')->where('id', 1)->value('catalog_url');
        $file = tempnam(storage_path('app'), 'catalog-');
        try {
            $this->download($url, $file);
            return $this->import($file, $url);
        } catch (Throwable $error) {
            $message = get_class($error) === RuntimeException::class
                ? $error->getMessage() : 'Ошибка обработки каталога. Подробности в журнале WMS.';
            DB::table('wms_settings')->where('catalog_url', $url)->update(['catalog_error' => mb_substr($message, 0, 250)]);
            throw $error;
        } finally {
            if ($file) {
                unlink($file);
            }
            fclose($lock);
        }
    }

    private function download(string $url, string $file): void
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_USER) !== null || (parse_url($url, PHP_URL_PORT) ?? 443) !== 443
            || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/iD', $host)) {
            throw new RuntimeException('Укажите HTTPS-адрес файла на публичном сайте.');
        }
        $ip = gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            throw new RuntimeException('Не удалось определить публичный адрес сайта 1С.');
        }
        $stream = fopen($file, 'wb');
        $curl = curl_init($url);
        $manager = request()->user();
        $entry = [
            'timestamp' => now()->toIso8601String(),
            'description' => 'Запрошен XML каталога 1С',
            'actor_id' => $manager?->id,
            'actor' => $manager?->name ?? 'Планировщик',
            'account' => 'Каталог 1С',
            'request' => ['method' => 'GET', 'url' => 'https://'.$host.(parse_url($url, PHP_URL_PATH) ?? '')],
        ];
        try {
            curl_setopt_array($curl, [
                CURLOPT_FILE => $stream,
                CURLOPT_RESOLVE => ["{$host}:443:{$ip}"],
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_MAXFILESIZE => 512 * 1024 * 1024,
                CURLOPT_SSL_OPTIONS => PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') ? CURLSSLOPT_NATIVE_CA : 0,
            ]);
            if (!curl_exec($curl)) {
                $this->journal->record($entry + ['outcome' => 'unconfirmed']);
                throw new RuntimeException('Ошибка загрузки XML 1С — '.curl_error($curl));
            }
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $this->journal->record($entry + ['outcome' => $status === 200 ? 'sent' : 'failed', 'http_status' => $status]);
            if ($status !== 200) {
                throw new RuntimeException("Сервер каталога вернул HTTP {$status}.");
            }
        } finally {
            fclose($stream);
        }
    }

    public function import(string $file, string $url): int
    {
        $xml = new XMLReader();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $staged = false;
        try {
            $xml->open($file, null, LIBXML_NONET | LIBXML_COMPACT);
            DB::statement('CREATE TEMPORARY TABLE catalog_stage AS SELECT * FROM catalog_products WHERE 1 = 0');
            $staged = true;
            $batch = [];
            $count = 0;
            $closed = false;
            while ($xml->read()) {
                if ($xml->depth === 0 && $xml->nodeType === XMLReader::END_ELEMENT && $xml->name === 'tovary') {
                    $closed = true;
                }
                if ($xml->nodeType !== XMLReader::ELEMENT || $xml->depth !== 1 || $xml->name !== 'tovar') {
                    continue;
                }
                $item = simplexml_load_string($xml->readOuterXml(), options: LIBXML_NONET);
                if ($item === false || trim((string) $item->Code) === '' || trim((string) $item->name) === '') {
                    throw new RuntimeException('В XML обнаружена позиция без кода или названия.');
                }
                $batch[] = [
                    'code' => trim((string) $item->Code),
                    'code_im' => trim((string) $item->CodeIM),
                    'article' => trim((string) $item->vendorCode),
                    'name' => trim((string) $item->name),
                    'barcode' => trim((string) $item->Barcode),
                    'photo' => preg_replace('~^http://marsgroup\.ru/~i', 'https://marsgroup.ru/', trim((string) $item->Image)),
                ];
                $count++;
                if (count($batch) === 150) {
                    DB::table('catalog_stage')->insert($batch);
                    $batch = [];
                }
            }
            if (!$closed || !$count || libxml_get_last_error()) {
                throw new RuntimeException('Пустой или повреждённый XML. Предыдущий каталог сохранён.');
            }
            if ($batch) {
                DB::table('catalog_stage')->insert($batch);
            }
            return DB::transaction(function () use ($url, $count) {
                DB::table('catalog_products')->delete();
                DB::table('catalog_products')->insertUsing(
                    ['code', 'code_im', 'article', 'name', 'barcode', 'photo'],
                    DB::table('catalog_stage')->select('code', 'code_im', 'article', 'name', 'barcode', 'photo')
                );
                $this->refreshOrders();
                if (DB::table('wms_settings')->where('id', 1)->value('catalog_url') !== $url) {
                    throw new RuntimeException('Адрес изменился во время загрузки. Повторите обновление.');
                }
                DB::table('wms_settings')->where('id', 1)->update([
                    'catalog_synced_at' => now(), 'catalog_count' => $count, 'catalog_error' => null,
                ]);
                return $count;
            });
        } finally {
            if ($staged) {
                DB::statement('DROP TABLE catalog_stage');
            }
            $xml->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function refreshOrders(): void
    {
        DB::table('shipments')->where('status', 'new')
            ->whereIn('account_id', DB::table('marketplace_accounts')->select('id')->where('client_id', '!=', 'demo')->whereNull('deleted_at'))
            ->lockForUpdate()->chunkById(100, function ($orders) {
                foreach ($orders as $row) {
                    $products = json_decode($row->products, true, flags: JSON_THROW_ON_ERROR);
                    $updated = $this->enrich($products);
                    if ($updated !== $products) {
                        DB::table('shipments')->where('id', $row->id)->where('status', 'new')->update([
                            'products' => json_encode($updated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                            'updated_at' => now(),
                        ]);
                    }
                }
            });
    }

    public function enrich(array $products): array
    {
        foreach ($products as &$product) {
            $item = $this->findProduct($product);
            $photo = $item && str_starts_with($item->photo, 'https://') ? $item->photo : '';
            $fields = [
                'oneArticle' => $item ? ($item->article ?: $item->code) : '',
                'oneName' => $item->name ?? '',
                'barcode' => $item->barcode ?? '',
                'photo' => $photo ?: ($product['ozon_card']['photo'] ?? ''),
            ];
            foreach ($fields as $key => $value) {
                if (empty($product[$key]) || ($product['catalog'][$key] ?? null) === $product[$key]) {
                    if ($value !== '' || isset($product['catalog'][$key])) {
                        $product[$key] = $value;
                        $product['catalog'][$key] = $value;
                    }
                }
            }
        }
        return $products;
    }

    private function findProduct(array $product): ?object
    {
        $article = trim((string) ($product['article'] ?? ''));
        if ($article !== '') {
            foreach (['code_im', 'code', 'article'] as $column) {
                $matches = DB::table('catalog_products')->where($column, $article)->limit(2)->get();
                if ($matches->count() === 1) {
                    return $matches->first();
                }
                if ($matches->count() > 1) {
                    break;
                }
            }
        }

        $barcodes = $product['ozon_card']['barcodes'] ?? [];
        if (!$barcodes) {
            return null;
        }
        $matches = DB::table('catalog_products')->whereIn('barcode', $barcodes)->limit(2)->get();
        return $matches->count() === 1 ? $matches->first() : null;
    }
}
