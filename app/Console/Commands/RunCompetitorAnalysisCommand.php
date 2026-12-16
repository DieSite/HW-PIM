<?php

namespace App\Console\Commands;

use App\Jobs\Concerns\HordeurenScraperEnvironment;
use App\Models\CompetitorPrice;
use App\Models\IntegrationRun;
use App\Models\ProductPriceHistory;
use App\Services\CompetitorCatalogExporter;
use Diesite\Monitor\Monitor;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

class RunCompetitorAnalysisCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'pricing:run-competitor-analysis
                            {--skip-scrape : Skip the Node scraper and only (re)import the existing SQLite DB}
                            {--no-recompute : Import competitor prices without recomputing/syncing our prices}
                            {--no-report : Skip the report mail at the end of the run}';

    /**
     * @var string
     */
    protected $description = 'Run the full competitor-price pipeline: Node scraper (rebuild SQLite) then import + recompute + sync.';

    public function handle(): int
    {
        if (! $this->analysisEnabled()) {
            $this->warn('Concurrentie-analyse staat uit (Configuratie → Prijsstelling). Overgeslagen.');

            return self::SUCCESS;
        }

        $startedAt = now();
        $run = IntegrationRun::start('competitors');

        try {
            if (! $this->option('skip-scrape') && ! $this->runScraper()) {
                Monitor::negative('Concurrentieanalyse mislukt', 'De scraper is niet afgerond', '💶');
                $run->fail('De scraper is niet afgerond.');

                return self::FAILURE;
            }

            $exitCode = $this->call('pricing:import-competitor-prices', [
                '--no-recompute' => (bool) $this->option('no-recompute'),
                '--prune'        => true,
            ]);

            if ($exitCode !== self::SUCCESS) {
                Monitor::negative('Concurrentieanalyse mislukt', 'Import van concurrentprijzen is mislukt', '💶');
                $run->fail('De import van de concurrentprijzen is mislukt.');

                return $exitCode;
            }

            $changes = $this->priceChanges($startedAt);
            $run->succeed([
                'prijzen_bijgewerkt' => CompetitorPrice::query()->where('scraped_at', '>=', $startedAt)->count(),
                'prijzen_omlaag'     => $changes['down'],
                'prijzen_omhoog'     => $changes['up'],
            ]);

            $this->reportToMonitor($changes);
            $this->mailReport($startedAt);

            return $exitCode;
        } catch (\Throwable $e) {
            Monitor::negative('Concurrentieanalyse mislukt', Str::limit($e->getMessage(), 120), '💶');
            $run->fail($e->getMessage());

            throw $e;
        }
    }

    /**
     * `--audit-fix` lets the nightly audit delete rejected couplings that no
     * scraper has re-confirmed for two days. Without it the audit only
     * reported, and wrong couplings from June (Ulva priced from the Ulva Black
     * page, Ace 7299 from the 6979 page) stayed in the store and in every
     * report. The import that follows (`--prune`) removes them from
     * competitor_prices. See competitor-analysis/catalog-volledig/audit-prices.js.
     *
     * @return list<string>
     */
    protected function scraperArguments(): array
    {
        return ['catalog-volledig/run.js', '--audit-fix'];
    }

    /**
     * How many of our prices this run lowered and raised.
     *
     * @return array{down: int, up: int}
     */
    private function priceChanges(Carbon $startedAt): array
    {
        $changes = ProductPriceHistory::query()
            ->where('changed_at', '>=', $startedAt)
            ->selectRaw('SUM(new_price < old_price) as down, SUM(new_price > old_price) as up')
            ->first();

        return ['down' => (int) $changes?->down, 'up' => (int) $changes?->up];
    }

    /**
     * Push the run's price movement to the DieSite TV board.
     *
     * @param  array{down: int, up: int}  $changes
     */
    private function reportToMonitor(array $changes): void
    {
        Monitor::positive(
            'Concurrentieanalyse klaar',
            sprintf('%d prijzen omlaag · %d prijzen omhoog', $changes['down'], $changes['up']),
            '💶'
        );
    }

    /**
     * Mail the report covering everything this run changed.
     *
     * A failing report must not turn a successful price run into a failed one —
     * the prices are already live and correct at this point, so the mail is
     * reported and swallowed rather than re-raised.
     */
    private function mailReport(Carbon $startedAt): void
    {
        if ($this->option('no-report')) {
            return;
        }

        // Zonder recompute is er per definitie niets gewijzigd om over te
        // rapporteren: dan is dit alleen een import van concurrentprijzen.
        if ($this->option('no-recompute')) {
            $this->info('Rapportmail overgeslagen (--no-recompute: er zijn geen prijzen gewijzigd).');

            return;
        }

        try {
            $this->call('pricing:mail-competitor-report', [
                '--since' => $startedAt->toDateTimeString(),
            ]);
        } catch (\Throwable $e) {
            $this->error('Rapportmail mislukt: '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * Whether the competitor analysis is enabled in the admin configuration
     * (Configuration → Prijsstelling). Defaults to enabled when never set, so
     * existing installs keep running until an admin explicitly turns it off.
     */
    private function analysisEnabled(): bool
    {
        $configured = core()->getConfigData('general.pricing.settings.enabled');

        if ($configured === null || $configured === '') {
            return true;
        }

        return (bool) $configured;
    }

    /**
     * Run the browserless Node pipeline (`node catalog-volledig/run.js`) which
     * rebuilds the competitor SQLite database. The catalog it reads is exported
     * from the product database at runtime into a temporary CSV, so no manual
     * export is required. Returns false when it cannot / did not complete.
     */
    private function runScraper(): bool
    {
        $dir = (string) config('competitor_pricing.scraper_dir');

        if (! is_dir($dir)) {
            $this->error("Scraper directory not found: {$dir}");

            return false;
        }

        $csv = $this->exportCatalogCsv();

        if ($csv === null) {
            return false;
        }

        try {
            $this->installDependencies($dir);

            $this->info('Running competitor scraper (this can take several minutes)…');

            $success = $this->process(
                [$this->nodeBin().'/node', ...$this->scraperArguments()],
                $dir,
                (int) config('competitor_pricing.scraper_timeout'),
                [
                    'CATALOG_CSV'              => $csv,
                    'CATALOG_DB'               => (string) config('competitor_pricing.db_path'),
                    'CONCURRENCY'              => (string) config('competitor_pricing.concurrency'),
                    'REFRESH_DAYS'             => (string) config('competitor_pricing.refresh_days'),
                    'PLAYWRIGHT_BROWSERS_PATH' => $this->browsersPath(),
                ],
            );

            if (! $success) {
                throw new \Exception('Scraper failed');
            }

            return $success;
        } finally {
            @unlink($csv);
        }
    }

    /**
     * Install the scraper's Node dependencies and its headless Chromium.
     *
     * The Shopify shops are fetched through Playwright, so a release whose
     * node_modules predates that (installed without Playwright) is installed
     * again. --omit=dev still skips the @playwright/test runner of the
     * hordeuren suite; `playwright` itself is a regular dependency.
     *
     * The Chromium install always runs: it is a no-op when the matching
     * revision is present and picks up a newer one after a Playwright upgrade.
     */
    private function installDependencies(string $dir): void
    {
        if (! is_dir($dir.'/node_modules/playwright')) {
            $this->info('Installing scraper dependencies…');

            if (! $this->process([$this->nodeBin().'/npm', 'install', '--omit=dev'], $dir, 600)) {
                throw new \Exception('Scraper dependencies failed to install');
            }
        }

        $browserInstall = [$this->nodeBin().'/npx', 'playwright', 'install', 'chromium-headless-shell'];

        if (! $this->process($browserInstall, $dir, 1800, ['PLAYWRIGHT_BROWSERS_PATH' => $this->browsersPath()])) {
            throw new \Exception('Headless Chromium for the scraper failed to install');
        }
    }

    private function browsersPath(): string
    {
        return (string) config('competitor_pricing.browsers_path');
    }

    /**
     * Export the PIM catalog (SKU,Merk,Model,Maat,Prijs) from the database to a
     * temporary CSV the Node scraper reads. Returns the temp file path, or null
     * when the export failed (reported to Sentry so it is never silent).
     */
    private function exportCatalogCsv(): ?string
    {
        $path = tempnam(sys_get_temp_dir(), 'catalog_');

        try {
            $rows = app(CompetitorCatalogExporter::class)->export($path);
        } catch (\Throwable $e) {
            $this->error('Failed to export the catalog from the database: '.$e->getMessage());
            report($e);
            @unlink($path);

            return null;
        }

        $this->info("Exported {$rows} catalog rows to a temporary CSV.");

        return $path;
    }

    /**
     * Directory holding the node/npm toolchain this pipeline must run on.
     *
     * The scraper depends on better-sqlite3, a native addon compiled against a
     * single Node major, and the schedule invokes this command from cron —
     * where PATH is whatever crond hands us and may lead with an ancient Node
     * whose bundled npm cannot even parse modern npm's source. Resolving `node`
     * and `npm` against that PATH is what silently broke the nightly run, so
     * the toolchain is pinned here exactly as the hordeuren jobs pin it.
     *
     * @see HordeurenScraperEnvironment
     */
    private function nodeBin(): string
    {
        return rtrim((string) config('competitor_pricing.node_bin'), '/');
    }

    /**
     * @param  array<int, string>  $command
     * @param  array<string, string>  $env
     */
    private function process(array $command, string $cwd, int $timeout, array $env = []): bool
    {
        $path = $this->nodeBin().':'.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');

        $process = new Process($command, $cwd, $env + ['PATH' => $path], null, $timeout);

        try {
            $process->mustRun(function (string $type, string $buffer): void {
                $this->output->write($buffer);
            });
        } catch (ProcessFailedException $e) {
            $this->error('Command failed: '.implode(' ', $command));
            report($e);

            return false;
        }

        return true;
    }
}
