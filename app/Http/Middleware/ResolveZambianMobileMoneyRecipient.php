<?php

namespace App\Http\Middleware;

use App\Exceptions\MobileMoneyLookupException;
use App\Services\LencoMobileMoneyService;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class ResolveZambianMobileMoneyRecipient
{
    public function __construct(private LencoMobileMoneyService $lenco)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $operator = $request->input('operator');
        if (is_string($operator) && trim($operator) !== '') {
            $operator = strtolower(trim($operator));
        } else {
            $operator = null;
        }

        try {
            $resolved = $this->lenco->resolve((string) $request->input('phone', ''), $operator);
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'status' => 'error',
                'message' => $exception->getMessage(),
            ], 422);
        } catch (MobileMoneyLookupException $exception) {
            return response()->json([
                'status' => 'error',
                'message' => $exception->getMessage(),
            ], $exception->getStatusCode());
        } catch (RuntimeException $exception) {
            return response()->json([
                'status' => 'error',
                'message' => $exception->getMessage(),
            ], 422);
        } catch (\Throwable) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unable to verify this mobile-money number right now. Please try again.',
            ], 502);
        }

        $request->merge([
            'phone' => $resolved['phone'],
            'recipient_name' => $resolved['account_name'],
            'operator' => $resolved['operator'],
        ]);

        return $next($request);
    }
}
