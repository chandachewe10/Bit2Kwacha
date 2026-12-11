<?php

namespace App\Http\Controllers\API\OPENNODE;

use App\Http\Controllers\Controller;
use App\Models\BitCoinToBankAccount;
use App\Services\OpenNodeWebhookVerifier;
use App\Services\WebhookIpBanService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ConfirmBitCoinToBankController extends Controller
{
    public function confirmBitCoinToBankPayments(
        Request $request,
        OpenNodeWebhookVerifier $verifier,
        WebhookIpBanService $ipBans
    ) {
        if (!$verifier->verifyCharge($request)) {
            Log::warning('Rejected OpenNode bank webhook due to invalid signature', [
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

            Log::info('Verified OpenNode bank webhook received', [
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
                $payment = BitCoinToBankAccount::where('checking_id', $checkingId)
                    ->lockForUpdate()
                    ->first();

                if (!$payment) {
                    return ['state' => 'not_found'];
                }

                if ($payment->payment_status === 'paid' && $payment->paid_at !== null) {
                    return ['state' => 'already_processed', 'payment' => $payment];
                }

                if (!$isPaid) {
                    if ($status === 'expired' || $status === 'underpaid') {
                        $payment->update(['payment_status' => $status]);
                    }

                    return ['state' => 'not_paid', 'payment' => $payment];
                }

                $payoutReference = 'b2k-bank-' . $payment->id;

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
                Log::warning('OpenNode bank webhook with unknown checking_id', [
                    'checking_id' => $checkingId,
                ]);

                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid checking_id',
                ], 400);
            }

            if ($outcome['state'] === 'already_processed') {
                Log::info('Bank webhook already processed', ['checking_id' => $checkingId]);
                return response()->json(['status' => 'success', 'message' => 'already_processed'], 200);
            }

            /** @var BitCoinToBankAccount $payment */
            $payment = $outcome['payment'];

            if ($outcome['state'] === 'ready_for_payout') {
                try {
                    $token = config('services.lenco.token');
                    $baseUri = rtrim((string) config('services.lenco.base_uri'), '/');

                    $response = Http::withHeaders([
                        'Authorization' => 'Bearer ' . $token,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ])->timeout(15)->post($baseUri . '/transfers/bank-account', [
                        'accountId' => config('services.lenco.wallet_uuid'),
                        'amount' => $payment->amount_kwacha,
                        'narration' => 'BitCoin Transfer to Bank',
                        'reference' => $outcome['reference'],
                        'transferRecipientId' => null,
                        'accountNumber' => $payment->account_number,
                        'bankId' => $payment->bank_name,
                        'country' => 'zm',
                    ]);

                    if ($response->successful()) {
                        $transferData = $response->json()['data'] ?? [];
                        $payment->update([
                            'payout_status' => 'sent',
                            'transaction_id' => $transferData['lencoReference'] ?? $outcome['reference'],
                        ]);

                        Log::info('Lenco Bank Transfer Successful', [
                            'payment_id' => $payment->id,
                            'reference' => $outcome['reference'],
                        ]);
                    } else {
                        $payment->update(['payout_status' => 'failed']);

                        Log::error('Lenco Bank Transfer Failed', [
                            'payment_id' => $payment->id,
                            'http_status' => $response->status(),
                            'reference' => $outcome['reference'],
                        ]);
                    }
                } catch (\Throwable $txError) {
                    $payment->update(['payout_status' => 'failed']);

                    Log::error('Exception during Lenco Bank Transfer', [
                        'payment_id' => $payment->id,
                        'error' => $txError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'status' => 'success',
                'checking_id' => $checkingId,
                'payment_status' => $payment->fresh()->payment_status,
                'payout_status' => $payment->fresh()->payout_status,
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Error confirming BitCoin to Bank payment', [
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
