<?php

namespace Tests\Feature;

use App\Models\AirtimePurchase;
use App\Models\BitCoinToBankAccount;
use App\Models\BitCoinToMobileMoney;
use App\Models\MobileToBitcoin;
use App\Services\WebhookIpBanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebhookSignatureAndReplayTest extends TestCase
{
    use RefreshDatabase;

    private string $openNodeKey = 'test_opennode_charge_key';
    private string $openNodeWithdrawalKey = 'test_opennode_withdrawal_key';
    private string $lencoToken = 'test_lenco_secret_token';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.opennode.api_key', $this->openNodeKey);
        Config::set('services.opennode.api_key_withdrawal', $this->openNodeWithdrawalKey);
        Config::set('services.lenco.token', $this->lencoToken);
        Config::set('services.lenco.base_uri', 'https://api.lenco.co/access/v2');
        Config::set('services.lenco.wallet_uuid', 'wallet-uuid-123');
        Config::set('services.lenco.webhook_hash_key', null);
        Config::set('services.africastalking.username', 'sandbox');
        Config::set('services.africastalking.api_key', 'at_test_key');
        Config::set('services.africastalking.base_uri', 'https://api.sandbox.africastalking.com/version1');
        Config::set('services.africastalking.zambia', [
            'username' => 'sandbox',
            'api_key' => 'at_test_key',
            'base_uri' => 'https://api.sandbox.africastalking.com/version1',
        ]);
        Config::set('services.africastalking.malawi', [
            'username' => 'sandbox_mw',
            'api_key' => 'at_test_mw_key',
            'base_uri' => 'https://api.sandbox.africastalking.com/version1',
        ]);
        Cache::flush();
    }

    public function test_invalid_webhook_signatures_are_rejected_across_all_endpoints(): void
    {
        Http::fake();

        $mobileTx = BitCoinToMobileMoney::create([
            'mobile_number' => '0961234567',
            'amount_kwacha' => 100,
            'amount_sats' => 4000,
            'convenience_fee' => 5,
            'checking_id' => 'charge_mobile_1',
            'payment_status' => 'unpaid',
        ]);

        $bankTx = BitCoinToBankAccount::create([
            'account_number' => '1234567890',
            'bank_name' => 'Zanaco',
            'bank_sort_code' => '010001',
            'amount_kwacha' => 250,
            'amount_sats' => 10000,
            'convenience_fee' => 10,
            'checking_id' => 'charge_bank_1',
            'payment_status' => 'unpaid',
        ]);

        $airtimeTx = AirtimePurchase::create([
            'mobile_number' => '0971234567',
            'amount_kwacha' => 20,
            'amount_sats' => 900,
            'convenience_fee' => 0,
            'checking_id' => 'charge_airtime_1',
            'payment_status' => 'unpaid',
        ]);

        $withdrawalTx = MobileToBitcoin::create([
            'phone_number' => '0951234567',
            'amount_kwacha' => 100,
            'amount_sats' => 4000,
            'convenience_fee' => 5,
            'external_id' => 'b2k-ref-1',
            'checking_id' => 'withdrawal_1',
            'is_used' => false,
        ]);

        $this->post('/api/confirm-bitcoin-to-mobile', [
            'id' => 'charge_mobile_1',
            'status' => 'paid',
            'hashed_order' => 'forged_signature',
        ])->assertStatus(401);
        Cache::flush();

        $this->post('/api/confirm-bitcoin-to-bank', [
            'id' => 'charge_bank_1',
            'status' => 'paid',
            'hashed_order' => str_repeat('0', 64),
        ])->assertStatus(401);
        Cache::flush();

        $this->post('/api/confirm-bitcoin-to-airtime', [
            'id' => 'charge_airtime_1',
            'status' => 'paid',
        ])->assertStatus(401);
        Cache::flush();

        // Using charge key instead of withdrawal key must fail
        $wrongKeySig = hash_hmac('sha256', 'withdrawal_1', $this->openNodeKey);
        $this->post('/api/confirm-mobile-to-bitcoin', [
            'id' => 'withdrawal_1',
            'status' => 'confirmed',
            'hashed_order' => $wrongKeySig,
        ])->assertStatus(401);
        Cache::flush();

        // Lenco webhook with tampered signature
        $lencoPayload = json_encode([
            'event' => 'transfer.successful',
            'data' => [
                'id' => 'tx-1',
                'reference' => 'b2k-mobile-' . $mobileTx->id,
                'status' => 'successful',
                'initiatedAt' => now()->toIso8601String(),
            ],
        ]);

        $this->call('POST', '/api/lenco/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LENCO_SIGNATURE' => 'forged_lenco_sig',
        ], $lencoPayload)->assertStatus(401);
        Cache::flush();

        // Lenco webhook where body was modified after valid signature
        $validKey = hash('sha256', $this->lencoToken);
        $originalBody = json_encode(['event' => 'transfer.successful', 'data' => ['reference' => 'b2k-mobile-' . $mobileTx->id, 'amount' => '100', 'initiatedAt' => now()->toIso8601String()]]);
        $tamperedBody = json_encode(['event' => 'transfer.successful', 'data' => ['reference' => 'b2k-mobile-' . $mobileTx->id, 'amount' => '999999', 'initiatedAt' => now()->toIso8601String()]]);
        $sigForOriginal = hash_hmac('sha512', $originalBody, $validKey);

        $this->call('POST', '/api/lenco/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LENCO_SIGNATURE' => $sigForOriginal,
        ], $tamperedBody)->assertStatus(401);

        $this->assertSame('unpaid', $mobileTx->fresh()->payment_status);
        $this->assertSame('unpaid', $bankTx->fresh()->payment_status);
        $this->assertSame('unpaid', $airtimeTx->fresh()->payment_status);
        $this->assertFalse((bool) $withdrawalTx->fresh()->is_used);
        Http::assertNothingSent();
    }

    public function test_invalid_webhook_signature_blocks_source_ip_for_thirty_minutes(): void
    {
        Http::fake();

        BitCoinToMobileMoney::create([
            'mobile_number' => '0961234567',
            'amount_kwacha' => 100,
            'amount_sats' => 4000,
            'convenience_fee' => 5,
            'checking_id' => 'charge_mobile_ban_1',
            'payment_status' => 'unpaid',
        ]);

        $this->post('/api/confirm-bitcoin-to-mobile', [
            'id' => 'charge_mobile_ban_1',
            'status' => 'paid',
            'hashed_order' => 'forged_signature',
        ])->assertStatus(401)
            ->assertJsonPath('message', 'Invalid webhook signature');

        $this->assertTrue(app(WebhookIpBanService::class)->isBanned('127.0.0.1'));

        // Even a later request with a valid-looking payload is blocked while banned.
        $validSig = hash_hmac('sha256', 'charge_mobile_ban_1', $this->openNodeKey);
        $this->post('/api/confirm-bitcoin-to-mobile', [
            'id' => 'charge_mobile_ban_1',
            'status' => 'paid',
            'hashed_order' => $validSig,
        ])->assertStatus(403)
            ->assertJsonPath('message', 'Temporarily blocked due to invalid webhook signatures.');

        // Ban also applies across other webhook endpoints.
        $this->post('/api/confirm-bitcoin-to-bank', [
            'id' => 'charge_bank_ban_1',
            'status' => 'paid',
            'hashed_order' => hash_hmac('sha256', 'charge_bank_ban_1', $this->openNodeKey),
        ])->assertStatus(403);

        Http::assertNothingSent();
    }

    public function test_valid_lenco_webhook_signature_updates_payout_status_and_rejects_stale_timestamps(): void
    {
        $mobileTx = BitCoinToMobileMoney::create([
            'mobile_number' => '0561234567',
            'amount_kwacha' => 150,
            'amount_sats' => 6000,
            'convenience_fee' => 5,
            'checking_id' => 'charge_mobile_lenco_1',
            'payment_status' => 'paid',
            'payout_status' => 'processing',
        ]);

        $hashKey = hash('sha256', $this->lencoToken);

        $stalePayload = json_encode([
            'event' => 'transfer.successful',
            'data' => [
                'id' => 'tr-stale',
                'reference' => 'b2k-mobile-' . $mobileTx->id,
                'status' => 'successful',
                'initiatedAt' => now()->subHours(30)->toIso8601String(),
            ],
        ]);
        $staleSig = hash_hmac('sha512', $stalePayload, $hashKey);

        $this->call('POST', '/api/lenco/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LENCO_SIGNATURE' => $staleSig,
        ], $stalePayload)->assertStatus(400);

        $freshPayload = json_encode([
            'event' => 'transfer.successful',
            'data' => [
                'id' => 'tr-fresh',
                'reference' => 'b2k-mobile-' . $mobileTx->id,
                'status' => 'successful',
                'initiatedAt' => now()->toIso8601String(),
            ],
        ]);
        $freshSig = hash_hmac('sha512', $freshPayload, $hashKey);

        $this->call('POST', '/api/lenco/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LENCO_SIGNATURE' => $freshSig,
        ], $freshPayload)->assertStatus(200);

        $this->assertSame('sent', $mobileTx->fresh()->payout_status);

        // A later failed event must not downgrade an already sent payout
        $downgradePayload = json_encode([
            'event' => 'transfer.failed',
            'data' => [
                'id' => 'tr-fresh',
                'reference' => 'b2k-mobile-' . $mobileTx->id,
                'status' => 'failed',
                'initiatedAt' => now()->toIso8601String(),
            ],
        ]);
        $downgradeSig = hash_hmac('sha512', $downgradePayload, $hashKey);

        $this->call('POST', '/api/lenco/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LENCO_SIGNATURE' => $downgradeSig,
        ], $downgradePayload)->assertStatus(200);

        $this->assertSame('sent', $mobileTx->fresh()->payout_status);
    }

    public function test_valid_opennode_webhook_signatures_and_duplicate_delivery_prevention(): void
    {
        Http::fake([
            'https://api.lenco.co/access/v2/transfers/mobile-money' => Http::response([
                'status' => true,
                'data' => ['id' => 'tr-mob-1', 'status' => 'pending'],
            ], 200),
            'https://api.lenco.co/access/v2/transfers/bank-account' => Http::response([
                'status' => true,
                'data' => ['id' => 'tr-bank-1', 'status' => 'pending'],
            ], 200),
            'https://api.sandbox.africastalking.com/version1/airtime/send' => Http::sequence()
                ->push([
                    'errorMessage' => 'None',
                    'responses' => [
                        ['status' => 'Sent', 'errorMessage' => 'None', 'requestId' => 'ATQid_1'],
                    ],
                ], 201)
                ->push([
                    'errorMessage' => 'None',
                    'responses' => [
                        ['status' => 'Sent', 'errorMessage' => 'None', 'requestId' => 'ATQid_mwk_1'],
                    ],
                ], 201),
        ]);

        // Use 056 prefix to verify payout operator mapping for new Zambian prefixes too
        $mobileTx = BitCoinToMobileMoney::create([
            'mobile_number' => '+260561234567',
            'amount_kwacha' => 120,
            'amount_sats' => 5000,
            'convenience_fee' => 5,
            'checking_id' => 'charge_mob_valid',
            'payment_status' => 'unpaid',
        ]);

        $mobileSig = hash_hmac('sha256', 'charge_mob_valid', $this->openNodeKey);

        // Non-paid status must not trigger payout
        $this->post('/api/confirm-bitcoin-to-mobile', [
            'id' => 'charge_mob_valid',
            'status' => 'processing',
            'hashed_order' => $mobileSig,
        ])->assertStatus(200);
        $this->assertSame('unpaid', $mobileTx->fresh()->payment_status);

        // First paid delivery -> triggers Lenco mobile money transfer once
        $this->post('/api/confirm-bitcoin-to-mobile', [
            'id' => 'charge_mob_valid',
            'status' => 'paid',
            'hashed_order' => $mobileSig,
        ])->assertStatus(200);
        $this->assertSame('paid', $mobileTx->fresh()->payment_status);

        // Duplicate paid delivery -> must NOT trigger a second transfer
        $this->post('/api/confirm-bitcoin-to-mobile', [
            'id' => 'charge_mob_valid',
            'status' => 'paid',
            'hashed_order' => $mobileSig,
        ])->assertStatus(200);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($mobileTx) {
            return $request->url() === 'https://api.lenco.co/access/v2/transfers/mobile-money'
                && $request['operator'] === 'mtn'
                && $request['phone'] === '0561234567'
                && $request['reference'] === 'b2k-mobile-' . $mobileTx->id;
        });

        // Bank payout endpoint verification + duplicate protection
        $bankTx = BitCoinToBankAccount::create([
            'account_number' => '1234567890',
            'bank_name' => 'Zanaco',
            'bank_sort_code' => '010001',
            'amount_kwacha' => 300,
            'amount_sats' => 12000,
            'convenience_fee' => 10,
            'checking_id' => 'charge_bank_valid',
            'payment_status' => 'unpaid',
        ]);
        $bankSig = hash_hmac('sha256', 'charge_bank_valid', $this->openNodeKey);

        $this->post('/api/confirm-bitcoin-to-bank', [
            'id' => 'charge_bank_valid',
            'status' => 'paid',
            'hashed_order' => $bankSig,
        ])->assertStatus(200);

        $this->post('/api/confirm-bitcoin-to-bank', [
            'id' => 'charge_bank_valid',
            'status' => 'paid',
            'hashed_order' => $bankSig,
        ])->assertStatus(200);

        $this->assertSame('paid', $bankTx->fresh()->payment_status);
        Http::assertSent(function ($request) use ($bankTx) {
            return $request->url() === 'https://api.lenco.co/access/v2/transfers/bank-account'
                && $request['reference'] === 'b2k-bank-' . $bankTx->id;
        });

        // Airtime delivery + duplicate protection
        $airtimeTx = AirtimePurchase::create([
            'mobile_number' => '0551234567',
            'amount_kwacha' => 25,
            'amount_sats' => 1100,
            'checking_id' => 'charge_airtime_valid',
            'payment_status' => 'unpaid',
        ]);
        $airtimeSig = hash_hmac('sha256', 'charge_airtime_valid', $this->openNodeKey);

        $this->post('/api/confirm-bitcoin-to-airtime', [
            'id' => 'charge_airtime_valid',
            'status' => 'paid',
            'hashed_order' => $airtimeSig,
        ])->assertStatus(200);

        $this->post('/api/confirm-bitcoin-to-airtime', [
            'id' => 'charge_airtime_valid',
            'status' => 'paid',
            'hashed_order' => $airtimeSig,
        ])->assertStatus(200);

        $this->assertSame('paid', $airtimeTx->fresh()->payment_status);
        $this->assertSame('sent', $airtimeTx->fresh()->airtime_status);

        // MWK airtime delivery uses Africa's Talking "MWK <amount>" payload
        $mwkAirtimeTx = AirtimePurchase::create([
            'mobile_number' => '0999123456',
            'amount_kwacha' => 1000,
            'currency' => 'MWK',
            'amount_sats' => 1300,
            'checking_id' => 'charge_airtime_mwk_valid',
            'payment_status' => 'unpaid',
        ]);
        $mwkAirtimeSig = hash_hmac('sha256', 'charge_airtime_mwk_valid', $this->openNodeKey);

        $this->post('/api/confirm-bitcoin-to-airtime', [
            'id' => 'charge_airtime_mwk_valid',
            'status' => 'paid',
            'hashed_order' => $mwkAirtimeSig,
        ])->assertStatus(200);

        $this->assertSame('sent', $mwkAirtimeTx->fresh()->airtime_status);
        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), '/airtime/send')) {
                return false;
            }

            $recipients = $request['recipients'] ?? [];
            $first = $recipients[0] ?? [];

            return ($first['phoneNumber'] ?? null) === '+265999123456'
                && ($first['amount'] ?? null) === 'MWK 1000.00'
                && $request->header('apiKey')[0] === 'at_test_mw_key'
                && ($request['username'] ?? null) === 'sandbox_mw';
        });

        // OpenNode withdrawal confirmation + duplicate protection
        $withdrawalTx = MobileToBitcoin::create([
            'phone_number' => '0971234567',
            'amount_kwacha' => 100,
            'amount_sats' => 4000,
            'convenience_fee' => 5,
            'external_id' => 'b2k-ref-w1',
            'checking_id' => 'withdrawal_valid_1',
            'is_used' => false,
        ]);
        $withdrawalSig = hash_hmac('sha256', 'withdrawal_valid_1', $this->openNodeWithdrawalKey);

        $this->post('/api/confirm-mobile-to-bitcoin', [
            'id' => 'withdrawal_valid_1',
            'status' => 'confirmed',
            'hashed_order' => $withdrawalSig,
        ])->assertStatus(200);
        $this->assertTrue((bool) $withdrawalTx->fresh()->is_used);

        // Failed replay after confirmed must not unset is_used
        $this->post('/api/confirm-mobile-to-bitcoin', [
            'id' => 'withdrawal_valid_1',
            'status' => 'error',
            'hashed_order' => $withdrawalSig,
        ])->assertStatus(200);
        $this->assertTrue((bool) $withdrawalTx->fresh()->is_used);

        // Total outbound HTTP calls: 1 mobile + 1 bank + 2 airtime (ZMW + MWK) = 4
        Http::assertSentCount(4);
    }
}
