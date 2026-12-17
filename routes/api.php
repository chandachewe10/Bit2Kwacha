<?php

use App\Http\Controllers\AirtimeController;
use App\Http\Controllers\API\OPENNODE\ConfirmBitCoinToAirtimeController;
use App\Http\Controllers\API\OPENNODE\ConfirmBitCoinToBankController;
use App\Http\Controllers\API\OPENNODE\ConfirmBitCoinToMobileController;
use App\Http\Controllers\ExchangeRateController;
use App\Http\Controllers\Lenco\ConfirmMobileToBitcoinController;
use App\Http\Controllers\Lenco\LencoWebhookController;
use App\Http\Controllers\Lenco\MobileMoneyController;
use App\Http\Controllers\Lenco\PaymentController;
use App\Http\Controllers\SellBitcoinController;
use App\Http\Controllers\StatusController;
use App\Http\Middleware\ResolveZambianMobileMoneyRecipient;
use Illuminate\Support\Facades\Route;

Route::get('/status', [StatusController::class, 'health'])
    ->middleware('throttle:60,1')
    ->name('api.status.health');

// Webhook routes (OpenNode callbacks)
Route::post('/confirm-bitcoin-to-bank', [ConfirmBitCoinToBankController::class, 'confirmBitCoinToBankPayments'])
    ->middleware(['webhook.ipban', 'throttle:120,1']);
Route::post('/confirm-bitcoin-to-mobile', [ConfirmBitCoinToMobileController::class, 'confirmBitCoinToMobileMoneyPayments'])
    ->middleware(['webhook.ipban', 'throttle:120,1']);
Route::post('/confirm-bitcoin-to-airtime', [ConfirmBitCoinToAirtimeController::class, 'confirmBitCoinToAirtimePayments'])
    ->middleware(['webhook.ipban', 'throttle:120,1']);
Route::post('/confirm-mobile-to-bitcoin', [ConfirmMobileToBitcoinController::class, 'confirmMobileToBitcoinPayments'])
    ->middleware(['webhook.ipban', 'throttle:120,1']);

// Webhook route (Lenco callbacks)
Route::post('/lenco/webhook', [LencoWebhookController::class, 'handle'])
    ->middleware(['webhook.ipban', 'throttle:120,1'])
    ->name('api.lenco.webhook');

// Mobile App API Routes
Route::get('/exchange-rates', [ExchangeRateController::class, 'getRates'])
    ->middleware('throttle:60,1')
    ->name('api.exchange.rates');
Route::post('/check-balance', [ExchangeRateController::class, 'checkBalance'])
    ->middleware('throttle:30,1')
    ->name('api.check.balance');
Route::get('/get-balance', [ExchangeRateController::class, 'getBalance'])
    ->middleware('throttle:30,1')
    ->name('api.get.balance');
Route::post('/resolve-mobile-money', [MobileMoneyController::class, 'resolve'])
    ->middleware('throttle:10,1')
    ->name('api.resolve.mobile.money');
Route::post('/check-lenco-balance', [SellBitcoinController::class, 'checkFloat'])
    ->middleware('throttle:30,1')
    ->name('api.check.lenco.balance');
Route::post('/check-airtime-balance', [AirtimeController::class, 'checkBalance'])
    ->middleware('throttle:30,1')
    ->name('api.check.airtime.balance');
Route::post('/generate-invoice', [SellBitcoinController::class, 'generateInvoice'])
    ->middleware([ResolveZambianMobileMoneyRecipient::class, 'throttle:20,1'])
    ->name('api.generate.invoice');
Route::post('/generate-airtime-invoice', [AirtimeController::class, 'generateInvoice'])
    ->middleware('throttle:20,1')
    ->name('api.generate.airtime.invoice');
Route::post('/prepare-buy-checkout', [PaymentController::class, 'prepareCheckout'])
    ->middleware('throttle:20,1')
    ->name('api.prepare.buy.checkout');
Route::post('/complete-subscription', [PaymentController::class, 'completeSubscription'])
    ->middleware('throttle:20,1')
    ->name('api.complete.subscription');
