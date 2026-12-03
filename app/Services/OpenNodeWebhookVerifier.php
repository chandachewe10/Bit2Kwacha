<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * Verifies OpenNode webhook authenticity via HMAC-SHA256.
 *
 * OpenNode signs charge and withdrawal webhooks by computing:
 *   hashed_order = hash_hmac('sha256', $entityId, $apiKey)
 *
 * - Charge callbacks use OPENNODE_API_KEY (config('services.opennode.api_key')).
 * - Withdrawal callbacks use OPENNODE_WITHDRAWAL_API_KEY (config('services.opennode.api_key_withdrawal')).
 *
 * Verification never bypasses empty/missing secrets and compares signatures in constant time via hash_equals().
 */
class OpenNodeWebhookVerifier
{
    public function verifyCharge(Request $request): bool
    {
        return $this->verify($request, (string) config('services.opennode.api_key'));
    }

    public function verifyWithdrawal(Request $request): bool
    {
        return $this->verify($request, (string) config('services.opennode.api_key_withdrawal'));
    }

    public function verify(Request $request, string $secret): bool
    {
        if ($secret === '') {
            return false;
        }

        $id = $request->input('id');
        $hashedOrder = $request->input('hashed_order');

        if (!is_string($id) || trim($id) === '' || !is_string($hashedOrder) || trim($hashedOrder) === '') {
            return false;
        }

        $provided = strtolower(trim($hashedOrder));
        if (!preg_match('/^[a-f0-9]{64}$/', $provided)) {
            return false;
        }

        $expected = hash_hmac('sha256', $id, $secret);

        return hash_equals($expected, $provided);
    }
}
