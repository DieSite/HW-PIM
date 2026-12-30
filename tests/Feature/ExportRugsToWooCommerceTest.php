<?php

use App\Models\Product;
use App\Models\WooCommerceSyncQueueEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Persist a parent with one variant, using a recognisable SKU prefix so
 * cleanup never touches real data.
 */
function makeExportRug(string $familyCode = 'rugtest', int $status = 1): Product
{
    $familyId = DB::table('attribute_families')->where('code', $familyCode)->value('id')
        ?? DB::table('attribute_families')->insertGetId(['code' => $familyCode, 'status' => 1]);

    $make = function (array $attributes) use ($familyId, $status): Product {
        $product = new Product();
        $product->attribute_family_id = $familyId;
        $product->sku = 'RUGTEST-'.uniqid();
        $product->status = $status;
        $product->values = ['common' => []];

        foreach ($attributes as $key => $value) {
            $product->{$key} = $value;
        }

        $product->save();

        return $product;
    };

    $parent = $make(['type' => 'configurable']);
    $make(['type' => 'simple', 'parent_id' => $parent->id]);

    return $parent;
}

function isQueuedForShop(Product $product): bool
{
    return WooCommerceSyncQueueEntry::where('product_id', $product->id)->exists();
}

afterEach(function () {
    $ids = Product::where('sku', 'like', 'RUGTEST-%')->pluck('id');
    WooCommerceSyncQueueEntry::whereIn('product_id', $ids)->delete();
    Product::whereIn('id', $ids)->whereNotNull('parent_id')->delete();
    Product::whereIn('id', $ids)->delete();
});

it('queues active rugs, but no cushions or inactive rugs', function () {
    Queue::fake();

    $rug = makeExportRug();
    $inactive = makeExportRug(status: 0);
    $cushion = makeExportRug((string) config('cushions.family_code'));

    $this->artisan('wc:export-rugs')->assertSuccessful();

    expect(isQueuedForShop($rug))->toBeTrue()
        ->and(isQueuedForShop($inactive))->toBeFalse()
        ->and(isQueuedForShop($cushion))->toBeFalse();
});

it('queues nothing on a dry run', function () {
    Queue::fake();

    $rug = makeExportRug();

    $this->artisan('wc:export-rugs --dry-run')
        ->expectsOutputToContain('would be synced to WooCommerce')
        ->assertSuccessful();

    expect(isQueuedForShop($rug))->toBeFalse();
});
