<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class WebhookIpBanService
{
    public const DEFAULT_MINUTES = 30;

    public function cacheKey(string $ip): string
    {
        return 'webhook:ipban:' . sha1($ip);
    }

    public function isBanned(?string $ip): bool
    {
        if (!$ip || trim($ip) === '') {
            return false;
        }

        return Cache::has($this->cacheKey($ip));
    }

    public function ban(?string $ip, int $minutes = self::DEFAULT_MINUTES): void
    {
        if (!$ip || trim($ip) === '') {
            return;
        }

        $minutes = max(1, $minutes);
        $expiresAt = now()->addMinutes($minutes);

        Cache::put($this->cacheKey($ip), [
            'banned_at' => now()->toIso8601String(),
            'expires_at' => $expiresAt->toIso8601String(),
        ], $expiresAt);

        Log::warning('Blocked webhook source IP after invalid or missing signature', [
            'ip' => $ip,
            'minutes' => $minutes,
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }

    public function banRequest(Request $request, int $minutes = self::DEFAULT_MINUTES): void
    {
        $this->ban($request->ip(), $minutes);
    }

    public function clear(?string $ip): void
    {
        if (!$ip || trim($ip) === '') {
            return;
        }

        Cache::forget($this->cacheKey($ip));
    }
}
