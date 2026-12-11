<?php

use App\Exceptions\MobileMoneyLookupException;
use App\Http\Controllers\AirtimeController;
use App\Http\Controllers\ExchangeRateController;
use App\Http\Controllers\Lenco\PaymentController;
use App\Http\Controllers\SellBitcoinController;
use App\Http\Controllers\StatusController;
use App\Http\Middleware\ResolveZambianMobileMoneyRecipient;
use App\Services\BitcoinPricingService;
use App\Services\LencoMobileMoneyService;
use App\Support\LightningInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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

$prepareBuyCheckout = function (
    Request $request,
    LencoMobileMoneyService $lenco,
    BitcoinPricingService $pricing
) {
    $validated = $request->validate([
        'phone' => ['required', 'string', 'max:20'],
        'amount_kwacha' => ['required', 'numeric', 'min:1'],
        'lightning_invoice' => ['required', 'string', 'min:50', 'max:2000'],
        'name' => ['nullable', 'string', 'max:120'],
        'email' => ['nullable', 'email', 'max:150'],
        'type' => ['nullable', 'in:buy'],
    ]);

    $lightningInvoice = LightningInvoice::normalize($validated['lightning_invoice']);

    try {
        $resolved = $lenco->resolve($validated['phone']);
    } catch (\InvalidArgumentException $exception) {
        return $request->expectsJson()
            ? response()->json(['status' => 'error', 'message' => $exception->getMessage()], 422)
            : response($exception->getMessage(), 422);
    } catch (MobileMoneyLookupException $exception) {
        Log::warning('Mobile-money provider error before checkout', [
            'status_code' => $exception->getStatusCode(),
        ]);
        return $request->expectsJson()
            ? response()->json(['status' => 'error', 'message' => $exception->getMessage()], $exception->getStatusCode())
            : response($exception->getMessage(), $exception->getStatusCode());
    } catch (\RuntimeException $exception) {
        return $request->expectsJson()
            ? response()->json(['status' => 'error', 'message' => $exception->getMessage()], 422)
            : response($exception->getMessage(), 422);
    } catch (\Throwable $exception) {
        Log::warning('Could not resolve mobile-money recipient before checkout', [
            'message' => $exception->getMessage(),
        ]);
        $msg = 'We could not verify this mobile-money number. Please check it and try again.';
        return $request->expectsJson()
            ? response()->json(['status' => 'error', 'message' => $msg], 422)
            : response($msg, 422);
    }

    $calculated = $pricing->calculateBuyFromKwacha((float) $validated['amount_kwacha']);

    $invoiceCheck = LightningInvoice::assertExactSats($lightningInvoice, (int) $calculated['amount_sats']);
    if (!($invoiceCheck['ok'] ?? false)) {
        throw ValidationException::withMessages([
            'lightning_invoice' => $invoiceCheck['message']
                ?? ('Paste the exact Lightning invoice of ' . number_format((int) $calculated['amount_sats']) . ' sats.'),
        ]);
    }

    $data = array_merge($calculated, [
        'reference' => 'b2k-' . Str::uuid()->toString(),
        'phone' => $resolved['phone'],
        'recipient_name' => $resolved['account_name'],
        'operator' => $resolved['operator'],
        'name' => trim((string) ($validated['name'] ?? '')) ?: $resolved['account_name'],
        'email' => trim((string) ($validated['email'] ?? '')) ?: 'customer@bitkwik.com',
        'lightning_invoice' => $lightningInvoice,
        'type' => 'buy',
        'user_id' => auth()->check() ? auth()->id() : null,
    ]);

    session()->put('pending_transaction_data', $data);

    return $data;
};

Route::get('/subscription/payment', function (
    Request $request,
    LencoMobileMoneyService $lenco,
    BitcoinPricingService $pricing
) use ($prepareBuyCheckout) {
    if ($request->filled('amount_kwacha') || $request->filled('phone')) {
        $result = $prepareBuyCheckout($request, $lenco, $pricing);
        if (!is_array($result)) {
            return $result;
        }
        $data = $result;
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
    LencoMobileMoneyService $lenco,
    BitcoinPricingService $pricing
) use ($prepareBuyCheckout) {
    $result = $prepareBuyCheckout($request, $lenco, $pricing);
    if (!is_array($result)) {
        return $result;
    }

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
