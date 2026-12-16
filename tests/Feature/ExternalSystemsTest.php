<?php

use App\Models\ExternalRequestStat;
use App\Models\IntegrationRun;
use App\Services\AdminMenu;
use App\Services\ExternalSystems\ExternalRequestRecorder;
use App\Services\ExternalSystems\ExternalSystemsOverview;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Webkul\User\Models\Admin;

/**
 * @return array<string, mixed>
 */
function externalSystem(string $key): array
{
    return collect(app(ExternalSystemsOverview::class)->systems())->firstWhere('key', $key);
}

beforeEach(function () {
    $this->withoutVite();
});

it('maps a url to its external system', function (string $url, string $system) {
    expect(app(ExternalRequestRecorder::class)->systemFor($url))->toBe($system);
})->with([
    'bol api'          => ['https://api.bol.com/retailer/offers', 'bol'],
    'bol login'        => ['https://login.bol.com/token', 'bol'],
    'brinker'          => ['https://www.brinker.nl/api/v2/brinker/1.0/products?page=1', 'brinker'],
    'woocommerce'      => ['https://www.huis-en-wonen.nl/wp-json/wc/v3/products/batch', 'woocommerce'],
    'dropbox content'  => ['https://content.dropboxapi.com/2/files/download', 'dropbox'],
    'openai'           => ['https://api.openai.com/v1/chat/completions', 'openai'],
    'gemini'           => ['https://generativelanguage.googleapis.com/v1beta/models/x:generateContent', 'gemini'],
    'photoroom'        => ['https://image-api.photoroom.com/v2/edit', 'photoroom'],
    'lookalike domain' => ['https://notbol.com/x', 'overig'],
    'unknown'          => ['https://example.org/', 'overig'],
]);

it('counts every HTTP call per system per hour, with its failures', function () {
    $this->travelTo(now()->setTime(10, 15));

    Http::fake([
        'www.brinker.nl/*' => Http::sequence()->push(['products' => []])->push(['products' => []])->push('Too many requests', 429)->push(['products' => []]),
        'api.bol.com/*'    => Http::response('', 204),
    ]);

    Http::get('https://www.brinker.nl/api/v2/brinker/1.0/products');
    Http::get('https://www.brinker.nl/api/v2/brinker/1.0/products');
    Http::get('https://www.brinker.nl/api/v2/brinker/1.0/products');
    Http::get('https://api.bol.com/retailer/offers');

    $brinker = ExternalRequestStat::query()->where('system', 'brinker')->sole();

    expect($brinker->requests)->toBe(3)
        ->and($brinker->failures)->toBe(1)
        ->and($brinker->last_status)->toBe(429)
        ->and($brinker->last_error)->toBe('HTTP 429: Too many requests')
        ->and($brinker->hour->format('Y-m-d H:i'))->toBe(now()->format('Y-m-d').' 10:00')
        ->and(ExternalRequestStat::query()->where('system', 'bol')->value('requests'))->toBe(1);

    $this->travelTo(now()->setTime(11, 5));
    Http::get('https://www.brinker.nl/api/v2/brinker/1.0/products');

    expect(ExternalRequestStat::query()->where('system', 'brinker')->count())->toBe(2);
});

it('counts a connection that never got a response as a failure', function () {
    Http::fake(['*' => Http::failedConnection('cURL error 28: Operation timed out')]);

    expect(fn () => Http::get('https://www.brinker.nl/api'))->toThrow(ConnectionException::class);

    $stat = ExternalRequestStat::query()->where('system', 'brinker')->sole();

    expect($stat->failures)->toBe(1)
        ->and($stat->last_error)->toContain('Operation timed out');
});

it('measures a non-HTTP call and rethrows its failure', function () {
    $recorder = app(ExternalRequestRecorder::class);

    expect($recorder->measure('eurogros', fn (): string => 'csv'))->toBe('csv')
        ->and(fn () => $recorder->measure('eurogros', fn () => throw new RuntimeException('SFTP login failed')))
        ->toThrow(RuntimeException::class, 'SFTP login failed');

    $stat = ExternalRequestStat::query()->where('system', 'eurogros')->sole();

    expect($stat->requests)->toBe(2)
        ->and($stat->failures)->toBe(1)
        ->and($stat->last_error)->toBe('SFTP login failed')
        ->and($stat->last_success_at)->not->toBeNull();
});

