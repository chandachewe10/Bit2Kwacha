<?php

namespace App\Http\Controllers;

use App\Services\OpenNodeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ExchangeRateController extends Controller
{
    /**
     * Fetch live exchange rates from OpenNode API
     */
    public function getRates()
    {
        try {
            $token = config('services.opennode.exchange_rates_token');

            if (!$token) {
                Log::error('Exchange rates token not configured');
                return response()->json([
                    'status' => 'error',
                    'message' => 'Exchange rates service not configured',
                ], 500);
            }

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ])->timeout(12)->get(OpenNodeService::url('/rates'));

            if ($response->successful()) {
                $data = $response->json();

                $btcZmwRate = null;
                $btcMwkRate = null;
                $btcUsdRate = null;

                if (isset($data['data']['BTCZMW']['ZMW'])) {
                    $btcZmwRate = (float) $data['data']['BTCZMW']['ZMW'];
                }

                if (isset($data['data']['BTCMWK']['MWK'])) {
                    $btcMwkRate = (float) $data['data']['BTCMWK']['MWK'];
                }

                if (isset($data['data']['BTCUSD']['USD'])) {
                    $btcUsdRate = (float) $data['data']['BTCUSD']['USD'];
                }

                return response()->json([
                    'status' => 'success',
                    'btc_zmw' => $btcZmwRate,
                    'btc_mwk' => $btcMwkRate,
                    'btc_usd' => $btcUsdRate,
                    'buy_service_fee_rate' => (float) config('services.bitcoin.service_fee_rate'),
                    'sell_service_fee_rate' => (float) config('services.bitcoin.sell_service_fee_rate'),
                    'buy_network_fee' => (float) config('services.bitcoin.buy_network_fee'),
                    'sell_network_fee' => (float) config('services.bitcoin.sell_network_fee'),
                    'airtime_service_fee_rate' => (float) config('services.bitcoin.airtime_service_fee_rate'),
                    'airtime_limits' => config('services.bitcoin.airtime_limits'),
                ]);
            }

            Log::error('OpenNode rates API error', ['http_status' => $response->status()]);
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch exchange rates',
            ], $response->status() >= 400 ? $response->status() : 502);
        } catch (\Throwable $e) {
            Log::error('Error fetching exchange rates', ['message' => $e->getMessage()]);
            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred while fetching exchange rates',
            ], 500);
        }
    }

    /**
     * Check OpenNode account balance and validate if sufficient for purchase
     */
    public function checkBalance(Request $request)
    {
        try {
            $validated = $request->validate([
                'amount_sats' => 'required|numeric|min:1',
            ]);

            $amountSats = (float) $validated['amount_sats'];
            $amountBtc = $amountSats / 100000000;

            if (!config('services.balance_check.enabled', true)) {
                return response()->json([
                    'status' => 'success',
                    'sufficient' => true,
                    'balance_check_skipped' => true,
                    'required_btc' => $amountBtc,
                    'required_sats' => $amountSats,
                ]);
            }

            $token = config('services.opennode.balance_check_token');

            if (!$token) {
                Log::error('Balance check token not configured');
                return response()->json([
                    'status' => 'error',
                    'message' => 'Balance check service not configured',
                ], 500);
            }

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ])->timeout(12)->get(OpenNodeService::url('/account/balance'));

            if ($response->successful()) {
                $data = $response->json();
                // OpenNode returns balance in SATS, even though field is labeled "BTC"
                $balanceSats = (float) ($data['data']['balance']['BTC'] ?? 0);
                $balanceBtc = $balanceSats / 100000000;

                return response()->json([
                    'status' => 'success',
                    'sufficient' => $balanceSats >= $amountSats,
                    'balance_btc' => $balanceBtc,
                    'required_btc' => $amountBtc,
                    'balance_sats' => $balanceSats,
                    'required_sats' => $amountSats,
                ]);
            }

            Log::error('OpenNode balance API error', ['http_status' => $response->status()]);
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to check balance',
            ], 502);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error checking OpenNode balance', ['message' => $e->getMessage()]);
            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred while checking balance',
            ], 500);
        }
    }

    /**
     * Get current OpenNode account balance (without validation)
     */
    public function getBalance()
    {
        try {
            if (!config('services.balance_check.enabled', true)) {
                return response()->json([
                    'status' => 'success',
                    'balance_check_skipped' => true,
                    'balance_btc' => null,
                    'balance_sats' => null,
                ]);
            }

            $token = config('services.opennode.balance_check_token');

            if (!$token) {
                Log::error('Balance check token not configured');
                return response()->json([
                    'status' => 'error',
                    'message' => 'Balance check service not configured',
                ], 500);
            }

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ])->timeout(12)->get(OpenNodeService::url('/account/balance'));

            if ($response->successful()) {
                $data = $response->json();
                $balanceSats = (float) ($data['data']['balance']['BTC'] ?? 0);
                $balanceBtc = $balanceSats / 100000000;

                return response()->json([
                    'status' => 'success',
                    'balance_btc' => $balanceBtc,
                    'balance_sats' => $balanceSats,
                ]);
            }

            Log::error('OpenNode balance API error', ['http_status' => $response->status()]);
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch balance',
            ], 502);
        } catch (\Throwable $e) {
            Log::error('Error fetching OpenNode balance', ['message' => $e->getMessage()]);
            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred while fetching balance',
            ], 500);
        }
    }
}
