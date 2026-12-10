<?php

namespace App\Services;

use App\Models\ServiceIncident;
use App\Models\ServiceStatusCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class StatusMonitoringService
{
    public const STATUS_OPERATIONAL = 'operational';
    public const STATUS_DEGRADED = 'degraded_performance';
    public const STATUS_PARTIAL = 'partial_outage';
    public const STATUS_MAJOR = 'major_outage';

    /**
     * @return array<string, array{id: string, name: string, description: string}>
     */
    public function catalog(): array
    {
        return [
            'website' => [
                'id' => 'website',
                'name' => 'Main website',
                'description' => 'Public Bit2Kwacha web application',
            ],
            'api' => [
                'id' => 'api',
                'name' => 'Laravel API',
                'description' => 'Public JSON API and application health endpoint',
            ],
            'bitcoin' => [
                'id' => 'bitcoin',
                'name' => 'Bitcoin deposits and withdrawals',
                'description' => 'OpenNode Lightning connectivity (read-only probe)',
            ],
            'mtn' => [
                'id' => 'mtn',
                'name' => 'MTN Mobile Money',
                'description' => 'MTN mobile-money rail via Lenco (no payments initiated)',
            ],
            'airtel' => [
                'id' => 'airtel',
                'name' => 'Airtel Money',
                'description' => 'Airtel mobile-money rail via Lenco (no payments initiated)',
            ],
            'exchange_rates' => [
                'id' => 'exchange_rates',
                'name' => 'Exchange rate service',
                'description' => 'BTC/ZMW rate feed used for buy and sell pricing',
            ],
            'lenco' => [
                'id' => 'lenco',
                'name' => 'Lenco payment gateway',
                'description' => 'Lenco collections and mobile-money gateway connectivity',
            ],
        ];
    }

    /**
     * @return array{
     *   status: string,
     *   updated_at: string,
     *   checked_at: string,
     *   support_url: string,
     *   services: list<array<string, mixed>>,
     *   incidents: list<array<string, mixed>>
     * }
     */
    public function snapshot(bool $forceRefresh = false): array
    {
        $ttl = (int) config('services.status.cache_seconds', 45);
        $cacheKey = 'status:monitoring:snapshot:v1';

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, $ttl, function () {
            $checkedAt = now()->utc();
            $services = [];
            $lencoStatus = $this->checkLencoGateway();

            foreach ($this->catalog() as $key => $meta) {
                $result = match ($key) {
                    'lenco' => $lencoStatus,
                    'mtn' => $this->checkMobileMoneyOperator('mtn', $lencoStatus),
                    'airtel' => $this->checkMobileMoneyOperator('airtel', $lencoStatus),
                    default => $this->checkService($key),
                };

                $services[] = [
                    'id' => $meta['id'],
                    'name' => $meta['name'],
                    'description' => $meta['description'],
                    'status' => $result['status'],
                    'last_checked_at' => $checkedAt->toIso8601String(),
                    'uptime_percentage_24h' => $this->uptimePercentage($key, 24),
                    'uptime_percentage_7d' => $this->uptimePercentage($key, 24 * 7),
                ];

                $this->recordCheck($key, $result['status'], $checkedAt);
            }

            $overall = $this->aggregateStatus(array_column($services, 'status'));
            $this->syncAutoIncident($overall, $services, $checkedAt);

            return [
                'status' => $overall,
                'updated_at' => $checkedAt->toIso8601String(),
                'checked_at' => $checkedAt->toIso8601String(),
                'support_url' => (string) config('services.status.support_url', 'mailto:info@bit2kwacha.info'),
                'services' => $services,
                'incidents' => $this->incidentHistory(),
            ];
        });
    }

    public function httpStatusForOverall(string $overall): int
    {
        return in_array($overall, [self::STATUS_PARTIAL, self::STATUS_MAJOR], true) ? 503 : 200;
    }

    /**
     * @return array{status: string}
     */
    private function checkService(string $key): array
    {
        return match ($key) {
            'website' => $this->checkWebsite(),
            'api' => $this->checkApi(),
            'bitcoin' => $this->checkOpenNodeBitcoin(),
            'exchange_rates' => $this->checkExchangeRates(),
            default => ['status' => self::STATUS_MAJOR],
        };
    }

    /**
     * @return array{status: string}
     */
    private function checkWebsite(): array
    {
        try {
            $base = rtrim((string) config('app.url'), '/');
            if ($base === '') {
                return ['status' => self::STATUS_MAJOR];
            }

            $response = Http::timeout(8)
                ->withHeaders(['Accept' => 'text/html'])
                ->get($base . '/');

            if ($response->successful()) {
                return ['status' => self::STATUS_OPERATIONAL];
            }

            if ($response->status() >= 500) {
                return ['status' => self::STATUS_MAJOR];
            }

            return ['status' => self::STATUS_DEGRADED];
        } catch (Throwable $e) {
            Log::warning('Status check failed: website', ['error' => class_basename($e)]);
            return ['status' => self::STATUS_MAJOR];
        }
    }

    /**
     * @return array{status: string}
     */
    private function checkApi(): array
    {
        try {
            $base = rtrim((string) config('app.url'), '/');
            $response = Http::timeout(8)
                ->acceptJson()
                ->get($base . '/up');

            if ($response->successful()) {
                return ['status' => self::STATUS_OPERATIONAL];
            }

            return $response->status() >= 500
                ? ['status' => self::STATUS_MAJOR]
                : ['status' => self::STATUS_DEGRADED];
        } catch (Throwable $e) {
            Log::warning('Status check failed: api', ['error' => class_basename($e)]);
            return ['status' => self::STATUS_MAJOR];
        }
    }

    /**
     * Read-only OpenNode account probe. Never creates charges or withdrawals.
     *
     * @return array{status: string}
     */
    private function checkOpenNodeBitcoin(): array
    {
        $token = config('services.opennode.balance_check_token')
            ?: config('services.opennode.api_key');

        if (!$token) {
            return ['status' => self::STATUS_MAJOR];
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ])->timeout(10)->get(OpenNodeService::url('/account/balance'));

            if ($response->successful()) {
                return ['status' => self::STATUS_OPERATIONAL];
            }

            if (in_array($response->status(), [401, 403], true)) {
                return ['status' => self::STATUS_MAJOR];
            }

            if ($response->status() === 429) {
                return ['status' => self::STATUS_DEGRADED];
            }

            return $response->status() >= 500
                ? ['status' => self::STATUS_MAJOR]
                : ['status' => self::STATUS_PARTIAL];
        } catch (Throwable $e) {
            Log::warning('Status check failed: bitcoin', ['error' => class_basename($e)]);
            return ['status' => self::STATUS_MAJOR];
        }
    }

    /**
     * @return array{status: string}
     */
    private function checkExchangeRates(): array
    {
        $token = config('services.opennode.exchange_rates_token')
            ?: config('services.opennode.api_key');

        if (!$token) {
            // Configured static fallback rate still powers the site, but live rates are unavailable.
            return config('services.bitcoin.conversion_rate')
                ? ['status' => self::STATUS_DEGRADED]
                : ['status' => self::STATUS_MAJOR];
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ])->timeout(10)->get(OpenNodeService::url('/rates'));

            if ($response->successful()) {
                $payload = $response->json();
                $hasZmw = is_array($payload)
                    && isset($payload['data']['BTCZMW']['ZMW'])
                    && (float) $payload['data']['BTCZMW']['ZMW'] > 0;

                return $hasZmw
                    ? ['status' => self::STATUS_OPERATIONAL]
                    : ['status' => self::STATUS_DEGRADED];
            }

            if ($response->status() === 429) {
                return ['status' => self::STATUS_DEGRADED];
            }

            return $response->status() >= 500
                ? ['status' => self::STATUS_MAJOR]
                : ['status' => self::STATUS_PARTIAL];
        } catch (Throwable $e) {
            Log::warning('Status check failed: exchange_rates', ['error' => class_basename($e)]);
            return ['status' => self::STATUS_MAJOR];
        }
    }

    /**
     * Read-only Lenco wallet balance probe. Never initiates collections or transfers.
     *
     * @return array{status: string}
     */
    private function checkLencoGateway(): array
    {
        $token = config('services.lenco.token');
        $walletUuid = config('services.lenco.wallet_uuid');
        $baseUri = rtrim((string) config('services.lenco.base_uri'), '/');

        if (!$token || !$walletUuid || !$baseUri) {
            return ['status' => self::STATUS_MAJOR];
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ])->timeout(10)->get("{$baseUri}/accounts/{$walletUuid}/balance");

            if ($response->successful()) {
                $payload = $response->json();
                if (is_array($payload) && ($payload['status'] ?? false)) {
                    return ['status' => self::STATUS_OPERATIONAL];
                }

                return ['status' => self::STATUS_DEGRADED];
            }

            if ($response->status() === 429) {
                return ['status' => self::STATUS_DEGRADED];
            }

            return $response->status() >= 500
                ? ['status' => self::STATUS_MAJOR]
                : ['status' => self::STATUS_PARTIAL];
        } catch (Throwable $e) {
            Log::warning('Status check failed: lenco', ['error' => class_basename($e)]);
            return ['status' => self::STATUS_MAJOR];
        }
    }

    /**
     * Operator-specific checks never send money. Optional resolve probe only when a
     * dedicated status phone is configured; otherwise inherit Lenco gateway health.
     *
     * @return array{status: string}
     */
    /**
     * @param  array{status: string}  $lencoStatus
     * @return array{status: string}
     */
    private function checkMobileMoneyOperator(string $operator, array $lencoStatus): array
    {
        if ($lencoStatus['status'] !== self::STATUS_OPERATIONAL) {
            return $lencoStatus;
        }

        $phone = $operator === 'mtn'
            ? config('services.status.mtn_probe_phone')
            : config('services.status.airtel_probe_phone');

        if (!is_string($phone) || trim($phone) === '') {
            // Gateway is reachable; operator rail is not live-probed without a dedicated MSISDN.
            return ['status' => self::STATUS_OPERATIONAL];
        }

        try {
            app(LencoMobileMoneyService::class)->resolve($phone, $operator);

            return ['status' => self::STATUS_OPERATIONAL];
        } catch (\RuntimeException) {
            // Unregistered probe number still proves the operator resolve path is responding.
            return ['status' => self::STATUS_OPERATIONAL];
        } catch (\InvalidArgumentException) {
            return ['status' => self::STATUS_DEGRADED];
        } catch (Throwable $e) {
            Log::warning('Status check failed: mobile money operator', [
                'operator' => $operator,
                'error' => class_basename($e),
            ]);

            return ['status' => self::STATUS_PARTIAL];
        }
    }

    /**
     * @param  list<string>  $statuses
     */
    private function aggregateStatus(array $statuses): string
    {
        if ($statuses === []) {
            return self::STATUS_MAJOR;
        }

        $counts = array_count_values($statuses);
        $total = count($statuses);
        $major = $counts[self::STATUS_MAJOR] ?? 0;
        $partial = $counts[self::STATUS_PARTIAL] ?? 0;
        $degraded = $counts[self::STATUS_DEGRADED] ?? 0;

        if ($major === $total) {
            return self::STATUS_MAJOR;
        }

        if ($major > 0 || $partial > 0) {
            return ($major + $partial) >= (int) ceil($total / 2)
                ? self::STATUS_MAJOR
                : self::STATUS_PARTIAL;
        }

        if ($degraded > 0) {
            return self::STATUS_DEGRADED;
        }

        return self::STATUS_OPERATIONAL;
    }

    private function recordCheck(string $serviceKey, string $status, Carbon $checkedAt): void
    {
        try {
            ServiceStatusCheck::create([
                'service_key' => $serviceKey,
                'status' => $status,
                'checked_at' => $checkedAt,
            ]);

            ServiceStatusCheck::query()
                ->where('checked_at', '<', now()->subDays(8))
                ->limit(500)
                ->delete();
        } catch (Throwable $e) {
            Log::warning('Unable to persist service status check', [
                'service' => $serviceKey,
                'error' => class_basename($e),
            ]);
        }
    }

    private function uptimePercentage(string $serviceKey, int $hours): ?float
    {
        try {
            $since = now()->subHours($hours);
            $total = ServiceStatusCheck::query()
                ->where('service_key', $serviceKey)
                ->where('checked_at', '>=', $since)
                ->count();

            if ($total === 0) {
                return null;
            }

            $healthy = ServiceStatusCheck::query()
                ->where('service_key', $serviceKey)
                ->where('checked_at', '>=', $since)
                ->where('status', self::STATUS_OPERATIONAL)
                ->count();

            return round(($healthy / $total) * 100, 2);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $services
     */
    private function syncAutoIncident(string $overall, array $services, Carbon $checkedAt): void
    {
        try {
            $open = ServiceIncident::query()
                ->whereNull('resolved_at')
                ->where('title', 'Automated platform health alert')
                ->latest('started_at')
                ->first();

            $affected = collect($services)
                ->filter(fn (array $service) => ($service['status'] ?? '') !== self::STATUS_OPERATIONAL)
                ->pluck('id')
                ->values()
                ->all();

            if (in_array($overall, [self::STATUS_PARTIAL, self::STATUS_MAJOR], true)) {
                if (!$open) {
                    ServiceIncident::create([
                        'title' => 'Automated platform health alert',
                        'status' => 'investigating',
                        'impact' => $overall,
                        'affected_services' => $affected,
                        'message' => 'One or more Bit2Kwacha services reported an outage during automated health checks. No sensitive details are published on this page.',
                        'started_at' => $checkedAt,
                    ]);
                } else {
                    $open->update([
                        'impact' => $overall,
                        'affected_services' => $affected,
                        'status' => 'investigating',
                    ]);
                }

                return;
            }

            if ($open) {
                $open->update([
                    'status' => 'resolved',
                    'resolved_at' => $checkedAt,
                    'message' => 'Automated checks recovered. Services are reporting healthy again.',
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('Unable to sync automated status incident', [
                'error' => class_basename($e),
            ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function incidentHistory(): array
    {
        try {
            return ServiceIncident::query()
                ->orderByDesc('started_at')
                ->limit(20)
                ->get()
                ->map(function (ServiceIncident $incident) {
                    return [
                        'id' => $incident->id,
                        'title' => $incident->title,
                        'status' => $incident->status,
                        'impact' => $incident->impact,
                        'affected_services' => $incident->affected_services ?? [],
                        'message' => $incident->message,
                        'started_at' => optional($incident->started_at)?->utc()->toIso8601String(),
                        'resolved_at' => optional($incident->resolved_at)?->utc()->toIso8601String(),
                    ];
                })
                ->all();
        } catch (Throwable) {
            return [];
        }
    }
}
