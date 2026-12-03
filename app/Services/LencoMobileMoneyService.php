<?php

namespace App\Services;

use App\Exceptions\MobileMoneyLookupException;
use App\Support\LogSanitizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

class LencoMobileMoneyService
{
    public const UNREGISTERED_MESSAGE = 'Number not registered for mobile money.';

    /**
     * Resolve the account holder name for a Zambian mobile-money number via Lenco API v2.
     */
    public function resolve(string $phone, ?string $operator = null): array
    {
        $phone = ZambianMobileNumber::normalize($phone);

        if ($operator !== null && trim($operator) !== '') {
            $operator = strtolower(trim($operator));
            if (!in_array($operator, ZambianMobileNumber::SUPPORTED_OPERATORS, true)) {
                throw new InvalidArgumentException('Choose a supported Zambian mobile-money operator.');
            }
            $expectedOperator = ZambianMobileNumber::operator($phone);
            if ($operator !== $expectedOperator) {
                throw new InvalidArgumentException("Phone number does not match the selected {$operator} network.");
            }
        } else {
            $operator = ZambianMobileNumber::operator($phone);
        }

        $token = config('services.lenco.token');
        $baseUri = rtrim((string) config('services.lenco.base_uri'), '/');

        if (!$token || !$baseUri) {
            throw new MobileMoneyLookupException(
                'Mobile-money name lookup is temporarily unavailable. Please contact support.',
                503
            );
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withToken($token)
                ->timeout(12)
                ->post($baseUri . '/resolve/mobile-money', [
                    'phone' => $phone,
                    'operator' => $operator,
                    'country' => 'zm',
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('Lenco mobile-money lookup connection failed', [
                'operator' => $operator,
                'phone' => LogSanitizer::maskPhone($phone),
                'error' => $exception->getMessage(),
            ]);

            throw new MobileMoneyLookupException(
                'We could not verify this mobile-money number right now. Please try again.',
                502,
                $exception
            );
        }

        $payload = $response->json();
        $apiMessage = is_array($payload)
            ? trim((string) ($payload['message'] ?? ''))
            : '';

        $statusCode = $response->status();

        if ($statusCode === 401 || $statusCode === 403 || $statusCode === 429 || $statusCode >= 500) {
            Log::error('Lenco mobile-money lookup provider error', [
                'http_status' => $statusCode,
                'operator' => $operator,
                'phone' => LogSanitizer::maskPhone($phone),
            ]);

            throw new MobileMoneyLookupException(
                'We could not verify this mobile-money number right now. Please try again.',
                502
            );
        }

        $isUnregisteredMessage = (bool) preg_match(
            '/not\s+found|not\s+registered|no\s+account|unable\s+to\s+resolve|does\s+not\s+exist/i',
            $apiMessage
        );

        if ($statusCode === 404 || ($statusCode === 400 && ($isUnregisteredMessage || (is_array($payload) && ($payload['status'] ?? null) === false && $apiMessage === '')))) {
            throw new RuntimeException(self::UNREGISTERED_MESSAGE);
        }

        if (!$response->successful()) {
            Log::warning('Lenco mobile-money lookup unsuccessful', [
                'http_status' => $statusCode,
                'operator' => $operator,
                'phone' => LogSanitizer::maskPhone($phone),
                'message' => $apiMessage,
            ]);

            if ($isUnregisteredMessage) {
                throw new RuntimeException(self::UNREGISTERED_MESSAGE);
            }

            throw new MobileMoneyLookupException(
                'We could not verify this mobile-money number right now. Please try again.',
                502
            );
        }

        if (!is_array($payload) || !($payload['status'] ?? false)) {
            if ($isUnregisteredMessage || $apiMessage === '') {
                throw new RuntimeException(self::UNREGISTERED_MESSAGE);
            }

            throw new MobileMoneyLookupException(
                'We could not verify this mobile-money number right now. Please try again.',
                502
            );
        }

        $details = $payload['data'] ?? [];
        $name = is_array($details)
            ? (
                $details['accountName']
                ?? $details['name']
                ?? $details['account_name']
                ?? $details['customerName']
                ?? null
            )
            : null;

        if (!is_string($name) || trim($name) === '') {
            throw new RuntimeException(self::UNREGISTERED_MESSAGE);
        }

        $resolvedOperator = is_array($details) && !empty($details['operator'])
            ? strtolower((string) $details['operator'])
            : $operator;

        return [
            'phone' => $phone,
            'operator' => $resolvedOperator,
            'account_name' => trim($name),
        ];
    }

    /**
     * Verify a Lenco collection status server-side before issuing Bitcoin.
     */
    public function verifyCollection(string $reference): array
    {
        $reference = trim($reference);
        if ($reference === '' || !preg_match('/^[A-Za-z0-9_-]{4,120}$/', $reference)) {
            throw new InvalidArgumentException('Invalid payment reference.');
        }

        $token = config('services.lenco.token');
        $baseUri = rtrim((string) config('services.lenco.base_uri'), '/');

        if (!$token || !$baseUri) {
            throw new MobileMoneyLookupException(
                'Payment verification is temporarily unavailable. Please contact support.',
                503
            );
        }

        try {
            $response = Http::acceptJson()
                ->withToken($token)
                ->timeout(15)
                ->get($baseUri . '/collections/status/' . urlencode($reference));
        } catch (ConnectionException $exception) {
            Log::error('Lenco collection verification connection failed', [
                'reference' => $reference,
                'error' => $exception->getMessage(),
            ]);

            throw new MobileMoneyLookupException(
                'Unable to verify payment with provider. Please try again shortly.',
                502,
                $exception
            );
        }

        if (!$response->successful()) {
            Log::warning('Lenco collection verification failed', [
                'reference' => $reference,
                'http_status' => $response->status(),
            ]);

            throw new MobileMoneyLookupException(
                'Payment could not be verified with Lenco.',
                $response->status() === 404 ? 422 : 502
            );
        }

        $payload = $response->json();
        if (!is_array($payload) || !($payload['status'] ?? false) || !is_array($payload['data'] ?? null)) {
            throw new MobileMoneyLookupException('Payment verification returned an invalid response.', 422);
        }

        return $payload['data'];
    }
}
