<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DeploymentTraffic
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('wms.git_updates')) {
            return $next($request);
        }

        $path = storage_path('app/deployment/traffic.lock');
        abort_unless(is_file($path) && is_readable($path), 503);
        $lock = fopen($path, 'r+');
        abort_if($lock === false, 503);

        try {
            abort_unless(flock($lock, LOCK_SH | LOCK_NB), 503);

            return $next($request);
        } finally {
            fclose($lock);
        }
    }
}