it('records a run with its summary, or its failure', function () {
    expect(IntegrationRun::track('brinker', fn (): array => ['updated' => 4]))->toBe(['updated' => 4]);

    expect(fn () => IntegrationRun::track('brinker', fn () => throw new RuntimeException('Brinker API down')))
        ->toThrow(RuntimeException::class);

    $runs = IntegrationRun::query()->orderBy('id')->get();

    expect($runs)->toHaveCount(2)
        ->and($runs[0]->status)->toBe(IntegrationRun::SUCCESS)
        ->and($runs[0]->summary)->toBe(['updated' => 4])
        ->and($runs[0]->finished_at)->not->toBeNull()
        ->and($runs[1]->status)->toBe(IntegrationRun::FAILED)
        ->and($runs[1]->error)->toBe('Brinker API down');
});

it('flags a system whose last run failed', function () {
    IntegrationRun::track('brinker', fn (): array => []);

    expect(externalSystem('brinker')['status'])->toBe(ExternalSystemsOverview::OK);

    $this->travel(1)->minutes();

    try {
        IntegrationRun::track('brinker', fn () => throw new RuntimeException('Brinker API down'));
    } catch (RuntimeException) {
    }

    expect(externalSystem('brinker'))
        ->status->toBe(ExternalSystemsOverview::ERROR)
        ->status_reason->toContain('Brinker API down');
});

it('warns about a nightly system that has been silent too long', function () {
    IntegrationRun::track('brinker', fn (): array => []);

    $this->travel(27)->hours();

    expect(externalSystem('brinker')['status'])->toBe(ExternalSystemsOverview::WARN);
});

it('flags a system whose latest calls fail', function () {
    $recorder = app(ExternalRequestRecorder::class);

    foreach (range(1, 4) as $call) {
        $recorder->record('bol', true, 120, 200);
    }

    $this->travel(1)->minutes();
    $recorder->record('bol', false, 80, 503, 'HTTP 503: Service Unavailable');

    expect(externalSystem('bol'))
        ->status->toBe(ExternalSystemsOverview::ERROR)
        ->and(externalSystem('bol')['day'])->toMatchArray(['requests' => 5, 'failures' => 1, 'avg_ms' => 112]);
});

it('shows no data for a system nobody contacted yet, and hides an empty "overig"', function () {
    $keys = collect(app(ExternalSystemsOverview::class)->systems())->pluck('key');

    expect($keys)->toContain('woocommerce', 'bol', 'brinker', 'eurogros', 'competitors', 'dropbox')
        ->not->toContain('overig')
        ->and(externalSystem('photoroom')['status'])->toBe(ExternalSystemsOverview::IDLE);
});

it('renders the page with every system', function () {
    $this->actingAs(Admin::factory()->create(), 'admin');

    IntegrationRun::track('brinker', fn (): array => ['supplier_products' => 360, 'not_in_feed' => 2]);
    app(ExternalRequestRecorder::class)->record('woocommerce', false, 900, 500, 'HTTP 500: Internal error');

    $this->get(route('admin.tools.external-systems.index'))
        ->assertOk()
        ->assertSee('Externe koppelingen')
        ->assertSee('Brinker')
        ->assertSee('Producten bij leverancier')
        ->assertSee('360')
        ->assertSee('HTTP 500: Internal error')
        ->assertSee('Eurogros (SFTP)');
});

it('is only in the full menu', function () {
    $this->actingAs(Admin::factory()->create(), 'admin');

    $names = function (string $mode): array {
        request()->cookies->set(AdminMenu::cookieName(), $mode);

        return collect(app(AdminMenu::class)->tree()->items)
            ->flatMap(fn (array $item): array => [$item['name'], ...collect($item['children'] ?? [])->pluck('name')->all()])
            ->all();
    };

    expect($names(AdminMenu::FULL))->toContain('Externe koppelingen')
        ->and($names(AdminMenu::SIMPLE))->not->toContain('Externe koppelingen');
});

it('labels the stock totals in a run summary', function () {
    expect(app(ExternalSystemsOverview::class)->summaryLines(['total_stock' => 1234, 'in_stock_products' => 80]))->toBe([
        ['label' => 'Totale voorraad (stuks)', 'value' => '1.234'],
        ['label' => 'Daarvan op voorraad', 'value' => '80'],
    ]);
});
