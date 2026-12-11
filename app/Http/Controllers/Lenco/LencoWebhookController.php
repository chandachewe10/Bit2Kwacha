<?php

namespace App\Http\Controllers\Lenco;

use App\Http\Controllers\Controller;
use App\Models\BitCoinToBankAccount;
use App\Models\BitCoinToMobileMoney;
use App\Services\LencoWebhookVerifier;
use App\Services\WebhookIpBanService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LencoWebhookController extends Controller
{
    public function handle(Request $request, LencoWebhookVerifier $verifier, WebhookIpBanService $ipBans)
    {
        if (!$verifier->verify($request)) {
            Log::warning('Rejected Lenco webhook due to invalid signature', [
                'ip' => $request->ip(),
            ]);
            $ipBans->banRequest($request);

            return response()->json([
                'status' => 'error',
                'message' => 'Invalid webhook signature',
            ], 401);
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid webhook payload',
            ], 400);
        }

        if (!$verifier->isTimestampFresh($payload)) {
            Log::warning('Rejected stale or future Lenco webhook', [
                'event' => $payload['event'] ?? null,
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Webhook timestamp outside allowed window',
            ], 400);
        }

        $event = (string) ($payload['event'] ?? '');
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $reference = (string) ($data['reference'] ?? '');
        $lencoReference = (string) ($data['lencoReference'] ?? '');

        Log::info('Verified Lenco webhook received', [
            'event' => $event,
            'reference' => $reference,
            'lenco_reference' => $lencoReference,
            'status' => $data['status'] ?? null,
        ]);

        if (in_array($event, ['transfer.successful', 'transfer.failed'], true)) {
            $newPayoutStatus = $event === 'transfer.successful' ? 'sent' : 'failed';
            $lookupRefs = array_values(array_filter([$reference, $lencoReference]));

            if (!empty($lookupRefs)) {
                DB::transaction(function () use ($lookupRefs, $newPayoutStatus, $lencoReference, $reference) {
                    $mobilePayout = BitCoinToMobileMoney::whereIn('transaction_id', $lookupRefs)
                        ->lockForUpdate()
                        ->first();

                    if (!$mobilePayout && str_starts_with($reference, 'b2k-mobile-')) {
                        $id = (int) str_replace('b2k-mobile-', '', $reference);
                        if ($id > 0) {
                            $mobilePayout = BitCoinToMobileMoney::where('id', $id)->lockForUpdate()->first();
                        }
                    }

                    if ($mobilePayout && $mobilePayout->payout_status !== 'sent') {
                        $mobilePayout->update([
                            'payout_status' => $newPayoutStatus,
                            'transaction_id' => $lencoReference ?: $mobilePayout->transaction_id,
                        ]);
                    }

                    $bankPayout = BitCoinToBankAccount::whereIn('transaction_id', $lookupRefs)
                        ->lockForUpdate()
                        ->first();

                    if (!$bankPayout && str_starts_with($reference, 'b2k-bank-')) {
                        $id = (int) str_replace('b2k-bank-', '', $reference);
                        if ($id > 0) {
                            $bankPayout = BitCoinToBankAccount::where('id', $id)->lockForUpdate()->first();
                        }
                    }

                    if ($bankPayout && $bankPayout->payout_status !== 'sent') {
                        $bankPayout->update([
                            'payout_status' => $newPayoutStatus,
                            'transaction_id' => $lencoReference ?: $bankPayout->transaction_id,
                        ]);
                    }
                });
            }
        }

        return response()->json(['status' => 'success'], 200);
    }
}
