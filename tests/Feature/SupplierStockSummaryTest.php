<?php

use App\Models\Product;
use App\Services\SupplierStockSummary;
use Illuminate\Support\Facades\DB;

/**
 * @param  array<string, mixed>  $common
 */
function makeSummaryProduct(array $common): Product
{
    $product = new Product();
    $product->attribute_family_id = DB::table('attribute_families')->value('id');
    $product->sku = 'SUMMARY-'.uniqid();
    $product->type = 'simple';
    $product->status = 1;
    $product->values = ['common' => $common];
    $product->save();

    return $product;
}

it('gives brinker and eurogros runs the same statistics', function () {
    $brinker = SupplierStockSummary::fromBrinker([
        'brinker_products' => 360, 'in_stock_products' => 200, 'total_stock' => 1400,
        'matched_eans'     => 290, 'unmatched_eans' => 70, 'updated' => 12, 'zeroed' => 3, 'wc_synced_parents' => 0,
    ]);

    expect($brinker)->toBe([
        'supplier_products' => 360, 'in_stock_products' => 200, 'total_stock' => 1400,
        'matched_eans'      => 290, 'unmatched_eans' => 70, 'updated' => 12, 'not_in_feed' => 3,
    ])->and(array_keys(app(SupplierStockSummary::class)->forEurogros('')))->toBe(array_keys($brinker));
});

it('compares the eurogros stock list with our products', function () {
    makeSummaryProduct(['ean' => '5414452854381', 'voorraad_eurogros' => '2']);
    makeSummaryProduct(['ean' => '5414452854381', 'onderkleed' => 'Met onderkleed', 'voorraad_eurogros' => '1']);
    makeSummaryProduct(['ean' => 5414452800001]);
    makeSummaryProduct(['ean' => '5414452899999', 'voorraad_eurogros' => '4']);
    makeSummaryProduct(['ean' => '5414452888888', 'voorraad_eurogros' => '0']);

    $csv = "OMSCHR;EAN;VRD;\r\n"
        ."Anaheim 7626 120x170;5414452854381;2;\r\n"
        ."Anaheim 7626 160x230;5414452845099;0;\r\n"
        ."Zonder EAN;;9;\r\n"
        ."Ace 6979 200x290;5414452800001;12;\r\n";

    expect(app(SupplierStockSummary::class)->forEurogros($csv))->toBe([
        'supplier_products' => 3,
        'in_stock_products' => 2,
        'total_stock'       => 14,
        'matched_eans'      => 2,
        'unmatched_eans'    => 1,
        'updated'           => 2,
        'not_in_feed'       => 1,
    ]);
});

it('reads nothing from a list without EAN and VRD columns', function () {
    expect(SupplierStockSummary::eurogrosRows("iets anders\n1;2"))->toBe([]);
});
