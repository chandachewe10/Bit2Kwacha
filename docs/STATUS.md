# Bit2Kwacha public status monitoring

These endpoints are intended for Bitcoin Ubuntu’s automated service-status board and for public transparency.

## Public URLs

| Purpose | URL |
| --- | --- |
| Human status page | https://bit2kwacha.xyz/status |
| Machine-readable health JSON | https://bit2kwacha.xyz/status/health |
| Alternate health JSON (API prefix) | https://bit2kwacha.xyz/api/status |

No authentication or API keys are required.

## HTTP status codes

| Overall `status` | HTTP code |
| --- | ---: |
| `operational` | 200 |
| `degraded_performance` | 200 |
| `partial_outage` | 503 |
| `major_outage` | 503 |

## JSON response format

```json
{
  "status": "operational",
  "updated_at": "2026-12-10T21:00:00+00:00",
  "checked_at": "2026-12-10T21:00:00+00:00",
  "support_url": "mailto:info@bit2kwacha.info",
  "services": [
    {
      "id": "website",
      "name": "Main website",
      "description": "Public Bit2Kwacha web application",
      "status": "operational",
      "last_checked_at": "2026-12-10T21:00:00+00:00",
      "uptime_percentage_24h": 100.0,
      "uptime_percentage_7d": 99.87
    }
  ],
  "incidents": [
    {
      "id": 1,
      "title": "Automated platform health alert",
      "status": "resolved",
      "impact": "partial_outage",
      "affected_services": ["exchange_rates"],
      "message": "Automated checks recovered. Services are reporting healthy again.",
      "started_at": "2026-12-10T18:00:00+00:00",
      "resolved_at": "2026-12-10T18:15:00+00:00"
    }
  ]
}
```

### Service IDs

- `website`
- `api`
- `bitcoin` (OpenNode deposits/withdrawals connectivity, read-only)
- `mtn`
- `airtel`
- `exchange_rates`
- `lenco`

### Allowed service/overall statuses

- `operational`
- `degraded_performance`
- `partial_outage`
- `major_outage`

## Safety notes

Health checks never create Lightning charges, withdrawals, Lenco collections, mobile-money transfers, or airtime purchases.

- OpenNode is probed with a read-only account/rates request.
- Lenco is probed with a read-only wallet balance request; balances are never exposed in the status JSON.
- MTN/Airtel inherit Lenco gateway health unless optional `STATUS_CHECK_MTN_PHONE` / `STATUS_CHECK_AIRTEL_PHONE` are configured for a non-payment resolve probe.

## Production domain / env updates

Set these on the server when cutting over from `bit2kwacha.macroit.org`:

```env
APP_URL=https://bit2kwacha.xyz
CORS_ALLOWED_ORIGINS=https://bit2kwacha.xyz
OPENNODE_WEBHOOK_MOBILE_MONEY=https://bit2kwacha.xyz/api/confirm-bitcoin-to-mobile
OPENNODE_WEBHOOK_BANK_TRANSFER=https://bit2kwacha.xyz/api/confirm-bitcoin-to-bank
OPENNODE_WEBHOOK_WITHDRAWAL_CALLBACK=https://bit2kwacha.xyz/api/confirm-mobile-to-bitcoin
OPENNODE_WEBHOOK_AIRTIME=https://bit2kwacha.xyz/api/confirm-bitcoin-to-airtime
OPENNODE_SUCCESS_URL=https://bit2kwacha.xyz
```

The Expo mobile app `API_BASE_URL` is set to `https://bit2kwacha.xyz`.
