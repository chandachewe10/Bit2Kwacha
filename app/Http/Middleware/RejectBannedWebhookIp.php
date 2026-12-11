<?php

namespace App\Http\Middleware;

use App\Services\WebhookIpBanService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class RejectBannedWebhookIp
{
    public function __construct(private readonly WebhookIpBanService $bans)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $ip = $request->ip();

        if ($this->bans->isBanned($ip)) {
            Log::warning('Rejected webhook request from temporarily blocked IP', [
                'ip' => $ip,
                'path' => $request->path(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Temporarily blocked due to invalid webhook signatures.',
            ], 403);
        }

        return $next($request);
    }
}
