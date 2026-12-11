<?php

namespace App\Http\Controllers\Lenco;

use App\Http\Controllers\Controller;
use App\Models\MobileToBitcoin;
use App\Services\OpenNodeWebhookVerifier;
use App\Services\WebhookIpBanService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ConfirmMobileToBitcoinController extends Controller
{
    public function confirmMobileToBitcoinPayments(
        Request $request,
        OpenNodeWebhookVerifier $verifier,
        WebhookIpBanService $ipBans
    ) {
        if (!$verifier->verifyWithdrawal($request)) {
            Log::warning('Rejected OpenNode withdrawal webhook due to invalid signature', [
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
            $status = strtolower((string) ($data['status'] ?? ''));

            if ($checkingId === '') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Missing checking_id',
                ], 400);
            }

            $lnurlWithdrawalId = null;
            if (isset($data['lnurl_withdrawal']) && is_string($data['lnurl_withdrawal'])) {
                $lnurlWithdrawal = json_decode($data['lnurl_withdrawal'], true);
                if (is_array($lnurlWithdrawal) && !empty($lnurlWithdrawal['id'])) {
                    $lnurlWithdrawalId = (string) $lnurlWithdrawal['id'];
                }
            }

            Log::info('Verified OpenNode withdrawal webhook received', [
                'checking_id' => $checkingId,
                'status' => $status,
            ]);

            $outcome = DB::transaction(function () use ($checkingId, $lnurlWithdrawalId, $status) {
                $payment = MobileToBitcoin::where('checking_id', $checkingId)
                    ->lockForUpdate()
                    ->first();

                if (!$payment && $lnurlWithdrawalId) {
                    $payment = MobileToBitcoin::where('checking_id', $lnurlWithdrawalId)
                        ->lockForUpdate()
                        ->first();
                }

                if (!$payment) {
                    return ['state' => 'not_found'];
                }

                // Monotonic idempotency: never revert an already-confirmed withdrawal
                if ($payment->is_used) {
                    return ['state' => 'already_processed', 'payment' => $payment];
                }

                if ($status === 'confirmed') {
                    $payment->update([
                        'is_used' => true,
                    ]);
                } elseif (in_array($status, ['error', 'failed'], true)) {
                    $payment->update([
                        'is_used' => false,
                    ]);
                    Log::warning('OpenNode withdrawal reported error/failure', [
                        'payment_id' => $payment->id,
                        'status' => $status,
                    ]);
                }

                return ['state' => 'updated', 'payment' => $payment];
            });

            if ($outcome['state'] === 'not_found') {
                Log::warning('Withdrawal webhook with unknown checking_id', [
                    'checking_id' => $checkingId,
                ]);

                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid checking_id',
                ], 400);
            }

            if ($outcome['state'] === 'already_processed') {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Withdrawal already confirmed',
                ]);
            }

            $fresh = $outcome['payment']->fresh();

            return response()->json([
                'status' => 'success',
                'checking_id' => $fresh->checking_id,
                'payment_status' => $fresh->payment_status,
                'is_used' => (bool) $fresh->is_used,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error confirming mobile-to-bitcoin withdrawal', [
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
