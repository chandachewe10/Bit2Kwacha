<?php

return [
    'postmark' => ['token' => env('POSTMARK_TOKEN')],
    'resend' => ['key' => env('RESEND_KEY')],
    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],
    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    'opennode' => [
        'api_key' => env('OPENNODE_API_KEY'),
        'api_key_withdrawal' => env('OPENNODE_WITHDRAWAL_API_KEY'),
        'exchange_rates_token' => env('EXCHANGE_RATES_TOKEN'),
        'balance_check_token' => env('BALANCE_CHECK_TOKEN'),
        'base_uri' => env('OPENNODE_BASE_URI'),
        'base_uri_withdrawal' => env('OPENNODE_BASE_URI_FOR_WITHDRAWAL'),
        'mobile_money' => env('OPENNODE_WEBHOOK_MOBILE_MONEY'),
        'bank_transfer' => env('OPENNODE_WEBHOOK_BANK_TRANSFER'),
        'withdrawal' => env('OPENNODE_WEBHOOK_WITHDRAWAL_CALLBACK'),
        'airtime' => env('OPENNODE_WEBHOOK_AIRTIME') ?: (
            ($mobileWebhook = env('OPENNODE_WEBHOOK_MOBILE_MONEY'))
                ? preg_replace('#/confirm-bitcoin-to-mobile$#', '/confirm-bitcoin-to-airtime', $mobileWebhook)
                : null
        ),
        'success_url' => env('OPENNODE_SUCCESS_URL') ?: (
            ($mobileWebhook = env('OPENNODE_WEBHOOK_MOBILE_MONEY'))
                ? rtrim(preg_replace('#/api/confirm-bitcoin-to-mobile$#', '', $mobileWebhook), '/')
                : null
        ),
    ],
    'africastalking' => [
        // Legacy/default keys remain Zambia (ZMW). Prefer AT_ZM_* when set.
        'username' => env('AT_ZM_USERNAME', env('AT_USERNAME')),
        'api_key' => env('AT_ZM_API_KEY', env('AT_API_KEY')),
        'base_uri' => env('AT_BASE_URI', 'https://api.africastalking.com/version1'),
        'zambia' => [
            'username' => env('AT_ZM_USERNAME', env('AT_USERNAME')),
            'api_key' => env('AT_ZM_API_KEY', env('AT_API_KEY')),
            'base_uri' => env('AT_ZM_BASE_URI', env('AT_BASE_URI', 'https://api.africastalking.com/version1')),
        ],
        'malawi' => [
            'username' => env('AT_MW_USERNAME'),
            'api_key' => env('AT_MW_API_KEY'),
            'base_uri' => env('AT_MW_BASE_URI', env('AT_BASE_URI', 'https://api.africastalking.com/version1')),
        ],
    ],
    'lenco' => [
        'token' => env('LENCO_TOKEN'),
        'base_uri' => env('LENCO_BASE_URI', 'https://api.lenco.co/access/v2'),
        'wallet_uuid' => env('LENCO_WALLET_UUID'),
        'public_key' => env('LENCO_PUBLIC_KEY'),
        'webhook_hash_key' => env('LENCO_WEBHOOK_HASH_KEY'),
    ],
    'balance_check' => [
        'enabled' => (static function (): bool {
            $value = env('CHECK_BALANCE');
            if ($value === null || $value === '') {
                $value = env('CHECK.BALANCE');
            }
            if ($value === null || $value === '') {
                return true;
            }
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        })(),
    ],
    'cors' => [
        'allowed_origins' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CORS_ALLOWED_ORIGINS', env('APP_URL', '')))
        ))),
    ],
    'whatsapp' => [
        'version' => env('WHATSAPP_VERSION', 'v19.0'),
        'business_phone_number_id' => env('WHATSAPP_BUSINESS_PHONE_NUMBER_ID'),
        'token' => env('WHATSAPP_TOKEN'),
        'base_uri' => env('WHATSAPP_BASE_URI', 'https://graph.facebook.com'),
    ],
    'bitcoin' => [
        'conversion_rate' => env('BITCOIN_CONVERSION_RATE', 0.023),
        'mwk_conversion_rate' => env('BITCOIN_MWK_CONVERSION_RATE', 0.78),
        'service_fee_rate' => env('BITCOIN_SERVICE_FEE_RATE', 0.05),
        'sell_service_fee_rate' => env('BITCOIN_SELL_SERVICE_FEE_RATE', 0.05),
        'buy_network_fee' => env('BITCOIN_BUY_NETWORK_FEE', 1),
        'sell_network_fee' => env('BITCOIN_SELL_NETWORK_FEE', 10),
        'airtime_service_fee_rate' => env('AIRTIME_SERVICE_FEE_RATE', 0.02),
        'use_open_node_exchange_rate' => filter_var(env('USE_OPENNODE_EXCHANGE_RATE', false), FILTER_VALIDATE_BOOLEAN),
        'airtime_limits' => [
            'ZMW' => [
                'min' => (float) env('AIRTIME_ZMW_MIN', 5),
                'max' => (float) env('AIRTIME_ZMW_MAX', 1000),
            ],
            // Africa's Talking Malawi: Airtel 368-73500, TNM 300-30000
            'MWK' => [
                'min' => (float) env('AIRTIME_MWK_MIN', 500),
                'max' => (float) env('AIRTIME_MWK_MAX', 30000),
            ],
        ],
    ],
    'status' => [
        'cache_seconds' => max(15, (int) env('STATUS_CACHE_SECONDS', 45)),
        'support_url' => env('STATUS_SUPPORT_URL', 'mailto:info@bit2kwacha.xyz'),
        'mtn_probe_phone' => env('STATUS_CHECK_MTN_PHONE'),
        'airtel_probe_phone' => env('STATUS_CHECK_AIRTEL_PHONE'),
    ],
];
