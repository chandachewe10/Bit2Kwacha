<?php

namespace App\Services;

use InvalidArgumentException;

class MalawianMobileNumber
{
    public const SUPPORTED_OPERATORS = ['airtel', 'tnm'];

    /**
     * Normalize local or +265 Malawian mobile numbers to local 10-digit format (0XXXXXXXXX).
     */
    public static function normalize(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone));
        if ($digits === null || $digits === '') {
            throw new InvalidArgumentException('Enter a valid Malawian mobile number, e.g. 0999123456 or +265999123456.');
        }

        if (str_starts_with($digits, '265')) {
            $rest = substr($digits, 3);
            $digits = str_starts_with($rest, '0') ? $rest : '0' . $rest;
        }

        // Airtel: 098/099, TNM: 088/089
        if (!preg_match('/^0(?:88|89|98|99)\d{7}$/', $digits)) {
            throw new InvalidArgumentException('Enter a valid Malawian Airtel (098/099) or TNM (088/089) number.');
        }

        return $digits;
    }

    /**
     * Infer the mobile network from a known Malawian prefix.
     */
    public static function operator(string $phone): string
    {
        $prefix = substr(self::normalize($phone), 0, 3);
        $operators = [
            'airtel' => ['098', '099'],
            'tnm' => ['088', '089'],
        ];

        foreach ($operators as $operator => $prefixes) {
            if (in_array($prefix, $prefixes, true)) {
                return $operator;
            }
        }

        throw new InvalidArgumentException('We could not identify the Malawian mobile network for this number.');
    }

    /**
     * Format a normalized Malawian number into E.164 (+265...) form.
     */
    public static function toE164(string $phone): string
    {
        $local = self::normalize($phone);

        return '+265' . substr($local, 1);
    }
}
