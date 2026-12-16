<?php

namespace App\Listeners;

use App\Services\ExternalSystems\ExternalRequestRecorder;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Str;

/**
 * Counts every call made with Laravel's HTTP client for Tools → Externe
 * koppelingen: a 4xx/5xx response or a connection that never got one counts
 * as a failure. Each retry is a call of its own.
 */
class RecordExternalRequest
{
    public function __construct(private ExternalRequestRecorder $recorder) {}

    public function handleResponse(ResponseReceived $event): void
    {
        $response = $event->response;
        $failed = $response->failed();

        $this->recorder->record(
            $this->recorder->systemFor($event->request->url()),
            ! $failed,
            (int) round(((float) ($response->handlerStats()['total_time'] ?? 0)) * 1000),
            $response->status(),
            $failed ? 'HTTP '.$response->status().': '.Str::limit(trim(strip_tags($response->body())), 200) : null,
        );
    }

    public function handleFailure(ConnectionFailed $event): void
    {
        $this->recorder->record(
            $this->recorder->systemFor($event->request->url()),
            false,
            0,
            null,
            'Geen verbinding: '.$event->exception->getMessage(),
        );
    }
}
