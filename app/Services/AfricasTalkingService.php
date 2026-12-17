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
     * Resolve the Africa's Talking app credentials for a fiat currency / country.
     * Zambia (ZMW) and Malawi (MWK) each use a separate AT application.
     *
     * @return array{username: string, api_key: string, base_uri: string, country: string}|null
     */
    public function credentialsFor(string $currency = 'ZMW'): ?array
    {
        $currency = strtoupper($currency);
        $country = match ($currency) {
            'MWK' => 'malawi',
            default => 'zambia',
        };

        $config = config('services.africastalking.' . $country);
        if (!is_array($config)) {
            $config = [
                'username' => config('services.africastalking.username'),
                'api_key' => config('services.africastalking.api_key'),
                'base_uri' => config('services.africastalking.base_uri'),
            ];
        }

        $username = trim((string) ($config['username'] ?? ''));
        $apiKey = trim((string) ($config['api_key'] ?? ''));
        $baseUri = trim((string) ($config['base_uri'] ?? ''));

        if ($username === '' || $apiKey === '' || $baseUri === '') {
            return null;
        }

        return [
            'username' => $username,
            'api_key' => $apiKey,
            'base_uri' => $baseUri,
            'country' => $country,
        ];
    }

    /**
     * Fetch the Africa's Talking account balance (read-only) for a country app.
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
    public function getAccountBalance(string $currency = 'ZMW'): array
    {
        $credentials = $this->credentialsFor($currency);
        if ($credentials === null) {
            Log::error('Africa\'s Talking configuration missing for balance check', [
                'currency' => strtoupper($currency),
            ]);
            return [
                'success' => false,
                'message' => 'Airtime balance check is not configured.',
            ];
        }

        $requestedCurrency = strtoupper($currency);

        try {
            $url = rtrim($credentials['base_uri'], '/') . '/user';

            Log::info('Africa\'s Talking balance request', [
                'requested_currency' => $requestedCurrency,
                'country' => $credentials['country'],
                'username' => $credentials['username'],
                'url' => $url,
            ]);

            $response = Http::withHeaders([
                'apiKey' => $credentials['api_key'],
                'Accept' => 'application/json',
            ])->timeout(12)->get($url, [
                'username' => $credentials['username'],
            ]);

            $rawBody = $response->body();
            $payload = $response->json();
            if (!is_array($payload)) {
                $payload = null;
            }

            // Log the exact AT payload (never the apiKey).
            Log::info('Africa\'s Talking balance response', [
                'requested_currency' => $requestedCurrency,
                'country' => $credentials['country'],
                'username' => $credentials['username'],
                'http_status' => $response->status(),
                'successful' => $response->successful(),
                'payload' => $payload,
                'raw_body' => $payload === null ? mb_substr($rawBody, 0, 2000) : null,
            ]);

            if (!$response->successful()) {
                Log::error('Africa\'s Talking user balance API error', [
                    'http_status' => $response->status(),
                    'country' => $credentials['country'],
                    'currency' => $requestedCurrency,
                    'payload' => $payload,
                    'raw_body' => $payload === null ? mb_substr($rawBody, 0, 2000) : null,
                ]);

                return [
                    'success' => false,
                    'message' => 'Unable to verify airtime stock right now. Please try again later.',
                    'at_http_status' => $response->status(),
                    'at_payload' => $payload,
                ];
            }

            $rawBalance = is_array($payload)
                ? (string) data_get($payload, 'UserData.balance', '')
                : '';

            $parsed = $this->parseBalanceString($rawBalance, $requestedCurrency);
            if ($parsed === null) {
                Log::error('Africa\'s Talking balance response could not be parsed', [
                    'raw_balance' => $rawBalance,
                    'country' => $credentials['country'],
                    'payload' => $payload,
                ]);

                return [
                    'success' => false,
                    'message' => 'Unable to verify airtime stock right now. Please try again later.',
                    'raw_balance' => $rawBalance,
                    'at_payload' => $payload,
                ];
            }

            return [
                'success' => true,
                'available_balance' => $parsed['amount'],
                'currency' => $parsed['currency'],
                'raw_balance' => $rawBalance,
                'at_payload' => $payload,
                'at_username' => $credentials['username'],
                'at_country' => $credentials['country'],
            ];
        } catch (\Throwable $e) {
            Log::error('Africa\'s Talking balance check exception', [
                'error' => class_basename($e),
                'message' => $e->getMessage(),
                'currency' => $requestedCurrency,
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
    public function parseBalanceString(string $rawBalance, string $fallbackCurrency = 'ZMW'): ?array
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
                'currency' => strtoupper($fallbackCurrency) ?: 'ZMW',
                'amount' => round((float) $matches[1], 4),
            ];
        }

        return null;
    }

    /**
     * Send airtime via Africa's Talking API.
     *
     * Amount format per AT docs: "(3-digit Currency Code)(space)(Decimal Value)" e.g. "MWK 500.00"
     * Uses the country-specific AT application credentials.
     *
     * @return array{success: bool, data?: array, message?: string}
     */
    public function sendAirtime(
        string $phoneNumber,
        float $amountFiat,
        string $idempotencyKey,
        string $currency = 'ZMW'
    ): array {
        $currency = strtoupper($currency);
        if (!in_array($currency, ['ZMW', 'MWK'], true)) {
            return [
                'success' => false,
                'message' => 'Unsupported airtime currency.',
            ];
        }

        $credentials = $this->credentialsFor($currency);
        if ($credentials === null) {
            Log::error('Africa\'s Talking configuration missing', [
                'currency' => $currency,
            ]);
            return [
                'success' => false,
                'message' => 'Airtime service not configured.',
            ];
        }

        $formattedPhone = $this->formatPhoneNumber($phoneNumber, $currency);
        $amount = sprintf('%s %.2f', $currency, $amountFiat);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'accept' => 'application/json',
                'Idempotency-Key' => $idempotencyKey,
                'apiKey' => $credentials['api_key'],
            ])->post(rtrim($credentials['base_uri'], '/') . '/airtime/send', [
                'username' => $credentials['username'],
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
                    'country' => $credentials['country'],
                    'currency' => $currency,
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
                    'country' => $credentials['country'],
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
                'country' => $credentials['country'],
                'currency' => $currency,
            ]);

            return [
                'success' => true,
                'data' => $data,
            ];
        } catch (\Throwable $e) {
            Log::error('Africa\'s Talking airtime exception: ' . $e->getMessage(), [
                'currency' => $currency,
            ]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }
}
