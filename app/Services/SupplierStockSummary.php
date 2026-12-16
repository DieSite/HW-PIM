<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The run summary of a supplier stock sync, in one shape for every supplier
 * so Tools → Externe koppelingen shows Brinker and Eurogros side by side:
 * what the supplier's feed holds, how much of it matches our products and
 * what the run changed.
 *
 * @phpstan-type Summary array{supplier_products: int, in_stock_products: int, total_stock: int, matched_eans: int, unmatched_eans: int, updated: int, not_in_feed: int}
 */
class SupplierStockSummary
{
    /**
     * The summary of a Brinker run, from BrinkerVoorraadSync::sync()'s result.
     * Brinker sets a product it no longer lists to 0, so `zeroed` is the
     * number of our products with stock that dropped out of the feed.
     *
     * @param  array<string, int>  $sync
     * @return Summary
     */
    public static function fromBrinker(array $sync): array
    {
        return [
            'supplier_products' => $sync['brinker_products'],
            'in_stock_products' => $sync['in_stock_products'],
            'total_stock'       => $sync['total_stock'],
            'matched_eans'      => $sync['matched_eans'],
            'unmatched_eans'    => $sync['unmatched_eans'],
            'updated'           => $sync['updated'],
            'not_in_feed'       => $sync['zeroed'],
        ];
    }

    /**
     * The summary of a Eurogros run, worked out from the stock list before
     * the queued import applies it: `updated` counts our products whose
     * voorraad_eurogros the list changes. The import leaves a product the
     * list no longer holds alone, so `not_in_feed` counts the products that
     * keep a Eurogros stock Eurogros no longer reports.
     *
     * @return Summary
     */
    public function forEurogros(string $csv): array
    {
        $rows = self::eurogrosRows($csv);
        $stockByEan = [];

        foreach ($rows as [$ean, $stock]) {
            $stockByEan[$ean] = max($stockByEan[$ean] ?? 0, $stock);
        }

        $matched = $this->productsWithEan(array_map('strval', array_keys($stockByEan)));
        $matchedEans = $matched->map(fn (Product $product): string => self::ean($product))->unique();

        $updated = $matched->filter(function (Product $product) use ($stockByEan): bool {
            $current = $product->values['common']['voorraad_eurogros'] ?? null;

            return $current === null || (int) $current !== $stockByEan[self::ean($product)];
        })->count();

        $notInFeed = Product::query()
            ->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(`values`, '$.common.voorraad_eurogros')) AS SIGNED) > 0")
            ->whereNotIn('id', $matched->pluck('id')->all())
            ->count();

        return [
            'supplier_products' => count($rows),
            'in_stock_products' => count(array_filter($rows, fn (array $row): bool => $row[1] > 0)),
            'total_stock'       => array_sum(array_column($rows, 1)),
            'matched_eans'      => $matchedEans->count(),
            'unmatched_eans'    => count($stockByEan) - $matchedEans->count(),
            'updated'           => $updated,
            'not_in_feed'       => $notInFeed,
        ];
    }

    /**
     * The rows of the Eurogros stock list (`OMSCHR;EAN;VRD;`) that have an
     * EAN, as [ean, stock in whole pieces].
     *
     * @return list<array{0: string, 1: int}>
     */
    public static function eurogrosRows(string $csv): array
    {
        $lines = preg_split('/\R/', trim($csv)) ?: [];
        $delimiter = str_contains((string) ($lines[0] ?? ''), ';') ? ';' : ',';
        $header = array_map(fn (?string $column): string => strtolower(trim((string) $column)), str_getcsv((string) array_shift($lines), $delimiter));
        $eanColumn = array_search('ean', $header, true);
        $stockColumn = array_search('vrd', $header, true);

        if ($eanColumn === false || $stockColumn === false) {
            return [];
        }

        $rows = [];

        foreach ($lines as $line) {
            $row = str_getcsv($line, $delimiter);
            $ean = trim((string) ($row[$eanColumn] ?? ''));

            if ($ean === '') {
                continue;
            }

            $rows[] = [$ean, max(0, (int) floor((float) str_replace(',', '.', (string) ($row[$stockColumn] ?? 0))))];
        }

        return $rows;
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

    private static function ean(Product $product): string
    {
        return (string) ($product->values['common']['ean'] ?? '');
    }
}
