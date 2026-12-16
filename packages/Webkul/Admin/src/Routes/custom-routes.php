<?php

use App\Http\Controllers\AdminMenuController;
use App\Http\Controllers\AiDescriptionController;
use App\Http\Controllers\BolSyncController;
use App\Http\Controllers\CompetitorAnalysisController;
use App\Http\Controllers\CrossSellController;
use App\Http\Controllers\CustomBolComController;
use App\Http\Controllers\CustomImportController;
use App\Http\Controllers\PhotoroomController;
use App\Http\Controllers\Tools\AiDescriptionsController;
use App\Http\Controllers\Tools\BulkEditController;
use App\Http\Controllers\Tools\CompetitorPricesController;
use App\Http\Controllers\Tools\DeliveryTimesController;
use App\Http\Controllers\Tools\DropboxController;
use App\Http\Controllers\Tools\ErroredProductsController;
use App\Http\Controllers\Tools\EurgrosController;
use App\Http\Controllers\Tools\ExternalSystemsController;
use App\Http\Controllers\Tools\HordeurenAnalysisController;
use App\Http\Controllers\Tools\ProductHWStockEditorController;
use App\Http\Controllers\Tools\ProductStockEditorController;
use App\Http\Controllers\Tools\StockLookupController;
use App\Http\Controllers\WooCommerceSyncController;
use Illuminate\Support\Facades\Route;

Route::group(['middleware' => ['web', 'admin']], function () {
    Route::prefix('catalog/products/{productId}/photoroom')->group(function () {
        Route::post('{attributeCode}/transform', [PhotoroomController::class, 'transform'])
            ->name('admin.catalog.products.photoroom.transform');
    });

    Route::post('catalog/products/ai-description', [AiDescriptionController::class, 'generate'])
        ->name('admin.catalog.products.ai-description.generate');

    Route::get('catalog/products/{productId}/cross-sells/candidates', [CrossSellController::class, 'candidates'])
        ->name('admin.catalog.products.cross-sells.candidates');

    Route::post('catalog/products/cross-sells', [CrossSellController::class, 'connect'])
        ->name('admin.catalog.products.cross-sells.connect');

    Route::get('catalog/products/{productId}/competitor-analysis', [CompetitorAnalysisController::class, 'show'])
        ->whereNumber('productId')
        ->name('admin.catalog.products.competitor-analysis.show');

    Route::post('catalog/products/{productId}/competitor-prices/{competitorPrice}/exclude', [CompetitorAnalysisController::class, 'exclude'])
        ->whereNumber('productId')
        ->name('admin.catalog.products.competitor-prices.exclude');

    Route::delete('catalog/products/{productId}/competitor-prices/{competitorPrice}/exclude', [CompetitorAnalysisController::class, 'include'])
        ->whereNumber('productId')
        ->name('admin.catalog.products.competitor-prices.include');
});

Route::group(['middleware' => ['web', 'admin']], function () {
    Route::prefix('custom')->group(function () {
        Route::get('imports', [CustomImportController::class, 'index'])->name('admin.custom.imports.index');
        Route::post('imports/upload', [CustomImportController::class, 'upload'])->name('admin.custom.imports.upload');
    });
});

