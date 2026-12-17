<?php

namespace App\Http\Controllers;

use App\Models\AirtimePurchase;
use App\Services\AfricasTalkingService;
use App\Services\BitcoinPricingService;
use App\Services\MalawianMobileNumber;
use App\Services\OpenNodeService;
use App\Services\ZambianMobileNumber;
use App\Support\LogSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class AirtimeController extends Controller
{
    private const SUPPORTED_CURRENCIES = ['ZMW', 'MWK'];

    /**
     * Read-only Africa's Talking float check used by clients before invoice generation.
     */
    public function checkBalance(Request $request, AfricasTalkingService $africastalking)
    {
        $validated = $request->validate([
            'amount_kwacha' => 'nullable|numeric|min:0',
            'currency' => 'nullable|string|in:ZMW,MWK,zmw,mwk',
        ]);

        $currency = strtoupper((string) ($validated['currency'] ?? 'ZMW'));
        $requiredAmount = isset($validated['amount_kwacha']) ? (float) $validated['amount_kwacha'] : null;
        $result = $this->checkAtBalance($africastalking, $requiredAmount, $currency);

        $statusCode = $result['status'] === 'success' ? 200 : 503;

        return response()->json($result, $statusCode);
    }

    /**
     * @return array<string, mixed>
     */
    public function checkAtBalance(
        AfricasTalkingService $africastalking,
        ?float $requiredAmount = null,
        string $currency = 'ZMW'
    ): array {
        $currency = strtoupper($currency);
        if (!in_array($currency, self::SUPPORTED_CURRENCIES, true)) {
            $currency = 'ZMW';
        }

        if (!config('services.balance_check.enabled', true)) {
            $result = [
                'status' => 'success',
                'balance_check_skipped' => true,
                'currency' => $currency,
            ];

            if ($requiredAmount !== null) {
                $result['sufficient'] = true;
                $result['required_amount'] = round($requiredAmount, 2);
            }

            return $result;
        }

        $balance = $africastalking->getAccountBalance($currency);
        if (!($balance['success'] ?? false)) {
            Log::warning('Airtime balance check failed', [
                'requested_currency' => $currency,
                'message' => $balance['message'] ?? null,
                'raw_balance' => $balance['raw_balance'] ?? null,
                'at_payload' => $balance['at_payload'] ?? null,
                'at_http_status' => $balance['at_http_status'] ?? null,
            ]);

            return [
                'status' => 'error',
                'message' => $balance['message'] ?? 'Unable to verify airtime stock right now. Please try again later.',
                'raw_balance' => $balance['raw_balance'] ?? null,
                'at_payload' => $balance['at_payload'] ?? null,
            ];
        }

        $available = round((float) ($balance['available_balance'] ?? 0), 4);
        $balanceCurrency = strtoupper((string) ($balance['currency'] ?? $currency));
        $rawBalance = $balance['raw_balance'] ?? null;

        Log::info('Airtime balance check result', [
            'requested_currency' => $currency,
            'reported_currency' => $balanceCurrency,
            'available_balance' => $available,
            'raw_balance' => $rawBalance,
            'at_username' => $balance['at_username'] ?? null,
            'at_country' => $balance['at_country'] ?? null,
            'at_payload' => $balance['at_payload'] ?? null,
        ]);

        if ($balanceCurrency !== $currency) {
            return [
                'status' => 'error',
                'currency' => $balanceCurrency,
                'requested_currency' => $currency,
                'raw_balance' => $rawBalance,
                'at_payload' => $balance['at_payload'] ?? null,
                'at_username' => $balance['at_username'] ?? null,
                'message' => sprintf(
                    'Airtime stock for %s could not be verified (provider reported %s). Please try again later.',
                    $currency,
                    $balanceCurrency
                ),
            ];
        }

        $result = [
            'status' => 'success',
            'available_balance' => $available,
            'currency' => $balanceCurrency,
            'raw_balance' => $rawBalance,
        ];

        if ($requiredAmount !== null) {
            $required = round($requiredAmount, 2);
            $sufficient = $available + 0.0001 >= $required;
            $result['sufficient'] = $sufficient;
            $result['required_amount'] = $required;

            if (!$sufficient) {
                // Floor to 2dp so the suggested max never exceeds true available stock.
                $displayMax = number_format(floor($available * 100) / 100, 2, '.', '');
                $result['insufficient_airtime_balance'] = true;
                $result['message'] = sprintf(
                    'Please buy not more than %s %s',
                    $displayMax,
                    $balanceCurrency
                );
            }
        }

        return $result;
    }

    public function generateInvoice(
        Request $request,
        BitcoinPricingService $pricing,
        AfricasTalkingService $africastalking
    ) {
        try {
            $data = $request->validate([
                'phone' => 'required|string|max:20',
                'amount_kwacha' => 'required|numeric|min:0.01',
                'currency' => 'nullable|string|in:ZMW,MWK,zmw,mwk',
                'amount_sats' => 'nullable|numeric|min:1',
                'amount_btc' => 'nullable|numeric|min:0',
                'total_sats' => 'nullable|numeric|min:1',
            ]);

            $currency = strtoupper((string) ($data['currency'] ?? 'ZMW'));
            if (!in_array($currency, self::SUPPORTED_CURRENCIES, true)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unsupported airtime currency. Use ZMW or MWK.',
                ], 422);
            }

            $normalizedPhone = $currency === 'MWK'
                ? MalawianMobileNumber::normalize($data['phone'])
                : ZambianMobileNumber::normalize($data['phone']);

            $serverCalc = $pricing->calculateAirtimeFromKwacha((float) $data['amount_kwacha'], null, $currency);

            if (isset($data['total_sats']) && (float) $data['total_sats'] < ($serverCalc['total_sats'] * 0.95)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invoice satoshi total does not match current exchange rates. Please refresh and try again.',
                ], 422);
            }

            $floatCheck = $this->checkAtBalance($africastalking, (float) $serverCalc['amount_kwacha'], $currency);
            if (($floatCheck['status'] ?? '') !== 'success' || ($floatCheck['sufficient'] ?? true) === false) {
                return response()->json([
                    'status' => 'error',
                    'insufficient_airtime_balance' => (bool) ($floatCheck['insufficient_airtime_balance'] ?? false),
                    'available_balance' => $floatCheck['available_balance'] ?? null,
                    'currency' => $floatCheck['currency'] ?? $currency,
                    'message' => $floatCheck['message']
                        ?? 'Unable to verify airtime stock right now. Please try again later.',
                ], !empty($floatCheck['insufficient_airtime_balance']) ? 422 : 503);
            }

            $apiKey = config('services.opennode.api_key');
            $callbackUrl = config('services.opennode.airtime');

            if (!$apiKey) {
                Log::error('OpenNode configuration missing for airtime purchase');
                return response()->json([
                    'status' => 'error',
                    'message' => 'Payment gateway configuration error. Please contact support.',
                ], 500);
            }

            if (!$callbackUrl) {
                Log::error('OpenNode airtime webhook URL is not configured');
                return response()->json([
                    'status' => 'error',
                    'message' => 'Airtime payment webhook is not configured. Please contact support.',
                ], 500);
            }

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(15)->post(OpenNodeService::chargesUrl(), OpenNodeService::chargePayload([
                'amount' => (int) $serverCalc['total_sats'],
                'description' => sprintf(
                    'Airtime purchase (%s) - %s',
                    $currency,
                    LogSanitizer::maskPhone($normalizedPhone)
                ),
                'customer_name' => 'Customer',
                'customer_email' => 'customer@bitkwik.com',
                'order_id' => 'airtime_' . Str::uuid()->toString(),
            ], $callbackUrl));

            if (!$response->successful()) {
                Log::error('OpenNode airtime invoice generation failed', ['http_status' => $response->status()]);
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

                $qrCodeFileName = 'airtime_' . Str::uuid()->toString() . '.png';
                file_put_contents($qrCodeDir . '/' . $qrCodeFileName, $qrCodeImage);

                if ($processedLogoPath !== $logoPath && file_exists($processedLogoPath)) {
                    unlink($processedLogoPath);
                }
            } catch (\Throwable $qrEx) {
                Log::warning('Airtime QR code generation failed (non-fatal)', ['message' => $qrEx->getMessage()]);
            }

            AirtimePurchase::create([
                'user_id' => auth()->check() ? auth()->id() : null,
                'mobile_number' => $normalizedPhone,
                'amount_kwacha' => $serverCalc['amount_kwacha'],
                'currency' => $currency,
                'amount_sats' => $serverCalc['amount_sats'],
                'amount_btc' => $serverCalc['amount_btc'],
                'convenience_fee' => $serverCalc['conversion_fee'],
                'total_sats' => $serverCalc['total_sats'],
                'network_fee' => $serverCalc['network_fee'],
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
                'currency' => $currency,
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
            Log::error('Error generating airtime invoice', ['message' => $e->getMessage()]);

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
