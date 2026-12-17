<?php

use App\Http\Controllers\AirtimeController;
use App\Http\Controllers\ExchangeRateController;
use App\Http\Controllers\Lenco\PaymentController;
use App\Http\Controllers\SellBitcoinController;
use App\Http\Controllers\StatusController;
use App\Http\Middleware\ResolveZambianMobileMoneyRecipient;
use App\Services\BuyCheckoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/privacy-terms', function () {
    return view('terms');
})->name('terms');

Route::get('/status', [StatusController::class, 'page'])
    ->middleware('throttle:60,1')
    ->name('status.page');

Route::get('/status/health', [StatusController::class, 'health'])
    ->middleware('throttle:60,1')
    ->name('status.health');

Route::get('/api/status', [StatusController::class, 'health'])
    ->middleware('throttle:60,1')
    ->name('status.health.api');

Route::get('/subscription/payment', function (
    Request $request,
    BuyCheckoutService $checkout
) {
    $data = null;

    $checkoutToken = (string) $request->query('checkout', '');
    if ($checkoutToken !== '') {
        $data = $checkout->pullCheckout($checkoutToken);
        if (is_array($data)) {
            session()->put('pending_transaction_data', $data);
        }
    } elseif ($request->filled('amount_kwacha') || $request->filled('phone')) {
        $result = $checkout->prepare($request);
        if (!is_array($result)) {
            return $result;
        }
        $data = $result;
        session()->put('pending_transaction_data', $data);
    } else {
        $data = session()->get('pending_transaction_data');
    }

    if (!$data) {
        return redirect('/')->with('error', 'Please start a Bitcoin purchase first.');
    }

    return view('gateways.Lenco.LencoPayments', ['data' => $data]);
})->middleware('throttle:30,1')->name('subscription.lenco');

Route::post('/subscription/payment', function (
    Request $request,
    BuyCheckoutService $checkout
) {
    $result = $checkout->prepare($request);
    if (!is_array($result)) {
        return $result;
    }

    session()->put('pending_transaction_data', $result);

    return redirect()->route('subscription.lenco');
})->middleware('throttle:30,1');

Route::post('/complete-subscription', [PaymentController::class, 'completeSubscription'])
    ->middleware('throttle:20,1')
    ->name('complete.subscription');

Route::post('/generate-invoice', [SellBitcoinController::class, 'generateInvoice'])
    ->middleware([ResolveZambianMobileMoneyRecipient::class, 'throttle:20,1'])
    ->name('generate.invoice');

Route::post('/generate-airtime-invoice', [AirtimeController::class, 'generateInvoice'])
    ->middleware('throttle:20,1')
    ->name('generate.airtime.invoice');

Route::get('/api/exchange-rates', [ExchangeRateController::class, 'getRates'])
    ->middleware('throttle:60,1')
    ->name('exchange.rates');

Route::post('/api/check-balance', [ExchangeRateController::class, 'checkBalance'])
    ->middleware('throttle:30,1')
    ->name('check.balance');

Route::get('/api/get-balance', [ExchangeRateController::class, 'getBalance'])
    ->middleware('throttle:30,1')
    ->name('get.balance');

Route::post('/api/check-lenco-balance', [SellBitcoinController::class, 'checkFloat'])
    ->middleware('throttle:30,1')
    ->name('check.lenco.balance');

Route::post('/api/check-airtime-balance', [AirtimeController::class, 'checkBalance'])
    ->middleware('throttle:30,1')
    ->name('check.airtime.balance');
