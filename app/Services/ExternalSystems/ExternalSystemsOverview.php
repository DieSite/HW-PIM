<?php

namespace App\Services\ExternalSystems;

use App\Enums\BolSyncEventStatus;
use App\Enums\WooCommerceSyncEventStatus;
use App\Models\AiDescriptionRun;
use App\Models\BolComCredential;
use App\Models\BolSyncEvent;
use App\Models\CompetitorPrice;
use App\Models\DropboxConnection;
use App\Models\ExternalRequestStat;
use App\Models\IntegrationRun;
use App\Models\WooCommerceSyncEvent;
use App\Models\WooCommerceSyncQueueEntry;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The figures behind Tools → Externe koppelingen: per external system its
 * call counts, failures and response times ({@see ExternalRequestRecorder}),
 * its recent sync runs ({@see IntegrationRun}) and what the PIM already keeps
 * about it elsewhere, such as the Bol.com sync events. Each system gets a
 * health status from those figures.
 *
 * @phpstan-type Window array{requests: int, failures: int, failure_rate: float, avg_ms: int|null, max_ms: int|null}
 * @phpstan-type Fact array{label: string, value: string, tone?: string}
 */
class ExternalSystemsOverview
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const ERROR = 'error';

    public const IDLE = 'idle';

    public const DAYS = 14;

    /**
     * Labels for the keys of a run's summary.
     */
    private const SUMMARY_LABELS = [
        'supplier_products'  => 'Producten bij leverancier',
        'in_stock_products'  => 'Daarvan op voorraad',
        'total_stock'        => 'Totale voorraad (stuks)',
        'matched_eans'       => 'EAN\'s gekoppeld aan onze producten',
        'unmatched_eans'     => 'EAN\'s die wij niet hebben',
        'updated'            => 'Voorraad gewijzigd',
        'not_in_feed'        => 'Met voorraad, maar niet meer bij leverancier',
        'prijzen_bijgewerkt' => 'Concurrentprijzen ververst',
        'prijzen_omlaag'     => 'Onze prijzen omlaag',
        'prijzen_omhoog'     => 'Onze prijzen omhoog',
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public function systems(): array
    {
        $now = CarbonImmutable::now();
        $stats = ExternalRequestStat::query()
            ->where('hour', '>=', $now->subDays(self::DAYS - 1)->startOfDay())
            ->get()
            ->groupBy('system');

        $runs = IntegrationRun::query()
            ->where('started_at', '>=', $now->subDays(30))
            ->orderByDesc('started_at')
            ->get()
            ->groupBy('system');

        $systems = [];

        foreach ((array) config('external_systems.systems') as $key => $config) {
            $systemStats = $stats->get($key, collect());
            $systemRuns = $runs->get($key, collect())->take(7)->values();

            if ($key === ExternalRequestRecorder::OTHER && $systemStats->isEmpty()) {
                continue;
            }

            $system = [
                'key'          => $key,
                'label'        => $config['label'],
                'description'  => $config['description'] ?? null,
                'expected'     => $config['expected_every_hours'] ?? null,
                'day'          => $this->window($systemStats, $now->subDay()),
                'week'         => $this->window($systemStats, $now->subDays(7)),
                'daily'        => $this->daily($systemStats, $now),
                'last_success' => $systemStats->max('last_success_at'),
                'last_error'   => $systemStats->sortByDesc('last_error_at')->first(fn (ExternalRequestStat $stat): bool => $stat->last_error_at !== null),
                'runs'         => $systemRuns,
                'facts'        => $this->facts($key, $now),
            ];

            $system['last_activity'] = $this->lastActivity($system);
            [$system['status'], $system['status_reason']] = $this->health($system, $now);

            $systems[] = $system;
        }

        return $systems;
    }

    /**
     * @param  array<string, mixed>|null  $summary
     * @return list<array{label: string, value: string}>
     */
    public function summaryLines(?array $summary): array
    {
        return collect($summary ?? [])
            ->map(fn (mixed $value, string $key): array => [
                'label' => self::SUMMARY_LABELS[$key] ?? $key,
                'value' => is_numeric($value) ? number_format((float) $value, 0, ',', '.') : (string) json_encode($value),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, ExternalRequestStat>  $stats
     * @return Window
     */
    private function window(Collection $stats, CarbonInterface $since): array
    {
        $hours = $stats->filter(fn (ExternalRequestStat $stat): bool => $stat->hour->gte($since->startOfHour()));
        $requests = (int) $hours->sum('requests');
        $failures = (int) $hours->sum('failures');

        return [
            'requests'     => $requests,
            'failures'     => $failures,
            'failure_rate' => $requests > 0 ? round($failures / $requests * 100, 1) : 0.0,
            'avg_ms'       => $requests > 0 ? (int) round($hours->sum('total_ms') / $requests) : null,
            'max_ms'       => $requests > 0 ? (int) $hours->max('max_ms') : null,
        ];
    }

    /**
     * Calls and failures per day, oldest first, for the bar chart.
     *
     * @param  Collection<int, ExternalRequestStat>  $stats
     * @return list<array{date: CarbonImmutable, requests: int, failures: int}>
     */
    private function daily(Collection $stats, CarbonImmutable $now): array
    {
        $byDay = $stats->groupBy(fn (ExternalRequestStat $stat): string => $stat->hour->toDateString());
        $days = [];

        for ($offset = self::DAYS - 1; $offset >= 0; $offset--) {
            $date = $now->subDays($offset)->startOfDay();
            $hours = $byDay->get($date->toDateString(), collect());
            $days[] = ['date' => $date, 'requests' => (int) $hours->sum('requests'), 'failures' => (int) $hours->sum('failures')];
        }

        return $days;
    }

    /**
     * @param  array<string, mixed>  $system
     */
    private function lastActivity(array $system): ?CarbonInterface
    {
        /** @var Collection<int, IntegrationRun> $runs */
        $runs = $system['runs'];

        return collect([
            $system['last_success'],
            $system['last_error']?->last_error_at,
            $runs->first()?->started_at,
        ])->filter()->sortDesc()->first();
    }

    /**
     * @param  array<string, mixed>  $system
     * @return array{0: string, 1: string}
     */
    private function health(array $system, CarbonImmutable $now): array
    {
        /** @var IntegrationRun|null $lastRun */
        $lastRun = $system['runs']->first();
        $day = $system['day'];
        $lastError = $system['last_error'];

        if ($lastRun?->status === IntegrationRun::FAILED) {
            return [self::ERROR, 'De laatste run is mislukt: '.$lastRun->error];
        }

        if ($day['requests'] >= 5 && $day['failure_rate'] >= 25) {
            return [self::ERROR, "{$day['failure_rate']}% van de verzoeken van het afgelopen etmaal mislukte."];
        }

        if ($lastError !== null && $lastError->last_error_at->gte($now->subDay())
            && ($system['last_success'] === null || $lastError->last_error_at->gt($system['last_success']))) {
            return [self::ERROR, 'Het laatste verzoek mislukte.'];
        }

        if ($lastRun?->status === IntegrationRun::RUNNING && $lastRun->started_at->lt($now->subHours(3))) {
            return [self::WARN, 'De laatste run is na '.$lastRun->started_at->diffForHumans($now, true).' nog niet afgerond; mogelijk afgebroken.'];
        }

        if ($system['last_activity'] === null) {
            return [self::IDLE, 'Nog geen gegevens sinds de meting begon.'];
        }

        if ($system['expected'] !== null && $system['last_activity']->lt($now->subHours((int) $system['expected']))) {
            return [self::WARN, 'Al '.$system['last_activity']->diffForHumans($now, true).' geen contact; normaal minstens elke '.$system['expected'].' uur.'];
        }

        if ($day['failures'] > 0) {
            return [self::WARN, "{$day['failures']} van de {$day['requests']} verzoeken van het afgelopen etmaal mislukten."];
        }

        return [self::OK, 'Werkt.'];
    }

    /**
     * What the PIM already records about a system outside these statistics.
     *
     * @return list<Fact>
     */
    private function facts(string $system, CarbonImmutable $now): array
    {
        return match ($system) {
            'woocommerce'      => $this->wooCommerceFacts($now),
            'bol'              => $this->bolFacts($now),
            'competitors'      => $this->competitorFacts($now),
            'dropbox'          => $this->dropboxFacts(),
            'openai', 'gemini' => $this->aiFacts($system, $now),
            default            => [],
        };
    }

    /**
     * @return list<Fact>
     */
    private function wooCommerceFacts(CarbonImmutable $now): array
    {
        $events = WooCommerceSyncEvent::query()
            ->where('created_at', '>=', $now->subDays(7))
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $waiting = WooCommerceSyncQueueEntry::query()->whereNull('claimed_at');
        $oldestWaiting = (clone $waiting)->min('created_at');

        return [
            self::fact('Productsyncs gelukt (7 dagen)', $events->get(WooCommerceSyncEventStatus::Success->value, 0)),
            self::fact('Productsyncs mislukt (7 dagen)', $events->get(WooCommerceSyncEventStatus::Failed->value, 0), 'error'),
            self::fact('In de sync-wachtrij', $waiting->count()),
            self::fact('Nu bezig', WooCommerceSyncQueueEntry::query()->whereNotNull('claimed_at')->count()),
            ['label' => 'Wacht het langst sinds', 'value' => $oldestWaiting ? CarbonImmutable::parse($oldestWaiting)->diffForHumans($now) : '—'],
        ];
    }

    /**
     * @return list<Fact>
     */
    private function bolFacts(CarbonImmutable $now): array
    {
        $events = BolSyncEvent::query()
            ->where('created_at', '>=', $now->subDays(7))
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            self::fact('Sync-stappen gelukt (7 dagen)', $events->get(BolSyncEventStatus::Success->value, 0)),
            self::fact('Sync-stappen mislukt (7 dagen)', $events->get(BolSyncEventStatus::Failed->value, 0), 'error'),
            self::fact('Wachtend op Bol.com', $events->get(BolSyncEventStatus::Pending->value, 0)),
            self::fact('Gekoppelde Bol.com-accounts', BolComCredential::query()->count()),
        ];
    }

    /**
     * @return list<Fact>
     */
    private function competitorFacts(CarbonImmutable $now): array
    {
        $staleAfter = $now->subDays(CompetitorPrice::maxAgeDays());
        $total = CompetitorPrice::query()->count();
        $fresh = CompetitorPrice::query()->where('scraped_at', '>=', $staleAfter)->count();

        $lastByShop = CompetitorPrice::query()
            ->selectRaw('shop, MAX(scraped_at) as last_scraped_at')
            ->groupBy('shop')
            ->pluck('last_scraped_at', 'shop');

        $silentShops = $lastByShop
            ->filter(fn (?string $lastScrapedAt): bool => $lastScrapedAt === null || CarbonImmutable::parse($lastScrapedAt)->lt($now->subDays(2)))
            ->keys()
            ->sort()
            ->values();

        return [
            self::fact('Concurrentprijzen', $total),
            ['label' => 'Daarvan actueel (≤ '.CompetitorPrice::maxAgeDays().' dagen)', 'value' => $total > 0 ? number_format($fresh, 0, ',', '.').' ('.round($fresh / $total * 100).'%)' : '0'],
            self::fact('Winkels', $lastByShop->count()),
            [
                'label' => 'Winkels zonder verse prijs (> 2 dagen)',
                'value' => $silentShops->isEmpty() ? 'geen' : $silentShops->implode(', '),
                'tone'  => $silentShops->isEmpty() ? null : 'warn',
            ],
        ];
    }

    /**
     * @return list<Fact>
     */
    private function dropboxFacts(): array
    {
        $connection = DropboxConnection::query()->latest()->first();

        if ($connection === null) {
            return [['label' => 'Gekoppeld account', 'value' => 'Niet gekoppeld', 'tone' => 'warn']];
        }

        return [
            ['label' => 'Gekoppeld account', 'value' => trim($connection->account_name.' '.($connection->account_email ? "({$connection->account_email})" : '')) ?: 'Onbekend'],
            ['label' => 'Gekoppeld sinds', 'value' => $connection->created_at?->format('d-m-Y') ?? '—'],
        ];
    }

    /**
     * @return list<Fact>
     */
    private function aiFacts(string $driver, CarbonImmutable $now): array
    {
        $runs = AiDescriptionRun::query()
            ->where('driver', $driver)
            ->where('created_at', '>=', $now->subDays(30))
            ->get(['generated_count', 'failed_count']);

        return [
            self::fact('AI-teksten-runs (30 dagen)', $runs->count()),
            self::fact('Teksten gegenereerd (30 dagen)', $runs->sum('generated_count')),
            self::fact('Teksten mislukt (30 dagen)', $runs->sum('failed_count'), 'error'),
        ];
    }

    /**
     * @return Fact
     */
    private static function fact(string $label, int|float|string $count, ?string $toneWhenPositive = null): array
    {
        $fact = ['label' => $label, 'value' => number_format((float) $count, 0, ',', '.')];

        if ($toneWhenPositive !== null && (float) $count > 0) {
            $fact['tone'] = $toneWhenPositive;
        }

        return $fact;
    }
}
