<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeploymentController extends Controller
{
    public function status(Request $request): array
    {
        $directory = $this->directory($request);
        $versionFile = base_path('RELEASE');

        return [
            'version' => is_file($versionFile) ? trim(file_get_contents($versionFile)) : null,
            'status' => is_file($directory.'/request') ? 'queued' : $this->readStatus($directory),
            'ready' => $this->schedulerReady($directory),
        ];
    }

    public function start(Request $request): JsonResponse
    {
        $directory = $this->directory($request);
        abort_unless($this->schedulerReady($directory), 503, 'Проверьте задание обновления в планировщике ISPmanager.');
        $lock = fopen($directory.'/lock', 'r+');
        abort_if($lock === false, 503, 'Планировщик обновлений недоступен.');

        try {
            abort_unless(flock($lock, LOCK_EX | LOCK_NB), 409, 'Планировщик занят. Повторите попытку через минуту.');
            abort_if(
                is_file($directory.'/request') || $this->readStatus($directory) === 'running',
                409,
                'Обновление уже запланировано или выполняется.',
            );
            abort_if(file_put_contents($directory.'/request', '') === false, 503, 'Не удалось запланировать обновление.');
        } finally {
            fclose($lock);
        }

        return response()->json(['status' => 'queued'], 202);
    }

    private function directory(Request $request): string
    {
        abort_unless($request->user()?->role === 'manager', 403, 'Требуется учётная запись менеджера.');
        abort_unless(config('wms.git_updates'), 404);
        $directory = storage_path('app/deployment');
        abort_unless(is_file($directory.'/lock'), 503, 'Планировщик обновлений недоступен.');

        return $directory;
    }

    private function readStatus(string $directory): string
    {
        return is_file($directory.'/status') ? trim(file_get_contents($directory.'/status')) : 'idle';
    }

    private function schedulerReady(string $directory): bool
    {
        $heartbeat = $directory.'/heartbeat';

        return is_file($heartbeat) && filemtime($heartbeat) >= time() - 180;
    }
}
