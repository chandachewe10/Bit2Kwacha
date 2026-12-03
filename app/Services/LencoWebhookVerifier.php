<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Verifies Lenco webhook authenticity via X-Lenco-Signature (HMAC-SHA512).
 *
 * Per Lenco API v2 documentation:
 *   webhook_hash_key = hash('sha256', LENCO_API_TOKEN)  (or configured LENCO_WEBHOOK_HASH_KEY)
 *   expected         = hash_hmac('sha512', $rawRequestBody, $webhook_hash_key)
 *
 * Verification operates strictly on the raw HTTP request body ($request->getContent()),
 * rejects missing secrets or headers, and uses hash_equals() for constant-time comparison.
 */
class LencoWebhookVerifier
{
    public const MAX_EVENT_AGE_SECONDS = 86400; // 24 hours (Lenco retries failed webhooks for 24h)

    public function resolveWebhookHashKey(): string
    {
        $explicitKey = trim((string) config('services.lenco.webhook_hash_key', ''));
        if ($explicitKey !== '') {
            return $explicitKey;
        }

        $token = trim((string) config('services.lenco.token', ''));
        if ($token === '') {
            return '';
        }

        return hash('sha256', $token);
    }

    public function verify(Request $request): bool
    {
        $hashKey = $this->resolveWebhookHashKey();
        if ($hashKey === '') {
            return false;
        }

        $signature = $request->header('X-Lenco-Signature');
        if (!is_string($signature) || trim($signature) === '') {
            return false;
        }

        $provided = strtolower(trim($signature));
        if (!preg_match('/^[a-f0-9]{128}$/', $provided)) {
            return false;
        }

        $rawBody = $request->getContent();
        if ($rawBody === '') {
            return false;
        }

        $expected = hash_hmac('sha512', $rawBody, $hashKey);

        return hash_equals($expected, $provided);
    }

    /**
     * Validate optional event timestamp against replay window (24h retry window + 5m clock skew).
     */
    public function isTimestampFresh(array $payload): bool
    {
        $data = $payload['data'] ?? [];
        if (!is_array($data)) {
            return false;
        }

        $timestamp = $data['completedAt'] ?? $data['datetime'] ?? $data['initiatedAt'] ?? null;
        if (!is_string($timestamp) || trim($timestamp) === '') {
            return true;
        }

        try {
            $eventTime = CarbonImmutable::parse($timestamp);
        } catch (\Throwable) {
            return false;
        }

        $now = CarbonImmutable::now();

        if ($eventTime->greaterThan($now->addMinutes(5))) {
            return false;
        }

        if ($eventTime->lessThan($now->subSeconds(self::MAX_EVENT_AGE_SECONDS))) {
            return false;
        }

        return true;
    }
}
