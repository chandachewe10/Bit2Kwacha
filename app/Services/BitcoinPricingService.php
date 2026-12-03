<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class BitcoinPricingService
{
    public const SATS_PER_BTC = 100_000_000;

    /**
     * Get the effective ZMW-per-SAT conversion rate.
     */
    public function getZmwPerSatRate(): float
    {
        $fallbackRate = (float) config('services.bitcoin.conversion_rate', 0.023);

        if (!config('services.bitcoin.use_open_node_exchange_rate', false)) {
            return $fallbackRate;
        }

        $cachedRate = Cache::get('opennode:btc_zmw_rate');
        if (is_numeric($cachedRate) && (float) $cachedRate > 0) {
            return (float) $cachedRate;
        }

        $token = config('services.opennode.exchange_rates_token') ?: config('services.opennode.api_key');
        if (!$token) {
            return $fallbackRate;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ])->timeout(10)->get(OpenNodeService::url('/rates'));

            if ($response->successful()) {
                $data = $response->json();
                $btcZmw = $data['data']['BTCZMW']['ZMW'] ?? null;

                if (is_numeric($btcZmw) && (float) $btcZmw > 0) {
                    $rate = (float) $btcZmw / self::SATS_PER_BTC;
                    Cache::put('opennode:btc_zmw_rate', $rate, now()->addSeconds(60));
                    return $rate;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch live OpenNode rate, using configured fallback', [
                'message' => $e->getMessage(),
            ]);
        }

        return $fallbackRate;
    }

    public function calculateBuyFromKwacha(float $amountKwacha, ?float $rateOverride = null): array
    {
        $rate = $rateOverride ?? $this->getZmwPerSatRate();
        if ($rate <= 0) {
            throw new RuntimeException('Invalid conversion rate configured.');
        }

        $serviceFeeRate = (float) config('services.bitcoin.service_fee_rate', 0.05);
        $networkFee = (float) config('services.bitcoin.buy_network_fee', 1);

        $amountSats = $amountKwacha / $rate;
        $amountBtc = $amountSats / self::SATS_PER_BTC;
        $conversionFee = round($amountKwacha * $serviceFeeRate, 2);
        $totalAmount = round($amountKwacha + $conversionFee + $networkFee, 2);

        return [
            'conversion_rate' => $rate,
            'amount_kwacha' => round($amountKwacha, 2),
            'amount_sats' => (int) round($amountSats),
            'amount_btc' => round($amountBtc, 8),
            'conversion_fee' => $conversionFee,
            'network_fee' => round($networkFee, 2),
            'total_amount' => $totalAmount,
        ];
    }

    /**
     * Derive buy amounts from a Lenco-verified total ZMW amount paid.
     */
    public function calculateBuyFromVerifiedTotal(float $verifiedTotalZmw, ?float $rateOverride = null): array
    {
        $rate = $rateOverride ?? $this->getZmwPerSatRate();
        if ($rate <= 0) {
            throw new RuntimeException('Invalid conversion rate configured.');
        }

        $serviceFeeRate = (float) config('services.bitcoin.service_fee_rate', 0.05);
        $networkFee = (float) config('services.bitcoin.buy_network_fee', 1);

        $principalKwacha = max(0, ($verifiedTotalZmw - $networkFee) / (1 + $serviceFeeRate));
        $conversionFee = round($principalKwacha * $serviceFeeRate, 2);
        $amountSats = (int) round($principalKwacha / $rate);
        $amountBtc = round($amountSats / self::SATS_PER_BTC, 8);

        return [
            'conversion_rate' => $rate,
            'amount_kwacha' => round($principalKwacha, 2),
            'amount_sats' => $amountSats,
            'amount_btc' => $amountBtc,
            'conversion_fee' => $conversionFee,
            'network_fee' => round($networkFee, 2),
            'total_amount' => round($verifiedTotalZmw, 2),
        ];
    }

    public function calculateSellFromSats(int|float $amountSats, ?float $rateOverride = null): array
    {
        $rate = $rateOverride ?? $this->getZmwPerSatRate();
        if ($rate <= 0) {
            throw new RuntimeException('Invalid conversion rate configured.');
        }

        $serviceFeeRate = (float) config('services.bitcoin.sell_service_fee_rate', 0.05);
        $networkFee = (float) config('services.bitcoin.sell_network_fee', 10);

        $amountSats = (float) $amountSats;
        $amountBtc = round($amountSats / self::SATS_PER_BTC, 8);
        $conversionFee = (int) round($amountSats * $serviceFeeRate);
        $totalSats = (int) round($amountSats + ($amountSats * $serviceFeeRate) + $networkFee);
        $receiveSats = max(0, $amountSats - ($amountSats * $serviceFeeRate));
        $amountKwacha = round($receiveSats * $rate, 2);

        return [
            'conversion_rate' => $rate,
            'amount_sats' => (int) round($amountSats),
            'amount_btc' => $amountBtc,
            'conversion_fee' => $conversionFee,
            'network_fee' => (int) round($networkFee),
            'total_sats' => $totalSats,
            'amount_kwacha' => $amountKwacha,
        ];
    }

    public function calculateAirtimeFromKwacha(float $amountKwacha, ?float $rateOverride = null): array
    {
        $rate = $rateOverride ?? $this->getZmwPerSatRate();
        if ($rate <= 0) {
            throw new RuntimeException('Invalid conversion rate configured.');
        }

        $serviceFeeRate = (float) config('services.bitcoin.airtime_service_fee_rate', 0.02);
        $rawSats = $amountKwacha / $rate;
        $amountSats = (int) round($rawSats);
        $conversionFee = (int) round($rawSats * $serviceFeeRate);
        $totalSats = (int) round($rawSats + ($rawSats * $serviceFeeRate));
        $amountBtc = round($totalSats / self::SATS_PER_BTC, 8);

        return [
            'conversion_rate' => $rate,
            'amount_kwacha' => round($amountKwacha, 2),
            'amount_sats' => $amountSats,
            'conversion_fee' => $conversionFee,
            'network_fee' => 0,
            'total_sats' => $totalSats,
            'amount_btc' => $amountBtc,
        ];
    }
}
