<?php

namespace App\Http\Controllers\Lenco;

use App\Exceptions\MobileMoneyLookupException;
use App\Http\Controllers\Controller;
use App\Models\MobileToBitcoin;
use App\Services\BitcoinPricingService;
use App\Services\LencoMobileMoneyService;
use App\Services\OpenNodeService;
use App\Services\ZambianMobileNumber;
use App\Support\LogSanitizer;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class PaymentController extends Controller
{
    public function completeSubscription(
        Request $request,
        LencoMobileMoneyService $lenco,
        BitcoinPricingService $pricing
    ) {
        try {
            $paymentData = $request->has('payment_data')
                ? (is_array($request->input('payment_data'))
                    ? $request->input('payment_data')
                    : json_decode((string) $request->input('payment_data'), true))
                : [];

            if (!is_array($paymentData)) {
                $paymentData = [];
            }

            $sessionData = session()->get('pending_transaction_data', []);

            // Ownership guard if session originated from an authenticated user
            if (is_array($sessionData) && !empty($sessionData['user_id'])) {
                if (!auth()->check() || (int) auth()->id() !== (int) $sessionData['user_id']) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unauthorized transaction access.',
                    ], 403);
                }
            }

            $reference = $request->input('reference')
                ?? $paymentData['reference']
                ?? $paymentData['lencoReference']
                ?? null;

            if (!is_string($reference) || trim($reference) === '') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'A valid Lenco payment reference is required.',
                ], 422);
            }

            $reference = trim($reference);

            if (!empty($sessionData['reference']) && $sessionData['reference'] !== $reference) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Payment reference does not match active checkout session.',
                ], 422);
            }

            // Serialize concurrent attempts for the same Lenco reference
            $lock = Cache::lock('lenco:redeem:' . sha1($reference), 30);
            if (!$lock->get()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This payment is currently being processed. Please wait.',
                ], 409);
            }

            try {
                if (MobileToBitcoin::where('external_id', $reference)->exists()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'This payment reference has already been processed.',
                    ], 409);
                }

                // Server-side Lenco verification (never trust client-reported payment success or amount)
                $collection = $lenco->verifyCollection($reference);
                $collectionStatus = strtolower((string) ($collection['status'] ?? ''));

                if (!in_array($collectionStatus, ['successful', 'settled'], true)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Payment has not been confirmed by Lenco yet.',
                    ], 422);
                }

                $currency = strtoupper((string) ($collection['currency'] ?? 'ZMW'));
                if ($currency !== 'ZMW') {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unsupported payment currency.',
                    ], 422);
                }

                $verifiedTotalZmw = (float) ($collection['amount'] ?? 0);
                if ($verifiedTotalZmw < 1) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Verified payment amount is below the minimum purchase limit.',
                    ], 422);
                }

                if (!empty($sessionData['total_amount']) && $verifiedTotalZmw + 0.01 < (float) $sessionData['total_amount']) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Paid amount does not cover the order total.',
                    ], 422);
                }

                // Also guard against replay via Lenco's internal lencoReference if distinct
                $lencoReference = !empty($collection['lencoReference']) ? (string) $collection['lencoReference'] : null;
                if ($lencoReference && $lencoReference !== $reference && MobileToBitcoin::where('external_id', $lencoReference)->exists()) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'This payment reference has already been processed.',
                    ], 409);
                }

                $calculated = $pricing->calculateBuyFromVerifiedTotal($verifiedTotalZmw);
                if ($calculated['amount_sats'] < 1) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Calculated satoshi amount is below minimum withdrawal limit.',
                    ], 422);
                }

                $customerEmail = $request->input('email')
                    ?? $paymentData['customer']['email']
                    ?? $sessionData['email']
                    ?? 'customer@bitkwik.com';
                $rawPhone = (string) ($request->input('phone')
                    ?? ($collection['mobileMoneyDetails']['phone'] ?? null)
                    ?? ($paymentData['customer']['phone'] ?? null)
                    ?? ($sessionData['phone'] ?? ''));

                $phone = '';
                if ($rawPhone !== '') {
                    try {
                        $phone = ZambianMobileNumber::normalize($rawPhone);
                    } catch (\InvalidArgumentException) {
                        $phone = preg_replace('/[^0-9+]/', '', $rawPhone) ?: '';
                    }
                }

                $withdrawalApiKey = config('services.opennode.api_key_withdrawal');
                $withdrawalCallback = config('services.opennode.withdrawal');
                if (!$withdrawalApiKey || !$withdrawalCallback) {
                    Log::error('OpenNode withdrawal configuration missing');
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Bitcoin withdrawal service is not configured. Please contact support.',
                    ], 500);
                }

                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $withdrawalApiKey,
                    'Content-Type' => 'application/json',
                ])->timeout(15)->post(OpenNodeService::withdrawalUrl('/lnurl-withdrawal'), [
                    'min_amt' => max(1, min(50, (int) $calculated['amount_sats'])),
                    'max_amt' => (int) $calculated['amount_sats'],
                    'callback_url' => $withdrawalCallback,
                    'external_id' => $reference,
                    'expiry_date' => time() + (30 * 60),
                    'description' => 'Mobile to Bitcoin Transaction',
                ]);

                if (!$response->successful()) {
                    Log::error('OpenNode withdrawal failed', [
                        'http_status' => $response->status(),
                        'reference' => $reference,
                    ]);
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unable to create Bitcoin withdrawal. Please contact support with your payment reference.',
                    ], 502);
                }

                $data = $response->json()['data'] ?? [];
                $checkingId = $data['id'] ?? null;
                $lnurl = $data['lnurl'] ?? null;

                if (!$checkingId || !$lnurl) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unable to create Bitcoin withdrawal. Please contact support.',
                    ], 502);
                }

                $qrCodeFileName = null;
                try {
                    $logoPath = public_path('ui/css/assets/img/logo.png');
                    $processedLogoPath = $this->addRoundedCorners($logoPath);

                    $qrCodeImage = QrCode::format('png')
                        ->size(300)
                        ->merge($processedLogoPath, .17, true)
                        ->generate($lnurl);

                    $qrCodeDir = public_path('images/qrcodes');
                    if (!file_exists($qrCodeDir)) {
                        mkdir($qrCodeDir, 0755, true);
                    }

                    $qrCodeFileName = 'mobileMoneyToBitcoin_' . Str::uuid()->toString() . '.png';
                    file_put_contents($qrCodeDir . '/' . $qrCodeFileName, $qrCodeImage);

                    if ($processedLogoPath !== $logoPath && file_exists($processedLogoPath)) {
                        unlink($processedLogoPath);
                    }
                } catch (\Throwable $qrEx) {
                    Log::warning('Buy QR code generation failed (non-fatal)', ['message' => $qrEx->getMessage()]);
                }

                DB::transaction(function () use ($checkingId, $calculated, $phone, $reference, $qrCodeFileName, $lnurl, $sessionData) {
                    if (MobileToBitcoin::where('external_id', $reference)->lockForUpdate()->exists()) {
                        throw new \RuntimeException('DUPLICATE_REFERENCE');
                    }

                    MobileToBitcoin::create([
                        'user_id' => auth()->check() ? auth()->id() : ($sessionData['user_id'] ?? null),
                        'checking_id' => $checkingId,
                        'external_id' => $reference,
                        'amount_kwacha' => $calculated['amount_kwacha'],
                        'amount_sats' => $calculated['amount_sats'],
                        'amount_btc' => $calculated['amount_btc'],
                        'total_sats' => $calculated['amount_sats'],
                        'phone_number' => $phone,
                        'convenience_fee' => $calculated['conversion_fee'],
                        'network_fee' => $calculated['network_fee'],
                        'lnurl' => $lnurl,
                        'qr_code_path' => $qrCodeFileName,
                        'payment_status' => 'paid',
                        'is_used' => false,
                    ]);
                });

                session()->forget('pending_transaction_data');

                Log::info('Buy Bitcoin LNURL withdrawal created', [
                    'checking_id' => $checkingId,
                    'reference' => $reference,
                    'phone' => LogSanitizer::maskPhone($phone),
                    'amount_sats' => $calculated['amount_sats'],
                ]);

                return response()->json([
                    'status' => 'success',
                    'lnurl' => $lnurl,
                    'qr_code_path' => $qrCodeFileName,
                    'qr_code_url' => $qrCodeFileName ? asset('images/qrcodes/' . $qrCodeFileName) : null,
                    'checking_id' => $checkingId,
                    'amount_sats' => $calculated['amount_sats'],
                    'message' => 'Payment verified successfully. Please scan the QR code to receive your Bitcoin.',
                ]);
            } finally {
                $lock->release();
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        } catch (MobileMoneyLookupException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            $isUniqueViolation = ($sqlState === '23000' && in_array($driverCode, [19, 1062], true))
                || str_contains(strtolower($e->getMessage()), 'unique');

            if ($isUniqueViolation) {
                Log::warning('Duplicate payment reference blocked at database level');
                return response()->json([
                    'status' => 'error',
                    'message' => 'This payment reference has already been processed.',
                ], 409);
            }

            Log::error('Database error in completeSubscription', ['message' => $e->getMessage()]);
            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred while processing your payment.',
            ], 500);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'DUPLICATE_REFERENCE') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This payment reference has already been processed.',
                ], 409);
            }

            Log::error('Runtime error in completeSubscription', ['message' => $e->getMessage()]);
            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred while processing your payment.',
            ], 500);
        } catch (\Throwable $e) {
            Log::error('Error in completeSubscription', ['message' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred while processing your payment.',
            ], 500);
        }
    }

    private function addRoundedCorners($logoPath, $radius = 20)
    {
        if (!file_exists($logoPath) || !function_exists('imagecreatefrompng')) {
            return $logoPath;
        }

        $image = imagecreatefrompng($logoPath);
        if (!$image) {
            return $logoPath;
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        $width = imagesx($image);
        $height = imagesy($image);
        $radius = min($radius, $width / 2, $height / 2);

        for ($x = 0; $x < $width; $x++) {
            for ($y = 0; $y < $height; $y++) {
                $inCorner = false;

                if ($x < $radius && $y < $radius) {
                    $distance = sqrt(($radius - $x) ** 2 + ($radius - $y) ** 2);
                    $inCorner = $distance > $radius;
                } elseif ($x >= $width - $radius && $y < $radius) {
                    $distance = sqrt(($x - ($width - $radius)) ** 2 + ($radius - $y) ** 2);
                    $inCorner = $distance > $radius;
                } elseif ($x < $radius && $y >= $height - $radius) {
                    $distance = sqrt(($radius - $x) ** 2 + ($y - ($height - $radius)) ** 2);
                    $inCorner = $distance > $radius;
                } elseif ($x >= $width - $radius && $y >= $height - $radius) {
                    $distance = sqrt(($x - ($width - $radius)) ** 2 + ($y - ($height - $radius)) ** 2);
                    $inCorner = $distance > $radius;
                }

                if ($inCorner) {
                    $transparent = imagecolorallocatealpha($image, 255, 255, 255, 127);
                    imagesetpixel($image, $x, $y, $transparent);
                }
            }
        }

        $tempPath = sys_get_temp_dir() . '/logo_rounded_' . Str::uuid()->toString() . '.png';
        imagepng($image, $tempPath);
        imagedestroy($image);

        return $tempPath;
    }
}
