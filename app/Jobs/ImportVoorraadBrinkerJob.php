<?php

namespace App\Jobs;

use App\Clients\BrinkerApiClient;
use App\Jobs\Middleware\DisconnectsIdleRedis;
use App\Models\IntegrationRun;
use App\Services\BrinkerVoorraadSync;
use App\Services\SupplierStockSummary;
use Diesite\Monitor\Monitor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Sentry;
use Throwable;

/**
 * Nightly Brinker stock sync: fetches Brinker's product list and writes its
 * free stock into voorraad_brinker (see BrinkerVoorraadSync).
 */
class ImportVoorraadBrinkerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * With failOnTimeout and maxExceptions = 1, the second attempt is reached
     * only when the first died silently (worker killed on deploy, OOM). The
     * sync writes absolute values, so a re-run is safe.
     */
    public int $tries = 2;

    public int $timeout = 600;

    public bool $failOnTimeout = true;

    public int $maxExceptions = 1;

    public function __construct(public bool $forceWooCommerceSync = false) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('import-brinker-voorraad'))->expireAfter($this->timeout)->dontRelease(), new DisconnectsIdleRedis()];
    }

    public function handle(BrinkerApiClient $client, BrinkerVoorraadSync $sync): void
    {
        Log::info('ImportVoorraadBrinkerJob: starting (attempt '.$this->attempts().')');

        $summary = [];

        IntegrationRun::track('brinker', function () use ($client, $sync, &$summary): array {
            $summary = $sync->sync($client->products(), $this->forceWooCommerceSync);

            return SupplierStockSummary::fromBrinker($summary);
        });

        Log::info('ImportVoorraadBrinkerJob: completed', $summary);
    }

    public function failed(Throwable $exception): void
    {
        Sentry::captureException($exception);
        Monitor::negative('Brinker voorraad import mislukt', Str::limit($exception->getMessage(), 120), '📦');
        Log::error('ImportVoorraadBrinkerJob: permanently failed', [
            'exception' => $exception->getMessage(),
            'file'      => $exception->getFile(),
            'line'      => $exception->getLine(),
        ]);
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return [self::class];
    }
}
