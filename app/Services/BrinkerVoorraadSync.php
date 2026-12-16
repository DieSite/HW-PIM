<?php

namespace App\Services;

use App\Jobs\SyncWooCommerceStockJob;
use App\Models\BolComCredential;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Writes Brinker's free stock into values.common.voorraad_brinker.
 *
 * A Brinker product is matched on its `barcode` against our EAN, like the
 * Eurogros import; an EAN usually matches a rug and its "met onderkleed" twin.
 * A product whose EAN Brinker no longer lists drops to 0, so stock never
 * outlives the feed. Only products whose stock changed are saved, which
 * recomputes their delivery time (see DeliveryTimeService), and are pushed to
 * WooCommerce and Bol.com.
 *
 * With $forceWooCommerceSync the parent of every matched or zeroed product is
 * also queued for the full WooCommerce product sync, changed or not.
 */
class BrinkerVoorraadSync
{
    public const ATTRIBUTE = 'voorraad_brinker';

    public function __construct(private ProductService $productService) {}

    /**
     * @param  list<array<string, mixed>>  $brinkerProducts  As returned by BrinkerApiClient::products()
     * @return array{brinker_products: int, in_stock_products: int, total_stock: int, matched_eans: int, unmatched_eans: int, updated: int, zeroed: int, wc_synced_parents: int}
     */
    public function sync(array $brinkerProducts, bool $forceWooCommerceSync = false): array
    {
        if ($brinkerProducts === []) {
            throw new RuntimeException('Brinker returned no products; refusing to zero all Brinker stock.');
        }

        $stockByEan = self::stockByEan($brinkerProducts);

        $matched = $this->productsWithEan(array_keys($stockByEan));
        $matchedIds = $matched->pluck('id')->all();

        $stale = Product::query()
            ->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(`values`, '$.common.".self::ATTRIBUTE."')) AS SIGNED) > 0")
            ->whereNotIn('id', $matchedIds)
            ->get();

        $bolCredentials = BolComCredential::all()->all();
        $stockUpdates = [];
        $updated = 0;
        $zeroed = 0;

        foreach ($matched as $product) {
            if ($this->apply($product, $stockByEan[self::ean($product)] ?? 0, $bolCredentials, $stockUpdates)) {
                $updated++;
            }
        }

        foreach ($stale as $product) {
            if ($this->apply($product, 0, $bolCredentials, $stockUpdates)) {
                $zeroed++;
            }
        }

        foreach (array_chunk($stockUpdates, WooCommerceStockSyncService::BATCH_SIZE) as $batch) {
            SyncWooCommerceStockJob::dispatch($batch);
        }

        $syncedParents = $forceWooCommerceSync ? $this->queueWooCommerceSync($matched->concat($stale)) : 0;

        $matchedEans = $matched->map(fn (Product $product): string => self::ean($product))->unique()->count();

        $quantities = array_map(self::freeQuantity(...), $brinkerProducts);

        return [
            'brinker_products'  => count($brinkerProducts),
            'in_stock_products' => count(array_filter($quantities)),
            'total_stock'       => array_sum($quantities),
            'matched_eans'      => $matchedEans,
            'unmatched_eans'    => count($stockByEan) - $matchedEans,
            'updated'           => $updated,
            'zeroed'            => $zeroed,
            'wc_synced_parents' => $syncedParents,
        ];
    }

    /**
     * Free stock per barcode. Products without a barcode cannot be matched;
     * a barcode listed twice keeps its highest stock.
     *
     * @param  list<array<string, mixed>>  $brinkerProducts
     * @return array<string, int>
     */
    public static function stockByEan(array $brinkerProducts): array
    {
        $stock = [];

        foreach ($brinkerProducts as $brinkerProduct) {
            $barcode = trim((string) ($brinkerProduct['barcode'] ?? ''));

            if ($barcode === '') {
                continue;
            }

            $stock[$barcode] = max($stock[$barcode] ?? 0, self::freeQuantity($brinkerProduct));
        }

        return $stock;
    }

    /**
     * A product's free stock in whole pieces, never negative.
     *
     * @param  array<string, mixed>  $brinkerProduct
     */
    private static function freeQuantity(array $brinkerProduct): int
    {
        return max(0, (int) floor((float) ($brinkerProduct['free_qty'] ?? 0)));
    }

    /**
     * Queue the full WooCommerce sync of each product's parent, once per
     * parent. A product without a parent has nothing to sync on its own.
     *
     * @param  Collection<int, Product>  $products
     */
    private function queueWooCommerceSync(Collection $products): int
    {
        $parentIds = $products->pluck('parent_id')->filter()->unique()->values()->all();

        $parents = Product::query()->with('variants')->whereIn('id', $parentIds)->get();

        foreach ($parents as $parent) {
            $this->productService->triggerWCSyncForParent($parent);
        }

        return $parents->count();
    }

    /**
     * @param  list<string>  $eans
     * @return Collection<int, Product>
     */
    private function productsWithEan(array $eans): Collection
    {
        return collect($eans)
            ->chunk(500)
            ->flatMap(fn (Collection $chunk): Collection => Product::query()
                ->whereIn(DB::raw("JSON_UNQUOTE(JSON_EXTRACT(`values`, '$.common.ean'))"), $chunk->values()->all())
                ->get())
            ->values();
    }

    /**
     * @param  array<int, BolComCredential>  $bolCredentials
     * @param  array<int, array{sku: ?string, stock_quantity: int, stock_status: string, levertijd: string}>  $stockUpdates
     */
    private function apply(Product $product, int $quantity, array $bolCredentials, array &$stockUpdates): bool
    {
        $values = $product->values;

        if (! is_array($values) || ! isset($values['common'])) {
            return false;
        }

        $current = $values['common'][self::ATTRIBUTE] ?? null;

        if ((int) $current === $quantity && ($current !== null || $quantity === 0)) {
            return false;
        }

        $values['common'][self::ATTRIBUTE] = $quantity;
        $product->values = $values;
        $product->save();

        $stockUpdates[] = WooCommerceStockSyncService::buildStockUpdate($product);
        $this->productService->triggerBolSync($product, $bolCredentials, [], true);

        return true;
    }

    private static function ean(Product $product): string
    {
        return (string) ($product->values['common']['ean'] ?? '');
    }
}
