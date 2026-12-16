<?php

use App\Clients\BrinkerApiClient;
use App\Jobs\ImportVoorraadBrinkerJob;
use App\Jobs\SyncWooCommerceStockJob;
use App\Models\DeliveryTimeRule;
use App\Models\Product;
use App\Models\WooCommerceSyncQueueEntry;
use App\Services\BrinkerVoorraadSync;
use App\Services\DeliveryTimeService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * @param  array<string, mixed>  $common
 */
function makeBrinkerProduct(array $common, ?int $parentId = null): Product
{
    $product = new Product();
    $product->attribute_family_id = DB::table('attribute_families')->value('id');
    $product->sku = 'BRK-TEST-'.uniqid();
    $product->type = $parentId ? 'simple' : 'configurable';
    $product->parent_id = $parentId;
    $product->status = 1;
    $product->values = ['common' => $common];
    $product->save();

    return $product;
}

/**
 * @return array<string, mixed>
 */
function brinkerApiProduct(string $barcode, int|float $freeQty): array
{
    return ['barcode' => $barcode, 'default_code' => 'C'.$barcode, 'name' => 'Test', 'free_qty' => $freeQty];
}

beforeEach(function () {
    config(['brinker.api_key' => 'test-key', 'brinker.base_url' => 'https://brinker.test', 'brinker.page_size' => 2]);
    Queue::fake();
});

it('fetches every page with the api key', function () {
    Http::fake([
        'brinker.test/api/v2/brinker/1.0/products?page=1*' => Http::response(['products' => [brinkerApiProduct('1', 1), brinkerApiProduct('2', 2)], 'page' => 1, 'page_size' => 2, 'total' => 3, 'total_pages' => 2]),
        'brinker.test/api/v2/brinker/1.0/products?page=2*' => Http::response(['products' => [brinkerApiProduct('3', 3)], 'page' => 2, 'page_size' => 2, 'total' => 3, 'total_pages' => 2]),
    ]);

    expect(array_column(app(BrinkerApiClient::class)->products(), 'barcode'))->toBe(['1', '2', '3']);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-API-Key', 'test-key'));
    Http::assertSentCount(2);
});

it('refuses an incomplete product list', function () {
    Http::fake(['brinker.test/*' => Http::response(['products' => [brinkerApiProduct('1', 1)], 'total' => 5, 'total_pages' => 1])]);

    app(BrinkerApiClient::class)->products();
})->throws(RuntimeException::class, 'expected 5');

it('refuses to run without an api key', function () {
    config(['brinker.api_key' => null]);

    app(BrinkerApiClient::class)->products();
})->throws(RuntimeException::class, 'BRINKER_API_KEY');

it('keys free stock by barcode, skipping blank barcodes and flooring fractions', function () {
    expect(BrinkerVoorraadSync::stockByEan([
        brinkerApiProduct('8719612204554', 5.0),
        brinkerApiProduct('', 9),
        brinkerApiProduct('8719612024497', 2.7),
        brinkerApiProduct('8719612024497', 1),
        brinkerApiProduct('00008522', -1),
    ]))->toBe(['8719612204554' => 5, '8719612024497' => 2, '00008522' => 0]);
});

it('writes brinker stock to every product with the ean and pushes it to woocommerce', function () {
    $rug = makeBrinkerProduct(['ean' => '8719612204554']);
    $twin = makeBrinkerProduct(['ean' => '8719612204554', 'onderkleed' => 'Met onderkleed']);
    $other = makeBrinkerProduct(['ean' => '8710000000000', 'voorraad_eurogros' => 3]);

    $summary = app(BrinkerVoorraadSync::class)->sync([brinkerApiProduct('8719612204554', 7), brinkerApiProduct('00008522', 1)]);

    expect($rug->fresh()->values['common']['voorraad_brinker'])->toBe(7)
        ->and($twin->fresh()->values['common']['voorraad_brinker'])->toBe(7)
        ->and($other->fresh()->values['common'])->not->toHaveKey('voorraad_brinker')
        ->and($summary)->toBe(['brinker_products' => 2, 'in_stock_products' => 2, 'total_stock' => 8, 'matched_eans' => 1, 'unmatched_eans' => 1, 'updated' => 2, 'zeroed' => 0, 'wc_synced_parents' => 0]);

    Queue::assertPushed(SyncWooCommerceStockJob::class, function (SyncWooCommerceStockJob $job) use ($rug): bool {
        $update = collect($job->updates)->firstWhere('sku', $rug->sku);

        return count($job->updates) === 2 && $update['stock_quantity'] === 7 && $update['stock_status'] === 'instock';
    });
});

it('matches an ean stored as a number', function () {
    $product = makeBrinkerProduct(['ean' => 8719612204554]);

    app(BrinkerVoorraadSync::class)->sync([brinkerApiProduct('8719612204554', 4)]);

    expect($product->fresh()->values['common']['voorraad_brinker'])->toBe(4);
});

it('zeroes the stock of products brinker no longer lists', function () {
    $gone = makeBrinkerProduct(['ean' => '8719612000001', 'voorraad_brinker' => 6]);
    $listed = makeBrinkerProduct(['ean' => '8719612000002', 'voorraad_brinker' => 2]);

    $summary = app(BrinkerVoorraadSync::class)->sync([brinkerApiProduct('8719612000002', 2)]);

    expect($gone->fresh()->values['common']['voorraad_brinker'])->toBe(0)
        ->and($summary['zeroed'])->toBe(1)
        ->and($summary['updated'])->toBe(0)
        ->and($listed->fresh()->values['common']['voorraad_brinker'])->toBe(2);
});

