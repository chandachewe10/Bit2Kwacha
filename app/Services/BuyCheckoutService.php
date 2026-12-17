<?php

namespace App\Services;

use App\Exceptions\MobileMoneyLookupException;
use App\Support\LightningInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BuyCheckoutService
{
    public const CHECKOUT_CACHE_PREFIX = 'buy_checkout:';
    public const CHECKOUT_TTL_SECONDS = 1800;

    public function __construct(
        private readonly LencoMobileMoneyService $lenco,
        private readonly BitcoinPricingService $pricing,
    ) {
    }

    /**
     * Validate buy input, resolve mobile-money recipient, and compute server pricing.
     *
     * @return array<string, mixed>|\Illuminate\Http\JsonResponse|\Illuminate\Http\Response
     */
    public function prepare(Request $request)
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'amount_kwacha' => ['required', 'numeric', 'min:1'],
            'lightning_invoice' => ['required', 'string', 'min:50', 'max:4000'],
            'name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:150'],
            'type' => ['nullable', 'in:buy'],
        ]);

        $lightningInvoice = LightningInvoice::normalize($validated['lightning_invoice']);

        try {
            $resolved = $this->lenco->resolve($validated['phone']);
        } catch (\InvalidArgumentException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        } catch (MobileMoneyLookupException $exception) {
            Log::warning('Mobile-money provider error before checkout', [
                'status_code' => $exception->getStatusCode(),
            ]);

            return $this->errorResponse($request, $exception->getMessage(), $exception->getStatusCode());
        } catch (\RuntimeException $exception) {
            return $this->errorResponse($request, $exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            Log::warning('Could not resolve mobile-money recipient before checkout', [
                'message' => $exception->getMessage(),
            ]);

            return $this->errorResponse(
                $request,
                'We could not verify this mobile-money number. Please check it and try again.',
                422
            );
        }

        $calculated = $this->pricing->calculateBuyFromKwacha((float) $validated['amount_kwacha']);

        $invoiceCheck = LightningInvoice::assertExactSats($lightningInvoice, (int) $calculated['amount_sats']);
        if (!($invoiceCheck['ok'] ?? false)) {
            throw ValidationException::withMessages([
                'lightning_invoice' => $invoiceCheck['message']
                    ?? ('Paste the exact Lightning invoice of ' . number_format((int) $calculated['amount_sats']) . ' sats.'),
            ]);
        }

        return array_merge($calculated, [
            'reference' => 'b2k-' . Str::uuid()->toString(),
            'phone' => $resolved['phone'],
            'recipient_name' => $resolved['account_name'],
            'operator' => $resolved['operator'],
            'name' => trim((string) ($validated['name'] ?? '')) ?: $resolved['account_name'],
            'email' => trim((string) ($validated['email'] ?? '')) ?: 'customer@bitkwik.com',
            'lightning_invoice' => $lightningInvoice,
            'type' => 'buy',
            'user_id' => auth()->check() ? auth()->id() : null,
        ]);
    }

    /**
     * Persist checkout payload under a short-lived token for browser handoff.
     *
     * @param  array<string, mixed>  $data
     */
    public function storeCheckout(array $data): string
    {
        $token = Str::uuid()->toString();
        Cache::put(self::CHECKOUT_CACHE_PREFIX . $token, $data, self::CHECKOUT_TTL_SECONDS);

        return $token;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function pullCheckout(string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || !Str::isUuid($token)) {
            return null;
        }

        $key = self::CHECKOUT_CACHE_PREFIX . $token;
        $data = Cache::pull($key);

        return is_array($data) ? $data : null;
    }

    public function checkoutUrl(string $token): string
    {
        return url('/subscription/payment?checkout=' . urlencode($token));
    }

    /**
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\Response
     */
    private function errorResponse(Request $request, string $message, int $status)
    {
        return $request->expectsJson()
            ? response()->json(['status' => 'error', 'message' => $message], $status)
            : response($message, $status);
    }
}
