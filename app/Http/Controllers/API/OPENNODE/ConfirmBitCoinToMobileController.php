<?php

namespace App\Http\Controllers\API\OPENNODE;

use App\Http\Controllers\Controller;
use App\Models\BitCoinToMobileMoney;
use App\Services\OpenNodeWebhookVerifier;
use App\Services\WebhookIpBanService;
use App\Services\ZambianMobileNumber;
use App\Support\LogSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ConfirmBitCoinToMobileController extends Controller
{
    public function confirmBitCoinToMobileMoneyPayments(
        Request $request,
        OpenNodeWebhookVerifier $verifier,
        WebhookIpBanService $ipBans
    ) {
        if (!$verifier->verifyCharge($request)) {
            Log::warning('Rejected OpenNode mobile-money webhook due to invalid signature', [
                'checking_id' => $request->input('id'),
                'ip' => $request->ip(),
            ]);
            $ipBans->banRequest($request);

            return response()->json([
                'status' => 'error',
                'message' => 'Invalid webhook signature',
            ], 401);
        }

        try {
            $data = $request->all();
            $checkingId = (string) ($data['id'] ?? '');
            $status = (string) ($data['status'] ?? '');

            Log::info('Verified OpenNode mobile-money webhook received', [
                'checking_id' => $checkingId,
                'status' => $status,
            ]);

            if ($checkingId === '') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Missing checking_id',
                ], 400);
            }

            $isPaid = ($status === 'paid');

            $outcome = DB::transaction(function () use ($checkingId, $isPaid, $status) {
                $payment = BitCoinToMobileMoney::where('checking_id', $checkingId)
                    ->lockForUpdate()
                    ->first();

                if (!$payment) {
                    return ['state' => 'not_found'];
                }

                if ($payment->payment_status === 'paid') {
                    return ['state' => 'already_processed', 'payment' => $payment];
                }

                if (!$isPaid) {
                    if ($status === 'expired' || $status === 'underpaid') {
                        $payment->update(['payment_status' => $status]);
                    }

                    return ['state' => 'not_paid', 'payment' => $payment];
                }

                $payoutReference = 'b2k-mobile-' . $payment->id;

                $payment->update([
                    'payment_status' => 'paid',
                    'payout_status' => 'processing',
                    'paid_at' => now(),
                    'transaction_id' => $payment->transaction_id ?: $payoutReference,
                ]);

                return [
                    'state' => 'ready_for_payout',
                    'payment' => $payment,
                    'reference' => $payoutReference,
                ];
            });

            if ($outcome['state'] === 'not_found') {
                Log::warning('OpenNode mobile-money webhook with unknown checking_id', [
                    'checking_id' => $checkingId,
                ]);

                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid checking_id',
                ], 400);
            }

            if ($outcome['state'] === 'already_processed') {
                Log::info('Payment already processed, ignoring duplicate webhook', [
                    'checking_id' => $checkingId,
                ]);

                return response()->json([
                    'status' => 'success',
                    'message' => 'Payment already processed',
                ]);
            }

            /** @var BitCoinToMobileMoney $payment */
            $payment = $outcome['payment'];

            if ($outcome['state'] === 'ready_for_payout') {
                try {
                    $normalizedPhone = ZambianMobileNumber::normalize($payment->mobile_number);
                    $operator = ZambianMobileNumber::operator($normalizedPhone);
                } catch (\InvalidArgumentException $e) {
                    $payment->update(['payout_status' => 'failed']);
                    Log::error('Invalid recipient phone/operator during payout', [
                        'payment_id' => $payment->id,
                        'phone' => LogSanitizer::maskPhone($payment->mobile_number),
                        'error' => $e->getMessage(),
                    ]);

                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unsupported recipient mobile number.',
                    ], 422);
                }

                $token = config('services.lenco.token');
                $baseUri = rtrim((string) config('services.lenco.base_uri'), '/');
                $walletUuid = config('services.lenco.wallet_uuid');

                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $token,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])->timeout(15)->post($baseUri . '/transfers/mobile-money', [
                    'accountId' => $walletUuid,
                    'amount' => $payment->amount_kwacha,
                    'narration' => 'BitCoin Transfer to Mobile Money',
                    'reference' => $outcome['reference'],
                    'transferRecipientId' => '',
                    'phone' => $normalizedPhone,
                    'operator' => $operator,
                    'country' => 'zm',
                ]);

                if ($response->successful()) {
                    $transferData = $response->json()['data'] ?? [];
                    $payment->update([
                        'payout_status' => 'sent',
                        'transaction_id' => $transferData['lencoReference'] ?? $outcome['reference'],
                    ]);

                    Log::info('Lenco mobile-money payout initiated', [
                        'payment_id' => $payment->id,
                        'operator' => $operator,
                        'phone' => LogSanitizer::maskPhone($normalizedPhone),
                        'reference' => $outcome['reference'],
                    ]);
                } else {
                    $payment->update(['payout_status' => 'failed']);

                    Log::error('Lenco mobile-money payout failed', [
                        'payment_id' => $payment->id,
                        'operator' => $operator,
                        'http_status' => $response->status(),
                        'reference' => $outcome['reference'],
                    ]);
                }
            }

            return response()->json([
                'status' => 'success',
                'checking_id' => $checkingId,
                'payment_status' => $payment->fresh()->payment_status,
                'payout_status' => $payment->fresh()->payout_status,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error confirming BitCoin to Mobile payment', [
                'checking_id' => $request->input('id'),
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to process webhook.',
            ], 500);
        }
    }
}
