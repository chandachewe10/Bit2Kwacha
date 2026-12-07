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
}
