<?php

namespace App\Clients;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Client for the Brinker partner API (an Odoo REST module, documented at
 * https://www.brinker.nl/brinker/docs, spec at /brinker/docs/api.json).
 * Authenticates with the X-API-Key header.
 */
class BrinkerApiClient
{
    public const PRODUCTS_PATH = '/api/v2/brinker/1.0/products';

    /**
     * Every product variant accessible to our partner account, across all
     * pages. Throws rather than return a partial list, because the stock sync
     * zeroes the stock of products missing from it.
     *
     * @return list<array{barcode: string, default_code: string, free_qty: int|float, ...}>
     */
    public function products(): array
    {
        $apiKey = config('brinker.api_key');

        if (blank($apiKey)) {
            throw new RuntimeException('Brinker API key is not configured (BRINKER_API_KEY).');
        }

        $products = [];
        $page = 1;

        do {
            $response = Http::baseUrl(config('brinker.base_url'))
                ->withHeaders(['X-API-Key' => $apiKey])
                ->acceptJson()
                ->timeout(120)
                ->retry(3, 2000, throw: true)
                ->get(self::PRODUCTS_PATH, ['page' => $page, 'page_size' => config('brinker.page_size')])
                ->throw()
                ->json();

            if (! is_array($response['products'] ?? null)) {
                throw new RuntimeException("Brinker API returned no product list on page {$page}.");
            }

            array_push($products, ...$response['products']);
            $totalPages = (int) ($response['total_pages'] ?? 1);
            $total = (int) ($response['total'] ?? count($products));
            $page++;
        } while ($page <= $totalPages);

        if (count($products) !== $total) {
            throw new RuntimeException('Brinker API returned '.count($products)." products, expected {$total}.");
        }

        return $products;
    }
}
