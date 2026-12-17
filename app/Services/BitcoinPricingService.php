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
        return $this->getFiatPerSatRate('ZMW');
    }

    /**
     * Get the effective MWK-per-SAT conversion rate (OpenNode BTCMWK).
     */
    public function getMwkPerSatRate(): float
    {
        return $this->getFiatPerSatRate('MWK');
    }

    /**
     * Get fiat-per-SAT for a supported airtime currency.
     */
    public function getFiatPerSatRate(string $currency): float
    {
        $currency = strtoupper($currency);

        return match ($currency) {
            'MWK' => $this->resolveOpenNodeFiatPerSatRate(
                cacheKey: 'opennode:btc_mwk_rate',
                pairKey: 'BTCMWK',
                fiatKey: 'MWK',
                fallbackRate: (float) config('services.bitcoin.mwk_conversion_rate', 0.78),
            ),
            default => $this->resolveOpenNodeFiatPerSatRate(
                cacheKey: 'opennode:btc_zmw_rate',
                pairKey: 'BTCZMW',
                fiatKey: 'ZMW',
                fallbackRate: (float) config('services.bitcoin.conversion_rate', 0.023),
            ),
        };
    }

    private function resolveOpenNodeFiatPerSatRate(
        string $cacheKey,
        string $pairKey,
        string $fiatKey,
        float $fallbackRate
    ): float {
        if (!config('services.bitcoin.use_open_node_exchange_rate', false)) {
            return $fallbackRate;
        }

        $cachedRate = Cache::get($cacheKey);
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
                $btcFiat = $data['data'][$pairKey][$fiatKey] ?? null;

                if (is_numeric($btcFiat) && (float) $btcFiat > 0) {
                    $rate = (float) $btcFiat / self::SATS_PER_BTC;
                    Cache::put($cacheKey, $rate, now()->addSeconds(60));
                    return $rate;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch live OpenNode rate, using configured fallback', [
                'pair' => $pairKey,
                'message' => $e->getMessage(),
            ]);
        }

        return $fallbackRate;
    }

    /**
     * @return array{min: float, max: float}
     */
    public function airtimeLimits(string $currency = 'ZMW'): array
    {
        $currency = strtoupper($currency);
        $limits = config('services.bitcoin.airtime_limits.' . $currency)
            ?? config('services.bitcoin.airtime_limits.ZMW');

        return [
            'min' => (float) ($limits['min'] ?? 5),
            'max' => (float) ($limits['max'] ?? 1000),
        ];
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

    public function calculateAirtimeFromKwacha(
        float $amountKwacha,
        ?float $rateOverride = null,
        string $currency = 'ZMW'
    ): array {
        $currency = strtoupper($currency);
        if (!in_array($currency, ['ZMW', 'MWK'], true)) {
            throw new \InvalidArgumentException('Unsupported airtime currency. Use ZMW or MWK.');
        }

        $limits = $this->airtimeLimits($currency);
        if ($amountKwacha < $limits['min'] || $amountKwacha > $limits['max']) {
            throw new \InvalidArgumentException(sprintf(
                'Airtime amount must be between %s and %s %s.',
                number_format($limits['min'], 2, '.', ''),
                number_format($limits['max'], 2, '.', ''),
                $currency
            ));
        }

        $rate = $rateOverride ?? $this->getFiatPerSatRate($currency);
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
            'currency' => $currency,
            'amount_kwacha' => round($amountKwacha, 2),
            'amount_sats' => $amountSats,
            'conversion_fee' => $conversionFee,
            'network_fee' => 0,
            'total_sats' => $totalSats,
            'amount_btc' => $amountBtc,
        ];
    }
}
