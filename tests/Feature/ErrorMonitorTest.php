<?php

use App\Services\ErrorMonitor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('sends a bounded exception fingerprint once without exception or request data', function () {
    Http::preventStrayRequests();
    Http::fake(['https://errors.example.test/ingest' => Http::response([], 204)]);
    config(['operations.monitor.endpoint' => 'https://errors.example.test/ingest', 'operations.monitor.token' => 'test-auth']);
    request()->merge(['phone' => 'test-phone', 'password' => 'test-password']);
    $error = new RuntimeException('test-private-sql-and-api-key');

    report($error);
    report($error);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        $data = $request->data();

        return array_keys($data) === ['service', 'category', 'fingerprint', 'time']
            && $data['service'] === 'kada' && $data['category'] === 'exception'
            && strlen($data['fingerprint']) === 64 && ! str_contains($request->body(), 'test-')
            && $request->hasHeader('Authorization', 'Bearer test-auth');
    });
});

it('does not send monitoring data to an unconfigured or insecure endpoint', function (?string $endpoint) {
    Http::preventStrayRequests();
    config(['operations.monitor.endpoint' => $endpoint]);

    ErrorMonitor::report(new RuntimeException);

    Http::assertNothingSent();
})->with([null, 'http://errors.example.test/ingest']);

it('contains monitoring delivery failures', function () {
    Http::preventStrayRequests();
    Http::fake(['https://errors.example.test/ingest' => Http::failedConnection()]);
    config(['operations.monitor.endpoint' => 'https://errors.example.test/ingest']);

    expect(fn () => ErrorMonitor::report(new RuntimeException))->not->toThrow(Throwable::class);
});
