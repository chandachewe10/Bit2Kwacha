<?php

namespace App\Support;

class LightningInvoice
{
    public static function normalize(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }

        $invoice = preg_replace('/\s+/', '', trim($raw)) ?? '';
        if (str_starts_with(strtolower($invoice), 'lightning:')) {
            $invoice = substr($invoice, strlen('lightning:'));
        }

        return $invoice;
    }

    public static function isValid(?string $raw): bool
    {
        $invoice = self::normalize($raw);

        return $invoice !== ''
            && strlen($invoice) >= 50
            && (bool) preg_match('/^ln(bc|tb|bcrt)[0-9a-z]+$/i', $invoice);
    }

    /**
     * Decode the BOLT11 human-readable amount into whole satoshis.
     *
     * Returns null for amountless invoices, undecodable HRPs, or amounts that
     * are not an exact whole number of sats.
     */
    public static function amountSats(?string $raw): ?int
    {
        $invoice = strtolower(self::normalize($raw));
        if ($invoice === '' || !preg_match('/^ln(bc|tb|bcrt)/', $invoice)) {
            return null;
        }

        // Amountful HRP: lnbc<amount>[multiplier]1…
        // Amountless (lnbc1…) fails this match and returns null.
        if (!preg_match('/^ln(?:bc|tb|bcrt)([0-9]+)([munp]?)1/', $invoice, $matches)) {
            return null;
        }

        $amount = $matches[1];
        $multiplier = $matches[2];

        // BOLT11 encodes amounts as millisatoshis via multiplier tables.
        // msat = amount * factor; sats = msat / 1000 (must be exact).
        $msatFactor = match ($multiplier) {
            '' => 100_000_000_000, // BTC
            'm' => 100_000_000,    // milli-BTC
            'u' => 100_000,        // micro-BTC
            'n' => 100,            // nano-BTC
            'p' => 0.1,            // pico-BTC
            default => null,
        };

        if ($msatFactor === null) {
            return null;
        }

        if (!ctype_digit($amount)) {
            return null;
        }

        if ($multiplier === 'p') {
            // pico amounts must be multiples of 10 so msat is an integer.
            if (((int) $amount) % 10 !== 0) {
                return null;
            }
            $msats = intdiv((int) $amount, 10);
        } else {
            // Use bcmul when available for large BTC amounts; fall back carefully.
            if (function_exists('bcmul')) {
                $msatsString = bcmul($amount, (string) $msatFactor, 0);
                if (!ctype_digit($msatsString)) {
                    return null;
                }
                $msats = (int) $msatsString;
            } else {
                $msats = (int) $amount * (int) $msatFactor;
            }
        }

        if ($msats < 0 || ($msats % 1000) !== 0) {
            return null;
        }

        return intdiv($msats, 1000);
    }

    /**
     * Require the invoice amount to equal the Bit2Kwacha payout sats exactly.
     *
     * @return array{ok: bool, invoice_sats?: int|null, message?: string}
     */
    public static function assertExactSats(?string $raw, int $expectedSats): array
    {
        if ($expectedSats < 1) {
            return [
                'ok' => false,
                'message' => 'Calculated satoshi amount is invalid.',
            ];
        }

        if (!self::isValid($raw)) {
            return [
                'ok' => false,
                'message' => 'Paste the exact Lightning invoice of ' . number_format($expectedSats) . ' sats.',
            ];
        }

        $invoiceSats = self::amountSats($raw);
        if ($invoiceSats === null) {
            return [
                'ok' => false,
                'invoice_sats' => null,
                'message' => 'Paste the exact Lightning invoice of ' . number_format($expectedSats) . ' sats. Amountless invoices are not accepted.',
            ];
        }

        if ($invoiceSats !== $expectedSats) {
            return [
                'ok' => false,
                'invoice_sats' => $invoiceSats,
                'message' => 'Paste the exact Lightning invoice of ' . number_format($expectedSats) . ' sats.',
            ];
        }

        return [
            'ok' => true,
            'invoice_sats' => $invoiceSats,
        ];
    }
}
