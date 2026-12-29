<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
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

    public function checkConnection(object $account): array
    {
        if (!$account->api_key) {
            return ['connected' => false, 'log' => ['API-ключ организации не задан.']];
        }

        try {
            $token = Crypt::decryptString($account->api_key);
        } catch (DecryptException) {
            return ['connected' => false, 'log' => ['Не удалось расшифровать сохранённый API-ключ.']];
        }
        if ($token === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
            return ['connected' => false, 'log' => ['Сохранённый API-ключ имеет неверный формат.']];
        }

        $url = rtrim(config('wms.true_api_url'), '/').'/participants?'.http_build_query(['inns' => $account->inn]);
        $diagnostics = [
            'connected' => false,
            'request' => "GET {$url}\nAccept: application/json\nAuthorization: Bearer {$token}\n\nТело запроса отсутствует.",
        ];
        try {
            $response = $this->trueApi($token)->get($url);
        } catch (ConnectionException $error) {
            $diagnostics['log'] = [
                'Не удалось получить ответ от «Честного ЗНАКа».',
                $this->safeText($error->getMessage(), [$token]) ?? 'Ошибка сетевого подключения.',
            ];
            return $diagnostics;
        }

        $contentType = $response->header('Content-Type');
        $rawBody = $response->body();
        $responseText = 'HTTP '.$response->status().($contentType === '' ? '' : "\nContent-Type: ".$contentType);
        $responseText .= "\n\n".($rawBody === '' ? 'Тело ответа отсутствует.' : $rawBody);
        $escapedToken = substr(json_encode($token, JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
        $diagnostics['response'] = mb_scrub(strtr($responseText, [
            $token => '[скрыто]',
            $escapedToken => '[скрыто]',
            rawurlencode($token) => '[скрыто]',
        ]), 'UTF-8');

        $body = $response->json();
        $participant = is_array($body) ? ($body[0] ?? $body) : null;
        $detail = $this->errorDetail($participant, [$token]);
        if (!$response->successful() || $detail !== null || !empty($participant['error_code'])) {
            $diagnostics['log'] = [$detail ?? match ($response->status()) {
                401 => 'Токен True API не принят. Получите новый токен аутентификации.',
                403 => 'Доступ запрещён. Проверьте права токена True API.',
                default => '«Честный ЗНАК» вернул ошибку.',
            }];
        } elseif (!is_array($participant) || ($participant['inn'] ?? null) !== $account->inn) {
            $diagnostics['log'] = ['В ответе True API отсутствует участник с указанным ИНН.'];
        } elseif (empty($participant['statusInn'])) {
            // The public response shows the INN without confirming access for its owner.
            $diagnostics['log'] = ['True API вернул только общедоступные сведения. Проверьте токен и ИНН организации.'];
        } else {
            $diagnostics['connected'] = true;
        }

        return $diagnostics;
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
        $organizations = DB::table('marking_accounts')->get(['inn', 'name', 'api_key']);
        $linked = $organizations->firstWhere('inn', '===', $account->marking_inn);
        $orderName = $this->normalizeEntityName($orderEntity ?? '');
        abort_if($orderName === '' && !$linked, 422,
            'В WMS не указано юрлицо отправления. Заполните его в настройках кабинета Ozon.');
        $matches = $organizations->filter(fn ($row) => $this->normalizeEntityName($row->name) === $orderName);
        $seller = $matches->count() === 1 ? $matches->first() : null;
        if ($linked && ($orderName === '' || $matches->containsStrict('inn', $linked->inn))) {
            $seller ??= $linked;
        }
        abort_if($matches->count() > 1 && !$seller, 422,
            'В настройках «Честного ЗНАКа» несколько записей для юрлица заказа. Выберите нужное юрлицо по ИНН в кабинете Ozon.');

        $credentials = $this->credentialsForOrder($organizations, $linked, $seller);
        $expectedInn = $seller?->inn;
        $expected = 'Юрлицо отправления — '.($orderEntity ?: $credentials->name)
            .($expectedInn === null ? '.' : " (ИНН {$expectedInn}).");

        try {
            $token = Crypt::decryptString($credentials->api_key);
            $response = $this->trueApi($token)->asJson()->post('/cises/info', array_values($codes));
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
        $confirmedInn = $expectedInn;
        foreach ($codes as $index => $code) {
            $entry = $byCode->get($code, []);
            $owner = (string) ($entry['cisInfo']['ownerInn'] ?? '');
            $unit = $index + 1;
            $detail = $this->errorDetail($entry, $sensitive) ?? 'Не подтвердил владельца кода.';
            $errorCode = (string) ($entry['errorCode'] ?? '');
            abort_unless(($entry['cisInfo']['cis'] ?? null) === $code && empty($entry['errorCode'])
                && preg_match('/\A(?:[0-9]{10}|[0-9]{12})\z/', $owner), $errorCode === '504' ? 502 : 422,
                $prefix.": единица №{$unit}. {$detail}");
            $ownerName = $this->safeText($entry['cisInfo']['ownerName'] ?? null, $sensitive);
            $ownerLabel = $ownerName === null ? "ИНН {$owner}" : "{$ownerName} (ИНН {$owner})";
            $unitMessage = $prefix.": единица №{$unit}. Владелец кода — {$ownerLabel}.";
            if ($confirmedInn === null) {
                abort_if($ownerName === null, 422, $unitMessage
                    .' В ответе API нет названия владельца, а ИНН продавца заказа неизвестен.');
                abort_unless($this->sameOwnerName($orderName, $ownerName, $owner), 422, $unitMessage
                    .' Название владельца не совпадает с юрлицом заказа.');
                $confirmedInn = $owner;
            }
            abort_if($owner !== $confirmedInn, 422, $unitMessage.' ИНН не совпадает.');
            $owners[$ownerLabel] = true;
        }
        return $prefix.': владелец подтверждён — '.implode(', ', array_keys($owners)).'.';
    }

    private function trueApi(string $token): PendingRequest
    {
        return Http::baseUrl(config('wms.true_api_url'))->acceptJson()->withToken($token)
            ->withOptions([
                'allow_redirects' => false,
                'curl' => PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')
                    ? [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA] : [],
            ])->timeout(8);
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

    private function credentialsForOrder(Collection $organizations, ?object $linked, ?object $seller): object
    {
        if (filled($linked?->api_key)) {
            return $linked;
        }
        if (filled($seller?->api_key)) {
            return $seller;
        }

        $available = $organizations->filter(fn ($row) => filled($row->api_key));
        abort_if($available->isEmpty(), 422, 'В настройках «Честного ЗНАКа» нет токена True API.');
        abort_if($available->count() > 1, 422,
            'В настройках «Честного ЗНАКа» несколько токенов. Выберите организацию для запросов в настройках кабинета Ozon.');
        return $available->first();
    }

    private function sameOwnerName(string $orderName, string $ownerName, string $ownerInn): bool
    {
        $ownerName = $this->normalizeEntityName($ownerName);
        if (strlen($ownerInn) === 12) {
            $entrepreneur = '/\A(?:ип|индивидуальный предприниматель) /u';
            $orderName = preg_replace($entrepreneur, '', $orderName);
            $ownerName = preg_replace($entrepreneur, '', $ownerName);
        }
        return $orderName !== '' && $ownerName === $orderName;
    }

    private function normalizeEntityName(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/[\s\p{Z}"«»„“”]+/u', ' ', $name)));
    }
}
