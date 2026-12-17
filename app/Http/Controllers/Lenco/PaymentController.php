<?php

namespace App\Http\Controllers\Lenco;

use App\Exceptions\MobileMoneyLookupException;
use App\Http\Controllers\Controller;
use App\Models\MobileToBitcoin;
use App\Services\BitcoinPricingService;
use App\Services\BuyCheckoutService;
use App\Services\LencoMobileMoneyService;
use App\Services\OpenNodeService;
use App\Services\ZambianMobileNumber;
use App\Support\LightningInvoice;
use App\Support\LogSanitizer;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    /**
     * Mobile-friendly buy checkout: validate + price server-side, then return a short
     * browser URL. Avoids stuffing long Lightning invoices into GET query strings.
     */
    public function prepareCheckout(Request $request, BuyCheckoutService $checkout)
    {
        try {
            $result = $checkout->prepare($request);
            if (!is_array($result)) {
                return $result;
            }

            $token = $checkout->storeCheckout($result);
            session()->put('pending_transaction_data', $result);

            return response()->json([
                'status' => 'success',
                'checkout_url' => $checkout->checkoutUrl($token),
                'reference' => $result['reference'] ?? null,
                'amount_sats' => $result['amount_sats'] ?? null,
                'total_amount' => $result['total_amount'] ?? null,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => collect($e->errors())->flatten()->first() ?: 'Validation failed.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Buy checkout prepare failed', ['message' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => 'Unable to start payment. Please try again.',
            ], 500);
        }
    }

    public function completeSubscription(
        Request $request,
        LencoMobileMoneyService $lenco,
        BitcoinPricingService $pricing
    ) {
        try {
            $paymentData = $request->has('payment_data')
                ? (is_array($request->input('payment_data'))
                    ? $request->input('payment_data')
                    : json_decode((string) $request->input('payment_data'), true))
                : [];

            if (!is_array($paymentData)) {
                $paymentData = [];
            }

            $sessionData = session()->get('pending_transaction_data', []);

            // Ownership guard if session originated from an authenticated user
            if (is_array($sessionData) && !empty($sessionData['user_id'])) {
                if (!auth()->check() || (int) auth()->id() !== (int) $sessionData['user_id']) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized transaction access.',
                    ], 403);
                }
            }

            $reference = $request->input('reference')
                ?? $paymentData['reference']
                ?? $paymentData['lencoReference']
                ?? null;

            if (!is_string($reference) || trim($reference) === '') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'A valid Lenco payment reference is required.',
                ], 422);
            }

            $reference = trim($reference);

            if (!empty($sessionData['reference']) && $sessionData['reference'] !== $reference) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Payment reference does not match active checkout session.',
                ], 422);
            }

            $lightningInvoice = LightningInvoice::normalize(
                (string) ($sessionData['lightning_invoice'] ?? $request->input('lightning_invoice') ?? '')
            );

            // Serialize concurrent attempts for the same Lenco reference
            $lock = Cache::lock('lenco:redeem:' . sha1($reference), 30);
            if (!$lock->get()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This payment is currently being processed. Please wait.',
                ], 409);
            }

            try {
                if (MobileToBitcoin::where('external_id', $reference)->exists()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'This payment reference has already been processed.',
                    ], 409);
                }

                // Server-side Lenco verification (never trust client-reported payment success or amount)
                $collection = $lenco->verifyCollection($reference);
                $collectionStatus = strtolower((string) ($collection['status'] ?? ''));

                if (!in_array($collectionStatus, ['successful', 'settled'], true)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Payment has not been confirmed by Lenco yet.',
                    ], 422);
                }

                $currency = strtoupper((string) ($collection['currency'] ?? 'ZMW'));
                if ($currency !== 'ZMW') {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unsupported payment currency.',
                    ], 422);
                }

                $verifiedTotalZmw = (float) ($collection['amount'] ?? 0);
                if ($verifiedTotalZmw < 1) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Verified payment amount is below the minimum purchase limit.',
                    ], 422);
                }

                if (!empty($sessionData['total_amount']) && $verifiedTotalZmw + 0.01 < (float) $sessionData['total_amount']) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Paid amount does not cover the order total.',
                    ], 422);
                }

                // Also guard against replay via Lenco's internal lencoReference if distinct
                $lencoReference = !empty($collection['lencoReference']) ? (string) $collection['lencoReference'] : null;
                if ($lencoReference && $lencoReference !== $reference && MobileToBitcoin::where('external_id', $lencoReference)->exists()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'This payment reference has already been processed.',
                    ], 409);
                }

                $calculated = $pricing->calculateBuyFromVerifiedTotal($verifiedTotalZmw);
                if ($calculated['amount_sats'] < 1) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Calculated satoshi amount is below minimum withdrawal limit.',
                    ], 422);
                }

                $invoiceCheck = LightningInvoice::assertExactSats(
                    $lightningInvoice,
                    (int) $calculated['amount_sats']
                );
                if (!($invoiceCheck['ok'] ?? false)) {
                    return response()->json([
                        'status' => 'error',
                        'invoice_amount_mismatch' => true,
                        'expected_sats' => (int) $calculated['amount_sats'],
                        'invoice_sats' => $invoiceCheck['invoice_sats'] ?? null,
                        'message' => $invoiceCheck['message']
                            ?? ('Paste the exact Lightning invoice of ' . number_format((int) $calculated['amount_sats']) . ' sats.'),
                    ], 422);
                }

                $customerEmail = $request->input('email')
                    ?? $paymentData['customer']['email']
                    ?? $sessionData['email']
                    ?? 'customer@bitkwik.com';
                $rawPhone = (string) ($request->input('phone')
                    ?? ($collection['mobileMoneyDetails']['phone'] ?? null)
                    ?? ($paymentData['customer']['phone'] ?? null)
                    ?? ($sessionData['phone'] ?? ''));

                $phone = '';
                if ($rawPhone !== '') {
                    try {
                        $phone = ZambianMobileNumber::normalize($rawPhone);
                    } catch (\InvalidArgumentException) {
                        $phone = preg_replace('/[^0-9+]/', '', $rawPhone) ?: '';
                    }
                }

                $withdrawalApiKey = config('services.opennode.api_key_withdrawal');
                $withdrawalCallback = config('services.opennode.withdrawal');
                if (!$withdrawalApiKey || !$withdrawalCallback) {
                    Log::error('OpenNode withdrawal configuration missing');
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Bitcoin withdrawal service is not configured. Please contact support.',
                    ], 500);
                }

                $response = Http::withHeaders([
                    'Authorization' => $withdrawalApiKey,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ])->timeout(30)->post(OpenNodeService::withdrawalUrl('/withdrawals'), [
                    'type' => 'ln',
                    'wallet' => 'btc',
                    'address' => $lightningInvoice,
                    'amount' => (int) $calculated['amount_sats'],
                    'custom_id' => $reference,
                    'auto_confirm' => true,
                    'callback_url' => $withdrawalCallback,
                ]);

                if (!$response->successful()) {
                    Log::error('OpenNode withdrawal failed', [
                        'http_status' => $response->status(),
                        'reference' => $reference,
                        'body' => $response->json() ?? $response->body(),
                    ]);
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unable to send Bitcoin to your Lightning invoice. Please contact support with your payment reference.',
                    ], 502);
                }

                $data = $response->json()['data'] ?? [];
                $checkingId = $data['id'] ?? null;

                if (!$checkingId) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unable to send Bitcoin to your Lightning invoice. Please contact support.',
                    ], 502);
                }

                $withdrawalStatus = strtolower((string) ($data['status'] ?? 'pending'));
                $isConfirmed = in_array($withdrawalStatus, ['confirmed', 'completed', 'success'], true);

                DB::transaction(function () use (
                    $checkingId,
                    $calculated,
                    $phone,
                    $reference,
                    $lightningInvoice,
                    $sessionData,
                    $isConfirmed
                ) {
                    if (MobileToBitcoin::where('external_id', $reference)->lockForUpdate()->exists()) {
                        throw new \RuntimeException('DUPLICATE_REFERENCE');
                    }

                    MobileToBitcoin::create([
                        'user_id' => auth()->check() ? auth()->id() : ($sessionData['user_id'] ?? null),
                        'checking_id' => $checkingId,
                        'external_id' => $reference,
                        'amount_kwacha' => $calculated['amount_kwacha'],
                        'amount_sats' => $calculated['amount_sats'],
                        'amount_btc' => $calculated['amount_btc'],
                        'total_sats' => $calculated['amount_sats'],
                        'phone_number' => $phone,
                        'convenience_fee' => $calculated['conversion_fee'],
                        'network_fee' => $calculated['network_fee'],
                        'lightning_invoice_address' => $lightningInvoice,
                        'lnurl' => null,
                        'qr_code_path' => null,
                        'payment_status' => 'paid',
                        'is_used' => $isConfirmed,
                    ]);
                });

                session()->forget('pending_transaction_data');

                Log::info('Buy Bitcoin Lightning withdrawal created', [
                    'checking_id' => $checkingId,
                    'reference' => $reference,
                    'phone' => LogSanitizer::maskPhone($phone),
                    'amount_sats' => $calculated['amount_sats'],
                    'withdrawal_status' => $withdrawalStatus,
                ]);

                return response()->json([
                    'status' => 'success',
                    'checking_id' => $checkingId,
                    'amount_sats' => $calculated['amount_sats'],
                    'message' => 'Sats sent. Check your wallet.',
                ]);
            } finally {
                $lock->release();
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        } catch (MobileMoneyLookupException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            $isUniqueViolation = ($sqlState === '23000' && in_array($driverCode, [19, 1062], true))
                || str_contains(strtolower($e->getMessage()), 'unique');

            if ($isUniqueViolation) {
                Log::warning('Duplicate payment reference blocked at database level');
                return response()->json([
                    'status' => 'error',
                    'message' => 'This payment reference has already been processed.',
                ], 409);
            }

            Log::error('Database error in completeSubscription', ['message' => $e->getMessage()]);
            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred while processing your payment.',
            ], 500);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'DUPLICATE_REFERENCE') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This payment reference has already been processed.',
                ], 409);
            }

            Log::error('Runtime error in completeSubscription', ['message' => $e->getMessage()]);
            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred while processing your payment.',
            ], 500);
        } catch (\Throwable $e) {
            Log::error('Error in completeSubscription', ['message' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred while processing your payment.',
            ], 500);
        }
    }
}
