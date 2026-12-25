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

    public function verify(object $account, array $codes, ?string $orderEntity): ?string
    {
        if ($codes === []) {
            return null;
        }
        if ($account->client_id === 'demo') {
            foreach ($codes as $code) {
                abort_unless(preg_match('/\A01[0-9]{14}21DEMO[0-9]*\z/', $code), 422,
                    'Для демо-кабинета используйте демонстрационный код.');
            }
            return null;
        }
        $organization = $this->organizationForOrder($account, $orderEntity);
        abort_unless($organization?->api_key, 422, 'В WMS нужен токен True API для юрлица этого отправления.');
        $expected = 'Юрлицо отправления — '.($orderEntity ?: $organization->name)." (ИНН {$organization->inn}).";

        try {
            $token = Crypt::decryptString($organization->api_key);
            $response = Http::acceptJson()->asJson()->withToken($token)
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')
                        ? [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA] : [],
                ])->timeout(8)
                ->post(config('wms.true_api_url').'/cises/info', array_values($codes));
        } catch (Throwable $error) {
            report($error);
            abort(502, $expected."\n«Честный ЗНАК» недоступен. Повторите синхронизацию.");
        }
        $entries = $response->json();
        $status = $response->status();
        $prefix = $expected."\n«Честный ЗНАК» (HTTP {$status})";
        $sensitive = [$token, ...array_values($codes)];
        if (!$response->successful()) {
            $fallback = match ($status) {
                401 => 'Токен True API не принят. Получите новый токен аутентификации.',
                403 => 'Доступ к сведениям запрещён. Проверьте права и договор по товарной группе.',
                404 => 'Код не найден.',
                422 => 'Сведения о владельце недоступны.',
                default => 'Не удалось получить сведения. Повторите синхронизацию.',
            };
            $entry = $entries[0] ?? $entries;
            abort(in_array($status, [401, 403, 404, 422], true) ? 422 : 502,
                $prefix.': '.($this->errorDetail($entry, $sensitive) ?? $fallback));
        }
        if (count($codes) === 1 && is_array($entries['cisInfo'] ?? null)) {
            $entries = [$entries];
        }
        abort_unless(is_array($entries) && array_is_list($entries), 502, $prefix.': ответ в неожиданном формате.');

        $byCode = collect($entries)->keyBy('cisInfo.requestedCis');
        $owners = [];
        foreach ($codes as $index => $code) {
            $entry = $byCode->get($code, []);
            $owner = $entry['cisInfo']['ownerInn'] ?? '';
            $unit = $index + 1;
            $detail = $this->errorDetail($entry, $sensitive) ?? 'Не подтвердил владельца кода.';
            $errorCode = (string) ($entry['errorCode'] ?? '');
            abort_unless(($entry['cisInfo']['cis'] ?? null) === $code && empty($entry['errorCode'])
                && preg_match('/\A(?:[0-9]{10}|[0-9]{12})\z/', (string) $owner), $errorCode === '504' ? 502 : 422,
                $prefix.": единица №{$unit}. {$detail}");
            $ownerName = $this->safeText($entry['cisInfo']['ownerName'] ?? null, $sensitive);
            $ownerLabel = $ownerName === null ? "ИНН {$owner}" : "{$ownerName} (ИНН {$owner})";
            if ((string) $owner !== $organization->inn) {
                abort(422, $prefix.": единица №{$unit}. Владелец кода — {$ownerLabel}. ИНН не совпадает.");
            }
            $owners[$ownerLabel] = true;
        }
        return $prefix.': владелец подтверждён — '.implode(', ', array_keys($owners)).'.';
    }

    private function errorDetail(mixed $entry, array $sensitive): ?string
    {
        return $this->safeText($entry['error_message'] ?? $entry['errorMessage'] ?? $entry['error_description']
            ?? $entry['message'] ?? $entry['error'] ?? null, $sensitive);
    }

    private function safeText(mixed $value, array $sensitive): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $text = trim(preg_replace('/[\p{C}\s]+/u', ' ', str_replace($sensitive, '[скрыто]', $value)) ?? '');
        return $text === '' ? null : mb_substr($text, 0, 300);
    }

    private function organizationForOrder(object $account, ?string $orderEntity): ?object
    {
        $organizations = DB::table('marking_accounts');
        if ($account->marking_inn) {
            return $organizations->where('inn', $account->marking_inn)->first();
        }

        $name = $this->normalizeEntityName($orderEntity ?? '');
        abort_if($name === '', 422, 'В WMS не указано юрлицо отправления. Заполните его в настройках кабинета Ozon.');
        $matches = $organizations->get()->filter(fn ($row) => $this->normalizeEntityName($row->name) === $name);
        abort_if($matches->isEmpty(), 422, "В настройках «Честного ЗНАКа» нет записи для {$orderEntity}. Проверьте название или выберите юрлицо по ИНН в кабинете Ozon.");
        abort_if($matches->count() > 1, 422, "В настройках «Честного ЗНАКа» несколько записей для {$orderEntity}. Выберите нужное юрлицо по ИНН в кабинете Ozon.");
        return $matches->first();
    }

    private function normalizeEntityName(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/[\s\p{Z}"«»„“”]+/u', ' ', $name)));
    }
}
