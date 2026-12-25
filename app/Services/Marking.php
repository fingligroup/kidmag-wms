<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class Marking
{
    public static function identificationCode(string $mark): string
    {
        // True API expects the GTIN and serial number without the GS-delimited verification data.
        return explode("\x1d", $mark, 2)[0];
    }

    public function verify(object $account, array $codes): void
    {
        if ($codes === []) {
            return;
        }
        if ($account->client_id === 'demo') {
            foreach ($codes as $code) {
                abort_unless(preg_match('/\A01[0-9]{14}21DEMO[0-9]*\z/', $code), 422,
                    'Для демо-кабинета используйте демонстрационный код.');
            }
            return;
        }
        $key = DB::table('marking_accounts')->where('inn', $account->marking_inn)->value('api_key');
        abort_unless($key, 422, 'В WMS нужно привязать юрлицо к кабинету Ozon и указать токен True API.');

        try {
            $response = Http::acceptJson()->asJson()->withToken(Crypt::decryptString($key))
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')
                        ? [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA] : [],
                ])->timeout(8)
                ->post(config('wms.true_api_url').'/cises/info', array_values($codes));
        } catch (Throwable $error) {
            report($error);
            abort(502, '«Честный ЗНАК» недоступен. Повторите синхронизацию.');
        }
        abort_if($response->status() === 404, 422, 'Код не найден в «Честном ЗНАКе».');
        abort_if(in_array($response->status(), [401, 403], true), 422,
            '«Честный ЗНАК» не предоставил сведения. Проверьте токен и доступ к товарной группе.');
        abort_if($response->status() === 422, 422, '«Честный ЗНАК» не подтвердил владельца кода.');
        $entries = $response->json();
        abort_unless($response->successful() && is_array($entries) && array_is_list($entries), 502,
            'Не получен ответ от «Честного ЗНАКа». Повторите синхронизацию.');

        $byCode = collect($entries)->keyBy('cisInfo.requestedCis');
        foreach ($codes as $index => $code) {
            $entry = $byCode->get($code, []);
            $owner = $entry['cisInfo']['ownerInn'] ?? '';
            $unit = $index + 1;
            abort_if((string) ($entry['errorCode'] ?? '') === '504', 502, '«Честный ЗНАК» не завершил проверку.');
            abort_unless(($entry['cisInfo']['cis'] ?? null) === $code && empty($entry['errorCode'])
                && preg_match('/\A(?:[0-9]{10}|[0-9]{12})\z/', (string) $owner), 422,
                "Единица №{$unit}. «Честный ЗНАК» не подтвердил владельца кода.");
            abort_unless((string) $owner === $account->marking_inn, 422,
                "Единица №{$unit}. Код маркировки принадлежит другому юрлицу.");
        }
    }
}
