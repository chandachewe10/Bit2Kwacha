<?php

namespace App\Http\Controllers\API\OPENNODE;

use App\Http\Controllers\Controller;
use App\Models\AirtimePurchase;
use App\Services\AfricasTalkingService;
use App\Services\OpenNodeWebhookVerifier;
use App\Services\WebhookIpBanService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ConfirmBitCoinToAirtimeController extends Controller
{
    public function confirmBitCoinToAirtimePayments(
        Request $request,
        AfricasTalkingService $africasTalking,
        OpenNodeWebhookVerifier $verifier,
        WebhookIpBanService $ipBans
    ) {
        if (!$verifier->verifyCharge($request)) {
            Log::warning('Rejected OpenNode airtime webhook due to invalid signature', [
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

            Log::info('Verified OpenNode airtime webhook received', [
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
                $payment = AirtimePurchase::where('checking_id', $checkingId)
                    ->lockForUpdate()
                    ->first();

                if (!$payment) {
                    return ['state' => 'not_found'];
                }

                if ($payment->payment_status === 'paid' && in_array($payment->airtime_status, ['processing', 'sent'], true)) {
                    return ['state' => 'already_processed', 'payment' => $payment];
                }

                if (!$isPaid) {
                    if ($payment->payment_status !== 'paid' && in_array($status, ['expired', 'underpaid'], true)) {
                        $payment->update(['payment_status' => $status]);
                    }

                    return ['state' => 'not_paid', 'payment' => $payment];
                }

                $payment->update([
                    'payment_status' => 'paid',
                    'paid_at' => $payment->paid_at ?: now(),
                    'airtime_status' => 'processing',
                ]);

                return ['state' => 'ready_to_send', 'payment' => $payment];
            });

            if ($outcome['state'] === 'not_found') {
                if (!$isPaid) {
                    Log::info('Airtime webhook for unknown charge (non-paid), ignoring', [
                        'checking_id' => $checkingId,
                        'status' => $status,
                    ]);

                    return response()->json([
                        'status' => 'success',
                        'message' => 'No matching purchase; non-paid status ignored',
                    ]);
                }

                Log::error('Paid airtime webhook with no matching purchase', [
                    'checking_id' => $checkingId,
                ]);

                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid checking_id',
                ], 400);
            }

            if ($outcome['state'] === 'already_processed') {
                Log::info('Airtime payment already processed, ignoring duplicate webhook', [
                    'checking_id' => $checkingId,
                ]);

                return response()->json([
                    'status' => 'success',
                    'message' => 'Payment already processed',
                ]);
            }

            /** @var AirtimePurchase $payment */
            $payment = $outcome['payment'];

            if ($outcome['state'] === 'ready_to_send') {
                $idempotencyKey = 'airtime-' . $payment->id . '-' . $payment->checking_id;

                $currency = strtoupper((string) ($payment->currency ?: 'ZMW'));

                $result = $africasTalking->sendAirtime(
                    $payment->mobile_number,
                    (float) $payment->amount_kwacha,
                    $idempotencyKey,
                    $currency
                );

                $responseData = $result['data'] ?? [];
                $recipientResponse = $responseData['responses'][0] ?? [];

                $payment->update([
                    'airtime_status' => $result['success'] ? 'sent' : 'failed',
                    'airtime_request_id' => $recipientResponse['requestId'] ?? null,
                    'airtime_response' => $responseData ?: ['error' => $result['message'] ?? 'Unknown error'],
                ]);

                if (!$result['success']) {
                    Log::error('Airtime delivery failed after payment', [
                        'payment_id' => $payment->id,
                        'message' => $result['message'] ?? null,
                    ]);
                }
            }

            $fresh = $payment->fresh();

            return response()->json([
                'status' => 'success',
                'checking_id' => $checkingId,
                'payment_status' => $fresh->payment_status,
                'airtime_status' => $fresh->airtime_status,
            ]);
        } catch (\Throwable $e) {
            Log::error('Airtime webhook error', [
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
