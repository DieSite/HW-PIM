<?php

namespace App\Services\ExternalSystems;

use App\Listeners\RecordExternalRequest;
use App\Models\ExternalRequestStat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Counts the calls to external systems, per system per hour, for Tools →
 * Externe koppelingen. Laravel HTTP client calls are counted automatically
 * ({@see RecordExternalRequest}); other channels, such as the
 * WooCommerce cURL client and the Eurogros SFTP server, call record() or
 * measure() themselves.
 *
 * Recording never breaks the call it describes: a failure to write the
 * statistic is logged and swallowed.
 */
class ExternalRequestRecorder
{
    public const OTHER = 'overig';

    public function record(string $system, bool $successful, int $durationMs, ?int $status = null, ?string $error = null): void
    {
        try {
            $this->write($system, $successful, max(0, $durationMs), $status, $error);
        } catch (Throwable $exception) {
            Log::warning('ExternalRequestRecorder: could not record a call to '.$system, ['exception' => $exception->getMessage()]);
        }
    }

    /**
     * Run $callback as one call to $system, timing it and counting an
     * exception as a failure. The exception is thrown on.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    public function measure(string $system, callable $callback): mixed
    {
        $startedAt = hrtime(true);

        try {
            $result = $callback();
        } catch (Throwable $exception) {
            $this->record($system, false, self::elapsedMs($startedAt), null, $exception->getMessage());

            throw $exception;
        }

        $this->record($system, true, self::elapsedMs($startedAt));

        return $result;
    }

    /**
     * The configured system a URL belongs to: the first whose host (or a
     * parent domain of it) or path fragment matches, else `overig`.
     */
    public function systemFor(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);

        foreach ((array) config('external_systems.systems') as $key => $system) {
            foreach ((array) ($system['hosts'] ?? []) as $candidate) {
                $candidate = strtolower((string) $candidate);

                if ($candidate !== '' && ($host === $candidate || str_ends_with($host, '.'.$candidate))) {
                    return (string) $key;
                }
            }

            foreach ((array) ($system['paths'] ?? []) as $fragment) {
                if ($fragment !== '' && str_contains($path, (string) $fragment)) {
                    return (string) $key;
                }
            }
        }

        return self::OTHER;
    }

    public static function elapsedMs(int $startedAtNs): int
    {
        return (int) round((hrtime(true) - $startedAtNs) / 1_000_000);
    }

    /**
     * Add the call to its hour's row in one statement, so concurrent workers
     * never lose a count.
     */
    private function write(string $system, bool $successful, int $durationMs, ?int $status, ?string $error): void
    {
        $now = now();
        $error = $successful ? null : Str::limit(trim((string) $error) ?: 'HTTP '.($status ?? '?'), 490);

        $insert = [
            'system'          => $system,
            'hour'            => $now->copy()->startOfHour(),
            'requests'        => 1,
            'failures'        => $successful ? 0 : 1,
            'total_ms'        => $durationMs,
            'max_ms'          => $durationMs,
            'last_status'     => $status,
            'last_error'      => $error,
            'last_error_at'   => $successful ? null : $now,
            'last_success_at' => $successful ? $now : null,
            'created_at'      => $now,
            'updated_at'      => $now,
        ];

        $update = [
            'requests'    => DB::raw('requests + 1'),
            'failures'    => DB::raw('failures + '.($successful ? 0 : 1)),
            'total_ms'    => DB::raw('total_ms + '.$durationMs),
            'max_ms'      => DB::raw("CASE WHEN max_ms < {$durationMs} THEN {$durationMs} ELSE max_ms END"),
            'last_status' => $status,
            'updated_at'  => $now,
        ];

        if ($successful) {
            $update['last_success_at'] = $now;
        } else {
            $update['last_error'] = $error;
            $update['last_error_at'] = $now;
        }

        ExternalRequestStat::query()->toBase()->upsert([$insert], ['system', 'hour'], $update);
    }
}