it('leaves products whose stock did not change alone', function () {
    $unchanged = makeBrinkerProduct(['ean' => '8719612000003', 'voorraad_brinker' => 3]);
    $sold = makeBrinkerProduct(['ean' => '8719612000004']);
    $updatedAt = $unchanged->fresh()->updated_at;

    $summary = app(BrinkerVoorraadSync::class)->sync([brinkerApiProduct('8719612000003', 3), brinkerApiProduct('8719612000004', 0)]);

    expect($summary['updated'])->toBe(0)
        ->and($unchanged->fresh()->updated_at->equalTo($updatedAt))->toBeTrue()
        ->and($sold->fresh()->values['common'])->not->toHaveKey('voorraad_brinker');

    Queue::assertNotPushed(SyncWooCommerceStockJob::class);
});

it('refuses an empty product list instead of zeroing all brinker stock', function () {
    $product = makeBrinkerProduct(['ean' => '8719612000005', 'voorraad_brinker' => 4]);

    expect(fn () => app(BrinkerVoorraadSync::class)->sync([]))->toThrow(RuntimeException::class);
    expect($product->fresh()->values['common']['voorraad_brinker'])->toBe(4);
});

it('gives a variant its in-stock delivery time while brinker has it', function () {
    DeliveryTimeRule::query()->updateOrCreate(['brand' => 'Brinker'], ['in_stock' => '1 tot 2 weken', 'out_of_stock' => '4 tot 6 weken']);
    app(DeliveryTimeService::class)->forgetRules();

    $parent = makeBrinkerProduct(['merk' => 'Brinker']);
    $variant = makeBrinkerProduct(['ean' => '8719612000006'], $parent->id);

    expect($variant->fresh()->values['common']['levertijd'])->toBe('4 tot 6 weken');

    app(BrinkerVoorraadSync::class)->sync([brinkerApiProduct('8719612000006', 2)]);

    expect($variant->fresh()->values['common']['levertijd'])->toBe('1 tot 2 weken');
});

it('runs the whole sync from the command', function () {
    Queue::fake([SyncWooCommerceStockJob::class]);
    Http::fake(['brinker.test/*' => Http::response(['products' => [brinkerApiProduct('8719612000007', 9)], 'total' => 1, 'total_pages' => 1])]);
    $product = makeBrinkerProduct(['ean' => '8719612000007']);

    $this->artisan('import:brinker-voorraad', ['--now' => true])->assertSuccessful();

    expect($product->fresh()->values['common']['voorraad_brinker'])->toBe(9);
});

it('queues the sync from the command by default', function () {
    $this->artisan('import:brinker-voorraad')->assertSuccessful();

    Queue::assertPushed(ImportVoorraadBrinkerJob::class);
});

it('queues the full woocommerce sync of every brinker parent when forced, changed or not', function () {
    $parent = makeBrinkerProduct(['merk' => 'Brinker']);
    makeBrinkerProduct(['ean' => '8719612000008', 'voorraad_brinker' => 3], $parent->id);
    makeBrinkerProduct(['ean' => '8719612000008', 'voorraad_brinker' => 3, 'onderkleed' => 'Met onderkleed'], $parent->id);
    $goneParent = makeBrinkerProduct(['merk' => 'Brinker']);
    makeBrinkerProduct(['ean' => '8719612000009', 'voorraad_brinker' => 1], $goneParent->id);

    $summary = app(BrinkerVoorraadSync::class)->sync([brinkerApiProduct('8719612000008', 3)], forceWooCommerceSync: true);

    expect($summary['updated'])->toBe(0)
        ->and($summary['zeroed'])->toBe(1)
        ->and($summary['wc_synced_parents'])->toBe(2)
        ->and(WooCommerceSyncQueueEntry::query()->pluck('product_id')->sort()->values()->all())->toBe([$parent->id, $goneParent->id]);
});

it('does not queue the full woocommerce sync unless forced', function () {
    $parent = makeBrinkerProduct(['merk' => 'Brinker']);
    makeBrinkerProduct(['ean' => '8719612000010'], $parent->id);

    $summary = app(BrinkerVoorraadSync::class)->sync([brinkerApiProduct('8719612000010', 5)]);

    expect($summary['wc_synced_parents'])->toBe(0)
        ->and(WooCommerceSyncQueueEntry::query()->count())->toBe(0);
});

it('passes the force option from the command to the job', function () {
    $this->artisan('import:brinker-voorraad', ['--force-wc-sync' => true])->assertSuccessful();

    Queue::assertPushed(ImportVoorraadBrinkerJob::class, fn (ImportVoorraadBrinkerJob $job): bool => $job->forceWooCommerceSync);
});

it('sums the free stock of every brinker product in its summary', function () {
    $summary = app(BrinkerVoorraadSync::class)->sync([
        brinkerApiProduct('8719612204554', 7),
        brinkerApiProduct('8719612204554', 3),
        brinkerApiProduct('8719612024497', 2.9),
        brinkerApiProduct('00008522', 0),
        brinkerApiProduct('00008523', -4),
    ]);

    expect($summary)->toMatchArray(['brinker_products' => 5, 'in_stock_products' => 3, 'total_stock' => 12]);
});
