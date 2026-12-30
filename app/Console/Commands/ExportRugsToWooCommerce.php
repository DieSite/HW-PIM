<?php

namespace App\Console\Commands;

use App\Enums\ProductKind;
use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Console\Command;

class ExportRugsToWooCommerce extends Command
{
    protected $signature = 'wc:export-rugs
                            {--dry-run : Show how many products would be synced without actually syncing}
                            {--limit= : Maximum number of rugs to process}';

    protected $description = 'Sync every active rug with its variants to WooCommerce';

    public function handle(ProductService $productService): void
    {
        $query = Product::whereNull('parent_id')->where('status', 1)->whereHas('variants')->orderBy('id');

        if ($cushionFamilyId = ProductKind::cushionFamilyId()) {
            $query->where('attribute_family_id', '!=', $cushionFamilyId);
        }

        if ($limit = $this->option('limit')) {
            $query->limit((int) $limit);
        }

        $ids = $query->pluck('id');

        if ($ids->isEmpty()) {
            $this->info('No active rugs found.');

            return;
        }

        $products = $ids->count() + $ids->chunk(1000)->sum(fn ($chunk) => Product::whereIn('parent_id', $chunk)->count());
        $hours = round($products / max(1, (int) config('woocommerce_sync.rate_limit.per_minute')) / 60, 1);
        $summary = "{$ids->count()} rug(s), {$products} products including variants, at least {$hours} hour(s) at the sync rate limit";

        if ($this->option('dry-run')) {
            $this->info("Dry run: {$summary} would be synced to WooCommerce.");

            return;
        }

        $this->info("Queueing {$summary}...");
        $this->output->progressStart($ids->count());

        foreach ($ids->chunk(50) as $chunk) {
            foreach (Product::whereIn('id', $chunk)->with('variants')->get() as $product) {
                $productService->triggerWCSyncForParent($product);
                $this->output->progressAdvance();
            }
        }

        $this->output->progressFinish();
        $this->info('Done. The queue sends them to WooCommerce in the background.');
    }
}
