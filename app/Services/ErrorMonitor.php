<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

class ErrorMonitor
{
    public static function report(Throwable $error): void
    {
        try {
            $endpoint = config('operations.monitor.endpoint');
            if (! is_string($endpoint) || ! filter_var($endpoint, FILTER_VALIDATE_URL)
                || parse_url($endpoint, PHP_URL_SCHEME) !== 'https') {
                return;
            }

            $request = Http::withoutRedirecting()->connectTimeout(1)->timeout(2);
            if ($token = config('operations.monitor.token')) {
                $request->withToken($token);
            }
            $request->post($endpoint, [
                'service' => 'kada',
                'category' => match (true) {
                    $error instanceof QueryException => 'database',
                    $error instanceof ConnectionException => 'connection',
                    $error instanceof \Error => 'runtime',
                    default => 'exception',
                },
                'fingerprint' => hash('sha256', $error::class.'|'.basename($error->getFile()).'|'.$error->getLine()),
                'time' => gmdate(DATE_ATOM),
            ]);
        } catch (Throwable) {
            // Reporting failures must not recursively report or expose HTTP details.
        }
    }
}
