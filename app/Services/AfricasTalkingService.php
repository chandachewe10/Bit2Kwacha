<?php

namespace App\Services;

use App\Support\LogSanitizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AfricasTalkingService
{
    public function formatPhoneNumber(string $phone, string $currency = 'ZMW'): string
    {
        $currency = strtoupper($currency);

        if ($currency === 'MWK') {
            return MalawianMobileNumber::toE164($phone);
        }

        if ($currency === 'ZMW') {
            try {
                return ZambianMobileNumber::toE164($phone);
            } catch (\InvalidArgumentException) {
                // Fall through to legacy formatting for already-normalized numbers.
            }
        }

        $digits = preg_replace('/\D/', '', $phone);

        if (str_starts_with($digits, '260') || str_starts_with($digits, '265')) {
            return '+' . $digits;
        }

        if (str_starts_with($digits, '0')) {
            $countryCode = $currency === 'MWK' ? '265' : '260';
            return '+' . $countryCode . substr($digits, 1);
        }

        if (strlen($digits) === 9) {
            $countryCode = $currency === 'MWK' ? '265' : '260';
            return '+' . $countryCode . $digits;
        }

        return '+' . $digits;
    }

    /**
     * Fetch the Africa's Talking account balance (read-only).
     *
     * Expected AT response shape:
     * {"UserData":{"balance":"ZMW 0.9350"}}
     *
     * @return array{
     *   success: bool,
     *   available_balance?: float,
     *   currency?: string,
     *   raw_balance?: string,
     *   message?: string
     * }
     */
    public function getAccountBalance(): array
    {
        $apiKey = config('services.africastalking.api_key');
        $username = config('services.africastalking.username');
        $baseUri = config('services.africastalking.base_uri');

        if (!$apiKey || !$username || !$baseUri) {
            Log::error('Africa\'s Talking configuration missing for balance check');
            return [
                'success' => false,
                'message' => 'Airtime balance check is not configured.',
            ];
        }

        try {
            $response = Http::withHeaders([
                'apiKey' => $apiKey,
                'Accept' => 'application/json',
            ])->timeout(12)->get(rtrim((string) $baseUri, '/') . '/user', [
                'username' => $username,
            ]);

            if (!$response->successful()) {
                Log::error('Africa\'s Talking user balance API error', [
                    'http_status' => $response->status(),
                ]);

                return [
                    'success' => false,
                    'message' => 'Unable to verify airtime stock right now. Please try again later.',
                ];
            }

            $payload = $response->json();
            $rawBalance = is_array($payload)
                ? (string) data_get($payload, 'UserData.balance', '')
                : '';

            $parsed = $this->parseBalanceString($rawBalance);
            if ($parsed === null) {
                Log::error('Africa\'s Talking balance response could not be parsed', [
                    'raw_balance' => $rawBalance !== '' ? '[present]' : '[empty]',
                ]);

                return [
                    'success' => false,
                    'message' => 'Unable to verify airtime stock right now. Please try again later.',
                ];
            }

            return [
                'success' => true,
                'available_balance' => $parsed['amount'],
                'currency' => $parsed['currency'],
                'raw_balance' => $rawBalance,
            ];
        } catch (\Throwable $e) {
            Log::error('Africa\'s Talking balance check exception', [
                'error' => class_basename($e),
            ]);

            return [
                'success' => false,
                'message' => 'Unable to verify airtime stock right now. Please try again later.',
            ];
        }
    }

    /**
     * @return array{currency: string, amount: float}|null
     */
    public function parseBalanceString(string $rawBalance): ?array
    {
        $rawBalance = trim($rawBalance);
        if ($rawBalance === '') {
            return null;
        }

        if (preg_match('/^([A-Z]{3})\s*([0-9]+(?:\.[0-9]+)?)$/i', $rawBalance, $matches)) {
            return [
                'currency' => strtoupper($matches[1]),
                'amount' => round((float) $matches[2], 4),
            ];
        }

        if (preg_match('/([0-9]+(?:\.[0-9]+)?)/', $rawBalance, $matches)) {
            return [
                'currency' => 'ZMW',
                'amount' => round((float) $matches[1], 4),
            ];
        }

        return null;
    }

    /**
     * Send airtime via Africa's Talking API.
     *
     * Amount format per AT docs: "(3-digit Currency Code)(space)(Decimal Value)" e.g. "MWK 500.00"
     *
     * @return array{success: bool, data?: array, message?: string}
     */
    public function sendAirtime(
        string $phoneNumber,
        float $amountFiat,
        string $idempotencyKey,
        string $currency = 'ZMW'
    ): array {
        $apiKey = config('services.africastalking.api_key');
        $username = config('services.africastalking.username');
        $baseUri = config('services.africastalking.base_uri');

        if (!$apiKey || !$username || !$baseUri) {
            Log::error('Africa\'s Talking configuration missing');
            return [
                'success' => false,
                'message' => 'Airtime service not configured.',
            ];
        }

        $currency = strtoupper($currency);
        if (!in_array($currency, ['ZMW', 'MWK'], true)) {
            return [
                'success' => false,
                'message' => 'Unsupported airtime currency.',
            ];
        }

        $formattedPhone = $this->formatPhoneNumber($phoneNumber, $currency);
        $amount = sprintf('%s %.2f', $currency, $amountFiat);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'accept' => 'application/json',
                'Idempotency-Key' => $idempotencyKey,
                'apiKey' => $apiKey,
            ])->post(rtrim($baseUri, '/') . '/airtime/send', [
                'username' => $username,
                'recipients' => [
                    [
                        'phoneNumber' => $formattedPhone,
                        'amount' => $amount,
                    ],
                ],
                'maxNumRetry' => 2,
            ]);

            $data = $response->json();

            if (!$response->successful()) {
                Log::error('Africa\'s Talking airtime API error', [
                    'status' => $response->status(),
                    'idempotency_key' => $idempotencyKey,
                ]);

                return [
                    'success' => false,
                    'message' => $data['errorMessage'] ?? 'Failed to send airtime.',
                    'data' => $data,
                ];
            }

            $recipientResponse = $data['responses'][0] ?? null;
            $errorMessage = $recipientResponse['errorMessage'] ?? $data['errorMessage'] ?? 'None';
            $status = $recipientResponse['status'] ?? null;

            if ($errorMessage !== 'None' || ($status && strtolower($status) !== 'sent')) {
                Log::error('Africa\'s Talking airtime delivery failed', [
                    'idempotency_key' => $idempotencyKey,
                    'phone' => LogSanitizer::maskPhone($formattedPhone),
                    'status' => $status,
                ]);

                return [
                    'success' => false,
                    'message' => $errorMessage !== 'None' ? $errorMessage : 'Airtime delivery failed.',
                    'data' => $data,
                ];
            }

            Log::info('Africa\'s Talking airtime sent successfully', [
                'idempotency_key' => $idempotencyKey,
                'phone' => LogSanitizer::maskPhone($formattedPhone),
                'request_id' => $recipientResponse['requestId'] ?? null,
            ]);

            return [
                'success' => true,
                'data' => $data,
            ];
        } catch (\Throwable $e) {
            Log::error('Africa\'s Talking airtime exception: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }
}
