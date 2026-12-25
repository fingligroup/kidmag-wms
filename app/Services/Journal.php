<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class Journal
{
    private const PAGE_SIZE = 30;

    public function enabled(): bool
    {
        return (bool) DB::table('wms_settings')->where('id', 1)->value('journal_enabled');
    }

    public function record(array $entry): void
    {
        try {
            $line = json_encode($entry + ['timestamp' => now()->toIso8601String()],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL;
            if (file_put_contents(storage_path('logs/wms-journal.log'), $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
                throw new RuntimeException('Не удалось записать событие журнала WMS.');
            }
        } catch (Throwable $error) {
            report($error);
        }
    }

    public function page(string $source, ?int $cursor): array
    {
        if ($source === 'picking') {
            $events = DB::table('picking_events as e')
                ->join('shipments as s', 's.id', '=', 'e.shipment_id')
                ->join('marketplace_accounts as a', 'a.id', '=', 's.account_id')
                ->join('users as u', 'u.id', '=', 'e.worker_id')
                ->select('e.id as operation_id', 'e.description', 'e.created_at', 'u.name as actor',
                    'u.role as actor_role', 's.posting', 'a.name as account')
                ->orderByDesc('e.created_at')->orderByDesc('e.id')
                ->offset($cursor ?? 0)->limit(self::PAGE_SIZE + 1)->get();
            return [
                'entries' => $events->take(self::PAGE_SIZE)->map(fn ($event) => [
                    ...(array) $event,
                    'timestamp' => Carbon::parse($event->created_at, 'UTC')->toIso8601String(),
                    'details' => ['Отправление' => $event->posting],
                ])->values(),
                'next' => $events->count() > self::PAGE_SIZE ? ($cursor ?? 0) + self::PAGE_SIZE : null,
            ];
        }

        $test = $source === 'test';
        $path = storage_path('logs/'.($test ? 'marketplace-test.log' : 'wms-journal.log'));
        $entries = [];
        $next = null;
        foreach ($this->linesFromEnd($path, $cursor) as $offset => $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry) || !isset($entry['timestamp'], $entry['description'])) {
                continue;
            }
            if (count($entries) === self::PAGE_SIZE) {
                $next = $lastOffset;
                break;
            }
            $lastOffset = $offset;
            unset($entry['request']['headers']);
            if ($test) {
                $entry['outcome'] = 'simulated';
            }
            $entries[] = $entry;
        }

        $operationIds = array_column(array_filter($entries, fn ($entry) => !isset($entry['actor_id'])), 'operation_id');
        $workers = $operationIds
            ? DB::table('picking_events')->whereIn('id', $operationIds)->pluck('worker_id', 'id')
            : collect();
        $userIds = array_unique([...array_column($entries, 'actor_id'), ...$workers->values()->all()]);
        $users = $userIds ? DB::table('users')->whereIn('id', $userIds)->get(['id', 'name', 'role'])->keyBy('id') : collect();
        foreach ($entries as &$entry) {
            $user = $users->get($entry['actor_id'] ?? $workers->get($entry['operation_id'] ?? '', 0));
            $entry['actor'] = $entry['actor'] ?? $user?->name;
            $entry['actor_role'] = $entry['actor_role'] ?? $user?->role;
        }
        unset($entry);

        return ['entries' => $entries, 'next' => $next];
    }

    private function linesFromEnd(string $path, ?int $cursor): iterable
    {
        if (!is_file($path)) {
            return;
        }
        $file = fopen($path, 'rb');
        if (!$file) {
            throw new RuntimeException('Не удалось открыть журнал WMS.');
        }

        try {
            if (!flock($file, LOCK_SH)) {
                throw new RuntimeException('Не удалось прочитать журнал WMS.');
            }

            // New appends do not move earlier line boundaries.
            $position = min($cursor ?? PHP_INT_MAX, fstat($file)['size']);
            $partial = '';
            while ($position > 0) {
                $size = min(8192, $position);
                $position -= $size;
                if (fseek($file, $position) !== 0 || ($chunk = fread($file, $size)) === false || strlen($chunk) !== $size) {
                    throw new RuntimeException('Не удалось прочитать журнал WMS.');
                }
                $buffer = $chunk.$partial;
                $lines = explode("\n", $buffer);
                $offset = $position + strlen($buffer) + 1;
                for ($i = count($lines) - 1; $i >= ($position > 0 ? 1 : 0); $i--) {
                    $offset -= strlen($lines[$i]) + 1;
                    if (trim($lines[$i]) !== '') {
                        yield $offset => $lines[$i];
                    }
                }
                $partial = $lines[0];
            }
        } finally {
            fclose($file);
        }
    }
}
