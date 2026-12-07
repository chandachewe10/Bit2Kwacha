<?php

namespace App\Support;

class LogSanitizer
{
    private const SENSITIVE_KEYS = [
        'hashed_order',
        'signature',
        'x-lenco-signature',
        'x_lenco_signature',
        'authorization',
        'token',
        'api_key',
        'apikey',
        'secret',
        'password',
        'lnurl',
        'lightning_invoice',
        'lightning_invoice_address',
        'payreq',
        'account_number',
        'accountnumber',
        'email',
        'delivery_email',
        'customer_email',
    ];

    private const PHONE_KEYS = [
        'phone',
        'phonenumber',
        'phone_number',
        'mobile_number',
        'customer_phone',
    ];

    public static function maskPhone(?string $phone): string
    {
        if (!$phone) {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $phone);
        $len = strlen($digits);

        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return substr($digits, 0, 3) . str_repeat('*', max(1, $len - 6)) . substr($digits, -3);
    }

    public static function maskEmail(?string $email): string
    {
        if (!$email || !str_contains($email, '@')) {
            return '[REDACTED]';
        }

        [$local, $domain] = explode('@', $email, 2);
        $prefix = substr($local, 0, 1);

        return $prefix . '***@' . $domain;
    }

    public static function sanitizeArray(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            $normalizedKey = strtolower((string) $key);

            if (in_array($normalizedKey, self::SENSITIVE_KEYS, true)) {
                if (str_contains($normalizedKey, 'email') && is_string($value)) {
                    $sanitized[$key] = self::maskEmail($value);
                } else {
                    $sanitized[$key] = '[REDACTED]';
                }
                continue;
            }

            if (in_array($normalizedKey, self::PHONE_KEYS, true) && is_string($value)) {
                $sanitized[$key] = self::maskPhone($value);
                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = self::sanitizeArray($value);
                continue;
            }

            if (is_string($value) && strlen($value) > 512) {
                $sanitized[$key] = substr($value, 0, 128) . '...[TRUNCATED]';
                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }
}
