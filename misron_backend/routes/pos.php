<?php

/*
|--------------------------------------------------------------------------
| POS Routes
|--------------------------------------------------------------------------
|
| Here is where you can register admin routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

use App\Http\Controllers\Admin\BarcodeController;
use App\Http\Controllers\Admin\QrCodeController;
use App\Http\Controllers\Admin\SmartQrPosController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\BusinessSettingsController;
use App\Http\Controllers\Seller\PosController as SellerPosController;

Route::controller(PosController::class)->group(function () {

});

//Admin
Route::group(['prefix' => 'admin', 'middleware' => ['auth', 'admin']], function () {
    //pos
    Route::controller(PosController::class)->group(function () {
        Route::get('/pos', 'index')->name('poin-of-sales.index');
        Route::get('/pos/products', 'search')->name('pos.search_product');
        Route::post('/add-to-cart-pos', 'addToCart')->name('pos.addToCart');
        Route::post('/update-quantity-cart-pos', 'updateQuantity')->name('pos.updateQuantity');
        Route::post('/remove-from-cart-pos', 'removeFromCart')->name('pos.removeFromCart');
        Route::post('/update-session-user-cart-data', 'updateSessionUserCartData')->name('pos.updateSessionUserCartData');
        Route::post('/get_shipping_address', 'getShippingAddress')->name('pos.getShippingAddress');
        Route::post('/setDiscount', 'setDiscount')->name('pos.setDiscount');
        Route::post('/setShipping', 'setShipping')->name('pos.setShipping');
        Route::post('/partial-payment', 'partialPayment')->name('pos.partial-payment');
        Route::post('/set-shipping-address', 'set_shipping_address')->name('pos.set-shipping-address');
        Route::post('/pos-order-summary', 'get_order_summary')->name('pos.getOrderSummary');
        Route::post('/pos-order', 'order_store')->name('pos.order_place')->middleware('retry.deadlock');
        Route::get('/pos-activation', 'configuration')->name('poin-of-sales.activation');
        Route::get('/pos/thermal-printer/{order_id}', 'invoice')->name('admin.invoice.thermal_printer');
    });
    //  Barcode Generator
    Route::resource('barcodes', BarcodeController::class);
    // In your routes file
   Route::get('/products/search', [BarcodeController::class, 'search'])->name('products.search');
   Route::post('/barcodes/generate', [BarcodeController::class, 'generate'])->name('barcodes.generate');

    // Smart QR POS (independent of the barcode screens above). The scanning page and its JSON actions share the POS session cart.
    Route::get('/pos/smart-qr', [SmartQrPosController::class, 'index'])->name('smartqr.pos');
    Route::prefix('pos/qr')->name('smartqr.')->controller(SmartQrPosController::class)->group(function () {
        Route::post('/resolve', 'scan')->middleware('throttle:300,1')->name('scan');          // resolve a token and add it to the POS cart
        Route::get('/product/{token}', 'product')->middleware('throttle:300,1')->name('product'); // look a token up without adding it
        Route::get('/cart', 'cart')->name('cart');
        Route::post('/cart/quantity', 'quantity')->name('cart.quantity');
        Route::post('/cart/remove', 'remove')->name('cart.remove');
        Route::post('/cart/discount', 'discount')->name('cart.discount');
    });

    // QR Code Management
    Route::prefix('qr-codes')->name('qrcodes.')->controller(QrCodeController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/generate', 'generate')->middleware('throttle:60,1')->name('generate');
        Route::match(['get', 'post'], '/print', 'labels')->name('labels');
        Route::post('/print/log', 'printLog')->name('print.log');
        Route::patch('/{id}/status', 'status')->whereNumber('id')->name('status');
        Route::get('/history', 'history')->name('history');
    });
});

//Seller
Route::group(['prefix' => 'seller', 'middleware' => ['seller', 'verified']], function () {
    Route::controller(SellerPosController::class)->group(function () {
        Route::get('/pos', 'index')->name('poin-of-sales.seller_index');
        Route::get('/pos/products', 'search')->name('pos.search_seller_product');
        Route::post('/add-to-cart-pos', 'addToCart')->name('seller.pos.addToCart');
        Route::post('/update-quantity-cart-pos', 'updateQuantity')->name('seller.pos.updateQuantity');
        Route::post('/remove-from-cart-pos', 'removeFromCart')->name('seller.pos.removeFromCart');
        Route::post('/update-session-user-cart-data', 'updateSessionUserCartData')->name('seller.pos.updateSessionUserCartData');
        Route::post('/get_shipping_address', 'getShippingAddress')->name('seller.pos.getShippingAddress');
        Route::post('/setDiscount', 'setDiscount')->name('seller.pos.setDiscount');
        Route::post('/setShipping', 'setShipping')->name('seller.pos.setShipping');
        Route::post('/set-shipping-address', 'set_shipping_address')->name('seller.pos.set-shipping-address');
        Route::post('/pos-order-summary', 'get_order_summary')->name('seller.pos.getOrderSummary');
        Route::post('/pos-order', 'order_store')->name('seller.pos.order_place')->middleware('retry.deadlock');
        Route::get('/pos-configuration', 'configuration')->name('pos.configuration');
        Route::post('/pos-configuration/update', 'posConfigurationUpdate')->name('pos_configuration.update');
        Route::get('/pos/thermal-printer/{order_id}', 'invoice')->name('seller.invoice.thermal_printer');
    });
});