Route::group(['middleware' => ['web', 'admin']], function () {
    Route::post('menu-weergave', [AdminMenuController::class, 'update'])->name('admin.menu-mode.update');

    Route::get('voorraad-zoeken', [StockLookupController::class, 'index'])->name('admin.simple-stock.index');
    Route::get('voorraad-zoeken/{rug}', [StockLookupController::class, 'show'])->whereNumber('rug')->name('admin.simple-stock.show');

    Route::prefix('tools')->group(function () {
        Route::get('stock', [ProductStockEditorController::class, 'index'])->name('admin.tools.product-stock-editor.index');
        Route::post('stock', [ProductStockEditorController::class, 'update'])->name('admin.tools.product-stock-editor.post');

        Route::get('/showroom-stock', [ProductHWStockEditorController::class, 'index'])->name('admin.tools.product-hw-stock-editor.index');
        Route::post('/showroom-stock', [ProductHWStockEditorController::class, 'update'])->name('admin.tools.product-hw-stock-editor.post');

        Route::get('/errored-products', [ErroredProductsController::class, 'index'])->name('admin.tools.errored-products.index');

        Route::get('/bulk-edit', [BulkEditController::class, 'index'])->name('admin.tools.bulk-edit.index');
        Route::post('/bulk-edit/preview', [BulkEditController::class, 'preview'])->name('admin.tools.bulk-edit.preview');
        Route::post('/bulk-edit', [BulkEditController::class, 'apply'])->name('admin.tools.bulk-edit.apply');

        Route::get('/ai-teksten', [AiDescriptionsController::class, 'index'])->name('admin.tools.ai-descriptions.index');
        Route::post('/ai-teksten/preview', [AiDescriptionsController::class, 'preview'])->name('admin.tools.ai-descriptions.preview');
        Route::post('/ai-teksten', [AiDescriptionsController::class, 'run'])->name('admin.tools.ai-descriptions.run');
        Route::get('/ai-teksten/concepten', [AiDescriptionsController::class, 'review'])->name('admin.tools.ai-descriptions.review');
        Route::post('/ai-teksten/concepten/{draft}/beoordeling', [AiDescriptionsController::class, 'decide'])->name('admin.tools.ai-descriptions.decide');
        Route::post('/ai-teksten/concepten/opnieuw', [AiDescriptionsController::class, 'regenerateAll'])->name('admin.tools.ai-descriptions.regenerate-all');
        Route::post('/ai-teksten/concepten/weggooien', [AiDescriptionsController::class, 'discardAll'])->name('admin.tools.ai-descriptions.discard-all');
        Route::post('/ai-teksten/concepten/{draft}/opnieuw', [AiDescriptionsController::class, 'regenerate'])->name('admin.tools.ai-descriptions.regenerate');
        Route::post('/ai-teksten/concepten/{draft}/aanpassen', [AiDescriptionsController::class, 'edit'])->name('admin.tools.ai-descriptions.edit');
        Route::post('/ai-teksten/concepten/{draft}/terugdraaien', [AiDescriptionsController::class, 'revert'])->name('admin.tools.ai-descriptions.revert');
        Route::post('/ai-teksten/alles-publiceren', [AiDescriptionsController::class, 'approveAndApplyAll'])->name('admin.tools.ai-descriptions.approve-and-apply-all');
        Route::post('/ai-teksten/publiceren', [AiDescriptionsController::class, 'apply'])->name('admin.tools.ai-descriptions.apply');

        Route::get('/eurogros/voorraadlijst', [EurgrosController::class, 'downloadVoorraadlijst'])->name('admin.tools.eurgros.vooraadlijst');

        Route::get('/hordeuren-analyse', [HordeurenAnalysisController::class, 'index'])->name('admin.tools.hordeuren-analyse.index');
        Route::post('/hordeuren-analyse', [HordeurenAnalysisController::class, 'run'])->name('admin.tools.hordeuren-analyse.run');

        Route::get('/concurrentieprijzen', [CompetitorPricesController::class, 'index'])->name('admin.tools.competitor-prices.index');
        Route::post('/concurrentieprijzen', [CompetitorPricesController::class, 'update'])->name('admin.tools.competitor-prices.update');

        Route::get('/levertijden', [DeliveryTimesController::class, 'index'])->name('admin.tools.delivery-times.index');
        Route::post('/levertijden', [DeliveryTimesController::class, 'update'])->name('admin.tools.delivery-times.update');

        Route::get('/dropbox', [DropboxController::class, 'index'])->name('admin.tools.dropbox.index');
        Route::post('/dropbox/connect', [DropboxController::class, 'connect'])->name('admin.tools.dropbox.connect');
        Route::get('/dropbox/callback', [DropboxController::class, 'callback'])->name('admin.tools.dropbox.callback');
        Route::post('/dropbox/disconnect', [DropboxController::class, 'disconnect'])->name('admin.tools.dropbox.disconnect');

        Route::get('/externe-koppelingen', [ExternalSystemsController::class, 'index'])->name('admin.tools.external-systems.index');
    });

    Route::prefix('custom')->group(function () {
        Route::get('bolCom', [CustomBolComController::class, 'index'])->name('admin.custom.bolCom.index');
        Route::get('bolCom/create', [CustomBolComController::class, 'create'])->name('admin.custom.bolCom.create');
        Route::post('bolCom', [CustomBolComController::class, 'store'])->name('admin.custom.bolCom.store');
        Route::get('bolCom/{id}/edit', [CustomBolComController::class, 'edit'])->name('admin.custom.bolCom.edit');
        Route::put('bolCom/{id}', [CustomBolComController::class, 'update'])->name('admin.custom.bolCom.update');
        Route::delete('bolCom/{id}', [CustomBolComController::class, 'destroy'])->name('admin.custom.bolCom.destroy');
        Route::get('bolCom/{id}/test', [CustomBolComController::class, 'test'])->name('admin.custom.bolCom.test');
        Route::post('/bolCom/bulk-sync', [CustomBolComController::class, 'bulkSync'])->name('admin.custom.bolCom.bulkSync');

        Route::post('bolCom/products/{productId}/retry', [BolSyncController::class, 'retry'])
            ->name('admin.custom.bolCom.product.retry');
        Route::get('bolCom/products/{productId}/timeline', [BolSyncController::class, 'timeline'])
            ->name('admin.custom.bolCom.product.timeline');

        Route::post('wooCommerce/products/{productId}/retry', [WooCommerceSyncController::class, 'retry'])
            ->name('admin.custom.wooCommerce.product.retry');
        Route::get('wooCommerce/products/{productId}/timeline', [WooCommerceSyncController::class, 'timeline'])
            ->name('admin.custom.wooCommerce.product.timeline');
    });
});
