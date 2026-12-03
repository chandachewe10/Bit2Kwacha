<?php

namespace App\Http\Controllers;

use App\Models\BitCoinToMobileMoney;
use App\Services\BitcoinPricingService;
use App\Services\OpenNodeService;
use App\Services\ZambianMobileNumber;
use App\Support\LogSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class SellBitcoinController extends Controller
{
    /**
     * Check Lenco wallet balance to ensure enough ZMW float when CHECK_BALANCE is enabled.
     *
     * @param float|null $requiredAmount
     * @return array
     */
    public function checkLencoFloat($requiredAmount = null)
    {
        if (!config('services.balance_check.enabled', true)) {
            $result = [
                'status' => 'success',
                'balance_check_skipped' => true,
                'currency' => 'ZMW',
            ];

            if ($requiredAmount !== null) {
                $result['sufficient'] = true;
                $result['required_amount'] = (float) $requiredAmount;
            }

            return $result;
        }

        try {
            $token = config('services.lenco.token');
            $walletUuid = config('services.lenco.wallet_uuid');
            $baseUri = rtrim((string) config('services.lenco.base_uri'), '/');

            if (!$token || !$walletUuid || !$baseUri) {
                Log::error('Lenco configuration missing for balance check');
                return [
                    'status' => 'error',
                    'message' => 'Float check service not configured. Please contact support.',
                ];
            }

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ])->timeout(12)->get("{$baseUri}/accounts/{$walletUuid}/balance");

            if (!$response->successful()) {
                Log::error('Lenco balance API error', ['http_status' => $response->status()]);
                return [
                    'status' => 'error',
                    'message' => 'Unable to verify available float. Please try again later.',
                ];
            }

            $data = $response->json();

            if (!is_array($data) || !($data['status'] ?? false)) {
                Log::error('Lenco balance API returned unsuccessful status');
                return [
                    'status' => 'error',
                    'message' => 'Unable to verify available float. Please try again later.',
                ];
            }

            $availableBalance = (float) ($data['data']['availableBalance'] ?? 0);
            $currency = $data['data']['currency'] ?? 'ZMW';

            $result = [
                'status' => 'success',
                'available_balance' => $availableBalance,
                'currency' => $currency,
            ];

            if ($requiredAmount !== null) {
                $result['sufficient'] = $availableBalance >= (float) $requiredAmount;
                $result['required_amount'] = (float) $requiredAmount;
            }

            return $result;
        } catch (\Throwable $e) {
            Log::error('Error checking Lenco balance', ['message' => $e->getMessage()]);
            return [
                'status' => 'error',
                'message' => 'An error occurred while checking float. Please try again later.',
            ];
        }
    }

    /**
     * API endpoint to check Lenco float balance (for client-side pre-check)
     */
    public function checkFloat(Request $request)
    {
        $validated = $request->validate([
            'amount_kwacha' => 'nullable|numeric|min:0',
        ]);

        $requiredAmount = isset($validated['amount_kwacha']) ? (float) $validated['amount_kwacha'] : null;
        $result = $this->checkLencoFloat($requiredAmount);

        $statusCode = $result['status'] === 'success' ? 200 : 503;
        return response()->json($result, $statusCode);
    }

    public function generateInvoice(Request $request, BitcoinPricingService $pricing)
    {
        try {
            $data = $request->validate([
                'phone' => 'required|string|max:20',
                'amount_sats' => 'required|numeric|min:500',
                'amount_btc' => 'nullable|numeric|min:0',
                'amount_kwacha' => 'nullable|numeric|min:0',
                'conversion_fee' => 'nullable|numeric|min:0',
                'total_sats' => 'nullable|numeric|min:500',
                'network_fee' => 'nullable|numeric|min:0',
                'recipient_name' => 'nullable|string|max:120',
            ]);

            $normalizedPhone = ZambianMobileNumber::normalize($data['phone']);
            $serverCalc = $pricing->calculateSellFromSats((float) $data['amount_sats']);

            // Reject client payloads whose kwacha/total_sats diverge significantly from server pricing
            if (isset($data['amount_kwacha']) && (float) $data['amount_kwacha'] > ($serverCalc['amount_kwacha'] * 1.05 + 0.5)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Quoted payout amount does not match current exchange rates. Please refresh and try again.',
                ], 422);
            }

            if (isset($data['total_sats']) && (float) $data['total_sats'] < ($serverCalc['total_sats'] * 0.95)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invoice satoshi total does not match required rate and fees. Please refresh and try again.',
                ], 422);
            }

            // Check Lenco wallet float before proceeding (honors CHECK_BALANCE setting)
            $floatCheck = $this->checkLencoFloat($serverCalc['amount_kwacha']);

            if ($floatCheck['status'] !== 'success') {
                return response()->json([
                    'status' => 'error',
                    'message' => $floatCheck['message'] ?? 'Unable to verify float. Please try again later.',
                ], 503);
            }

            if (!($floatCheck['sufficient'] ?? false)) {
                Log::warning('Insufficient Lenco float for sell', [
                    'required_zmw' => $serverCalc['amount_kwacha'],
                    'available_zmw' => $floatCheck['available_balance'] ?? 0,
                ]);
                return response()->json([
                    'status' => 'error',
                    'message' => "We've temporarily run out of float. Please try again later or contact support.",
                    'insufficient_float' => true,
                ], 200);
            }

            $apiKey = config('services.opennode.api_key');
            $baseUri = config('services.opennode.base_uri');
            $callbackUrl = config('services.opennode.mobile_money');

            if (!$apiKey || !$baseUri || !$callbackUrl) {
                Log::error('OpenNode configuration missing for sell invoice');
                return response()->json([
                    'status' => 'error',
                    'message' => 'Payment gateway configuration error. Please contact support.',
                ], 500);
            }

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(15)->post(OpenNodeService::chargesUrl(), OpenNodeService::chargePayload([
                'amount' => (int) $serverCalc['total_sats'],
                'description' => 'Bitcoin to Kwacha - ' . LogSanitizer::maskPhone($normalizedPhone),
                'customer_name' => $data['recipient_name'] ?? 'Customer',
                'customer_email' => 'customer@bitkwik.com',
                'order_id' => 'sell_' . Str::uuid()->toString(),
            ], $callbackUrl));

            if (!$response->successful()) {
                Log::error('OpenNode invoice generation failed', ['http_status' => $response->status()]);
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to generate invoice. Please try again.',
                ], 502);
            }

            $json = $response->json()['data'] ?? [];
            $bolt11 = $json['lightning_invoice']['payreq'] ?? null;
            $checkingId = $json['id'] ?? null;

            if (!$bolt11 || !$checkingId) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invoice generation failed. Please try again.',
                ], 502);
            }

            $qrCodeFileName = null;
            try {
                $logoPath = public_path('ui/css/assets/img/logo.png');
                $processedLogoPath = $this->addRoundedCorners($logoPath);

                $qrCodeImage = QrCode::format('png')
                    ->size(400)
                    ->merge($processedLogoPath, .17, true)
                    ->generate($bolt11);
                $qrCodeDir = public_path('images/qrcodes');

                if (!file_exists($qrCodeDir)) {
                    mkdir($qrCodeDir, 0755, true);
                }

                $qrCodeFileName = 'sell_bitcoin_' . Str::uuid()->toString() . '.png';
                file_put_contents($qrCodeDir . '/' . $qrCodeFileName, $qrCodeImage);

                if ($processedLogoPath !== $logoPath && file_exists($processedLogoPath)) {
                    unlink($processedLogoPath);
                }
            } catch (\Throwable $qrEx) {
                Log::warning('Sell QR code generation failed (non-fatal)', ['message' => $qrEx->getMessage()]);
            }

            BitCoinToMobileMoney::create([
                'user_id' => auth()->check() ? auth()->id() : null,
                'amount_kwacha' => $serverCalc['amount_kwacha'],
                'amount_sats' => $serverCalc['amount_sats'],
                'amount_btc' => $serverCalc['amount_btc'],
                'network_fee' => $serverCalc['network_fee'],
                'total_sats' => $serverCalc['total_sats'],
                'mobile_number' => $normalizedPhone,
                'convenience_fee' => $serverCalc['conversion_fee'],
                'customer_name' => $data['recipient_name'] ?? 'Customer',
                'customer_phone' => $normalizedPhone,
                'delivery_email' => 'customer@bitkwik.com',
                'qr_code_path' => $qrCodeFileName,
                'lightning_invoice_address' => $bolt11,
                'checking_id' => $checkingId,
                'checkout_url' => $json['hosted_checkout_url'] ?? null,
                'payment_status' => 'pending',
            ]);

            return response()->json([
                'status' => 'success',
                'bolt11' => $bolt11,
                'qr_code_path' => $qrCodeFileName,
                'qr_code_url' => $qrCodeFileName ? asset('images/qrcodes/' . $qrCodeFileName) : null,
                'checking_id' => $checkingId,
                'amount_kwacha' => $serverCalc['amount_kwacha'],
                'amount_sats' => $serverCalc['amount_sats'],
                'total_sats' => $serverCalc['total_sats'],
                'message' => 'Invoice generated successfully. Please scan the QR code to pay.',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed. Please check your input.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error generating sell invoice', ['message' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred. Please try again.',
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
