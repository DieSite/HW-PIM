<?php

namespace App\Providers;

use App\Enums\ProductKind;
use App\Exceptions\Handler;
use App\Jobs\Middleware\ThrottlesWooCommerceSync;
use App\Jobs\SyncCategoryToWooCommerceJob;
use App\Listeners\RecordExternalRequest;
use App\Models\Product;
use App\Monitor\AlertFailedJob;
use App\Monitor\HorizonQueueStats;
use App\Observers\AndereVormenMirror;
use App\Services\AI\AiSettings;
use App\Services\DeliveryTimeService;
use App\Services\PoolhoogteNormalizer;
use App\Services\WooCommerce\WooCommerceSyncQueue;
use App\Services\WooCommerce\WooCommerceSyncQueueJobRepository;
use App\Services\WooCommerce\WooCommerceSyncQueueWorkloadRepository;
use Diesite\Monitor\Metrics\QueueStats;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Queue\Events\JobFailed as QueueJobFailed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\DriverInterface;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\Repositories\RedisWorkloadRepository;
use Laravel\Passport\Passport;
use Webkul\Product\Models\Product as WebkulProduct;
use Webkul\Theme\ViewRenderEventManager;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->app->bind(DriverInterface::class, function () {
            if (extension_loaded('imagick')) {
                return new ImagickDriver();
            }

            if (extension_loaded('gd')) {
                return new GdDriver();
            }

            throw new \RuntimeException('No supported image driver found.');
        });

        $this->app->singleton(ImageManager::class, function ($app) {
            return new ImageManager($app->make(DriverInterface::class));
        });

        Schema::defaultStringLength(191);

        // Webkul code saves the package model, app code the subclass; Eloquent
        // fires model events per class, so both are observed.
        Product::observe(AndereVormenMirror::class);
        WebkulProduct::observe(AndereVormenMirror::class);

        /**
         * OAuth consent screen for MCP clients (Passport 13 ships no views).
         * Guests on /oauth/authorize log in first via mcp.oauth.login, which
         * keeps the pending authorization as the intended URL. There is no
         * route named "login", so every other guest goes to the admin login.
         */
        Passport::authorizationView('mcp.authorize');

        AuthenticationException::redirectUsing(fn ($request) => $request->is('oauth/*')
            ? route('mcp.oauth.login')
            : route('admin.session.create'));

        /**
         * Ceiling on outgoing WooCommerce product writes, one slot per
         * product (a parent rug and each of its variants are separate jobs).
         * Applied by {@see ThrottlesWooCommerceSync}; a job that finds the
         * window full waits for the next one instead of being dropped.
         */
        RateLimiter::for(
            ThrottlesWooCommerceSync::LIMITER,
            fn () => Limit::perMinute((int) config('woocommerce_sync.rate_limit.per_minute'))
        );

        ParallelTesting::setUpTestDatabase(function (string $database, int $token) {
            Artisan::call('db:seed');
        });

        /**
         * Catches failures the worker never report()s, such as a job calling
         * $this->fail(). Horizon's own JobFailed carries the same exception, so
         * listening to it as well only sent every failure twice.
         */
        Event::listen(QueueJobFailed::class, function (QueueJobFailed $event) {
            Handler::captureInSentry($event->exception);
        });

        Event::listen(QueueJobFailed::class, [AlertFailedJob::class, 'handle']);

        /**
         * Every outgoing HTTP call is counted for Tools → Externe koppelingen.
         */
        Event::listen(ResponseReceived::class, [RecordExternalRequest::class, 'handleResponse']);
        Event::listen(ConnectionFailed::class, [RecordExternalRequest::class, 'handleFailure']);

        /**
         * A category saved in the admin is created in WooCommerce straight
         * away; the product export drops categories it has no mapping for.
         */
        Event::listen(['catalog.category.create.after', 'catalog.category.update.after'], function (mixed $category): void {
            if (is_object($category) && isset($category->id)) {
                SyncCategoryToWooCommerceJob::dispatch((int) $category->id);
            }
        });

        /**
         * Keep a variant's delivery time in step with its stock on every save:
         * the stock imports, the stock tools and the product form all save the
         * model. Registered on both classes, as Eloquent names model events
         * after the concrete class.
         */
        foreach ([WebkulProduct::class, Product::class] as $productModel) {
            $productModel::saving(fn (WebkulProduct $product) => app(DeliveryTimeService::class)->applyTo($product));
        }

        /**
         * Store the poolhoogte in one format on every save, so the shop filter
         * does not get "25mm" next to "25 mm". The listener must not return
         * applyTo()'s result: false from a saving listener cancels the save.
         */
        foreach ([WebkulProduct::class, Product::class] as $productModel) {
            $productModel::saving(function (WebkulProduct $product): void {
                app(PoolhoogteNormalizer::class)->applyTo($product);
            });
        }

        Event::listen('unopim.admin.catalog.product.edit.form.after', function (ViewRenderEventManager $event) {
            $product = $event->getParam('product');

            if (! $product instanceof WebkulProduct) {
                return;
            }

            $appProduct = Product::with(['bolSyncEvents.credential', 'wooCommerceSyncEvents'])->find($product->id);

            if ($appProduct === null) {
                return;
            }

            if (ProductKind::of($appProduct) !== ProductKind::Cushion) {
                $event->addTemplate(view('admin::custom.bolCom.timeline', [
                    'product' => $appProduct,
                    'events'  => $appProduct->bolSyncEvents,
                ])->render());
            }

            $event->addTemplate(view('admin::custom.wooCommerce.timeline', [
                'product' => $appProduct,
                'events'  => $appProduct->wooCommerceSyncEvents,
            ])->render());
        });

        // Render the primary-image editor directly below the image gallery
        // (the "afbeelding" asset field), not at the bottom of the form.
        Event::listen('unopim.admin.products.dynamic-attribute-fields.control.asset.after', function (ViewRenderEventManager $event) {
            $field = $event->getParam('field');

            if (! config('product_image_editor.enabled')
                || ! $field
                || $field->code !== config('product_image_editor.primary_attribute')) {
                return;
            }

            $productId = request()->route('id');
            $product = $productId ? WebkulProduct::find($productId) : null;

            if (! $product instanceof WebkulProduct) {
                return;
            }

            $event->addTemplate(view('admin::custom.productImageEditor.editor', [
                'product' => $product,
            ])->render());
        });

        // A per-field "write this one with AI" button under each text the
        // generator can produce. The header button still does all three in a
        // single call; this is for touching up one of them without paying for
        // the other two.
        Event::listen('unopim.admin.products.dynamic-attribute-fields.control.textarea.after', function (ViewRenderEventManager $event) {
            $field = $event->getParam('field');

            if (! $field || ! array_key_exists($field->code, (array) config('ai.fields'))) {
                return;
            }

            if (! app(AiSettings::class)->enabled()) {
                return;
            }

            // Descriptions live on the parent; a variant's text fields are all null.
            $productId = request()->route('id');
            $product = $productId ? WebkulProduct::find($productId) : null;

            if (! $product instanceof WebkulProduct || $product->parent_id) {
                return;
            }

            $event->addTemplate(view('admin::custom.aiTexts.field-button', [
                'fieldCode' => $field->code,
            ])->render());
        });
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(base_path('config/image_editor_settings.php'), 'core');
        $this->mergeConfigFrom(base_path('config/product_image_settings.php'), 'core');
        $this->mergeConfigFrom(base_path('config/competitor_pricing_settings.php'), 'core');
        $this->mergeConfigFrom(base_path('config/afwerkingen_settings.php'), 'core');
        $this->mergeConfigFrom(base_path('config/ai_settings.php'), 'core');

        $this->app->bind(QueueStats::class, HorizonQueueStats::class);

        /*
         * Products waiting for a WooCommerce sync wait in MySQL, not as Redis
         * jobs; these show them in Horizon's pending list and workload anyway.
         * Registered after Horizon's own bindings, so they replace them.
         */
        $this->app->singleton(JobRepository::class, WooCommerceSyncQueueJobRepository::class);
        $this->app->singleton(WorkloadRepository::class, fn ($app): WorkloadRepository => new WooCommerceSyncQueueWorkloadRepository(
            $app->make(RedisWorkloadRepository::class),
            $app->make(WooCommerceSyncQueue::class),
        ));
    }
}
