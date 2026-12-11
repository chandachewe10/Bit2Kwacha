<?php

namespace Tests\Feature;

use App\Models\AirtimePurchase;
use App\Models\BitCoinToMobileMoney;
use App\Models\MobileToBitcoin;
use App\Models\User;
use App\Support\LogSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TransactionIntegrityAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    private array $createdQrFiles = [];

    // lnbc43480n = 4348 sats (matches K100 buy at conversion_rate 0.023)
    private string $sampleLightningInvoice = 'lnbc43480n1p4320z3pp5ejhcgsydg72yguznw5u89zz2edx7snvpawdux7c6hj2x2aqwya8qdp82pshjgr5dusyymrfde4jq4mpd3kx2apq24ek2uscqzpuxqyz5vqsp526vsdz85c6pk48jlrausptfg2wk00k32w6t6lp5cwa495fr2h4xq9qxpqysgq4j0c5nq99870qvshdx3z0kxtnengwc6kaqfdj8x38nn8wwjy8xq5uf5n9xvld3satjrty3tg94h6a029rcktjv2nuk5m8cmx8h3dnqqp3eehtn';

    // lnbc430n = 43 sats (matches K1 buy at conversion_rate 0.023)
    private string $sampleLightningInvoiceK1 = 'lnbc430n1p4320z3pp5ejhcgsydg72yguznw5u89zz2edx7snvpawdux7c6hj2x2aqwya8qdp82pshjgr5dusyymrfde4jq4mpd3kx2apq24ek2uscqzpuxqyz5vqsp526vsdz85c6pk48jlrausptfg2wk00k32w6t6lp5cwa495fr2h4xq9qxpqysgq4j0c5nq99870qvshdx3z0kxtnengwc6kaqfdj8x38nn8wwjy8xq5uf5n9xvld3satjrty3tg94h6a029rcktjv2nuk5m8cmx8h3dnqqp3eehtn';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.opennode.api_key', 'test_opennode_key');
        Config::set('services.opennode.api_key_withdrawal', 'test_opennode_withdrawal_key');
        Config::set('services.opennode.base_uri', 'https://api.opennode.com/v1');
        Config::set('services.opennode.base_uri_withdrawal', 'https://api.opennode.com/v2');
        Config::set('services.opennode.mobile_money', 'https://bit2kwacha.example/api/confirm-bitcoin-to-mobile');
        Config::set('services.opennode.airtime', 'https://bit2kwacha.example/api/confirm-bitcoin-to-airtime');
        Config::set('services.opennode.withdrawal', 'https://bit2kwacha.example/api/confirm-mobile-to-bitcoin');
        Config::set('services.opennode.success_url', 'https://bit2kwacha.example');

        Config::set('services.lenco.token', 'test_lenco_token');
        Config::set('services.lenco.base_uri', 'https://api.lenco.co/access/v2');
        Config::set('services.lenco.wallet_uuid', 'wallet-uuid-123');
        Config::set('services.balance_check.enabled', false);

        Config::set('services.bitcoin.conversion_rate', 0.023);
        Config::set('services.bitcoin.service_fee_rate', 0.05);
        Config::set('services.bitcoin.sell_service_fee_rate', 0.05);
        Config::set('services.bitcoin.airtime_service_fee_rate', 0.02);
        Config::set('services.bitcoin.buy_network_fee', 1);
        Config::set('services.bitcoin.sell_network_fee', 10);
        Config::set('services.bitcoin.use_open_node_exchange_rate', false);

        Config::set('services.cors.allowed_origins', ['https://bit2kwacha.example', 'https://app.bit2kwacha.example']);
        Config::set('cors.allowed_origins', ['https://bit2kwacha.example', 'https://app.bit2kwacha.example']);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdQrFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        parent::tearDown();
    }

    public function test_buy_checkout_and_complete_subscription_verify_ownership_lenco_payment_and_block_replay(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();

        Http::fake([
            'https://api.lenco.co/access/v2/resolve/mobile-money' => Http::response([
                'status' => true,
                'data' => [
                    'accountName' => 'ALICE ZULU',
                    'phone' => '0961234567',
                    'operator' => 'mtn',
                    'country' => 'zm',
                ],
            ], 200),
            'https://api.lenco.co/access/v2/collections/status/*' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 'col-123',
                    'reference' => 'b2k-verified-ref',
                    'status' => 'successful',
                    'currency' => 'ZMW',
                    'amount' => '106.00',
                ],
            ], 200),
            'https://api.opennode.com/v2/withdrawals' => Http::response([
                'data' => [
                    'id' => 'wd-opennode-1',
                    'type' => 'ln',
                    'amount' => 4348,
                    'status' => 'pending',
                ],
            ], 201),
        ]);

        // Even if the client tampers with total_amount and amount_sats, server recalculates them
        $checkoutRes = $this->actingAs($owner)->post('/subscription/payment', [
            'phone' => '0961234567',
            'amount_kwacha' => 100,
            'lightning_invoice' => $this->sampleLightningInvoice,
            'total_amount' => 1,
            'amount_sats' => 99999999,
        ]);

        $checkoutRes->assertRedirect(route('subscription.lenco'));
        $checkoutSession = session('pending_transaction_data');
        $this->assertNotNull($checkoutSession);
        $this->assertSame($owner->id, $checkoutSession['user_id']);
        $this->assertEquals(106.0, $checkoutSession['total_amount']); // 100 + 5% + 1 ZMW
        $this->assertSame($this->sampleLightningInvoice, $checkoutSession['lightning_invoice']);

        // Override reference in session to match mocked Lenco verification URL
        $checkoutSession['reference'] = 'b2k-verified-ref';
        session(['pending_transaction_data' => $checkoutSession]);

        // Different authenticated user cannot claim the checkout session
        $this->actingAs($attacker)->postJson('/complete-subscription', [
            'reference' => 'b2k-verified-ref',
            'amount' => 99999,
        ])->assertStatus(403);

        // Mismatched reference is rejected
        $this->actingAs($owner)->postJson('/complete-subscription', [
            'reference' => 'b2k-different-ref',
        ])->assertStatus(422);

        // Legitimate owner completion verifies Lenco collection and pushes sats to the invoice
        $completeRes = $this->actingAs($owner)->postJson('/complete-subscription', [
            'reference' => 'b2k-verified-ref',
            'amount' => 999999, // tampered POST amount must be ignored
        ]);

        $completeRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'message' => 'Sats sent. Check your wallet.',
            ]);

        $record = MobileToBitcoin::where('external_id', 'b2k-verified-ref')->first();
        $this->assertNotNull($record);
        $this->assertSame('wd-opennode-1', $record->checking_id);
        $this->assertSame($this->sampleLightningInvoice, $record->lightning_invoice_address);
        $this->assertNull($record->lnurl);
        // Server calculated sats from verified 106 ZMW -> net 100 ZMW / 0.023 = 4348 sats
        $this->assertSame(4348, (int) $record->amount_sats);

        // Replay of the same Lenco reference must be blocked (409) even with a new session
        session(['pending_transaction_data' => $checkoutSession]);
        $this->actingAs($owner)->postJson('/complete-subscription', [
            'reference' => 'b2k-verified-ref',
        ])->assertStatus(409);

        Http::assertSentCount(3); // 1 resolve + 1 collection verify + 1 OpenNode withdrawal
        Http::assertSent(function ($req) {
            return str_contains($req->url(), '/withdrawals')
                && $req['type'] === 'ln'
                && $req['address'] === $this->sampleLightningInvoice
                && $req['amount'] === 4348
                && $req['auto_confirm'] === true
                && $req['custom_id'] === 'b2k-verified-ref';
        });
    }

    public function test_unverified_or_underpaid_lenco_collection_is_rejected_without_issuing_bitcoin(): void
    {
        Http::fake([
            'https://api.lenco.co/access/v2/collections/status/*' => Http::sequence()
                ->push(['status' => true, 'data' => ['status' => 'pending', 'currency' => 'ZMW', 'amount' => '106.00']], 200)
                ->push(['status' => true, 'data' => ['status' => 'successful', 'currency' => 'USD', 'amount' => '106.00']], 200)
                ->push(['status' => true, 'data' => ['status' => 'successful', 'currency' => 'ZMW', 'amount' => '10.00']], 200),
        ]);

        $checkoutData = [
            'reference' => 'b2k-unpaid-ref',
            'phone' => '0961234567',
            'amount_kwacha' => 100.0,
            'total_amount' => 106.0,
            'amount_sats' => 4348,
            'lightning_invoice' => $this->sampleLightningInvoice,
            'user_id' => null,
        ];

        // Pending collection -> 422
        session(['pending_transaction_data' => $checkoutData]);
        $this->postJson('/complete-subscription', ['reference' => 'b2k-unpaid-ref'])
            ->assertStatus(422);

        // Wrong currency -> 422
        session(['pending_transaction_data' => $checkoutData]);
        $this->postJson('/complete-subscription', ['reference' => 'b2k-unpaid-ref'])
            ->assertStatus(422);

        // Underpaid -> 422
        session(['pending_transaction_data' => $checkoutData]);
        $this->postJson('/complete-subscription', ['reference' => 'b2k-unpaid-ref'])
            ->assertStatus(422);

        $this->assertSame(0, MobileToBitcoin::count());
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/withdrawals'));
    }

    public function test_sell_and_airtime_ignore_client_amount_and_rate_manipulation(): void
    {
        Http::fake([
            'https://api.lenco.co/access/v2/resolve/mobile-money' => Http::response([
                'status' => true,
                'data' => [
                    'accountName' => 'BOB PHIRI',
                    'phone' => '0571234567',
                    'operator' => 'airtel',
                    'country' => 'zm',
                ],
            ], 200),
            'https://api.opennode.com/v1/charges' => Http::response([
                'data' => [
                    'id' => 'charge_integrity_1',
                    'lightning_invoice' => [
                        'payreq' => 'lnbc100n1pintegrity',
                    ],
                ],
            ], 200),
        ]);

        // Attacker tries to sell 1000 sats and claim 999,999 ZMW payout or underpay sats -> rejected with 422
        $this->postJson('/generate-invoice', [
            'phone' => '+260571234567',
            'amount_sats' => 1000,
            'amount_kwacha' => 999999,
            'total_sats' => 500,
        ])->assertStatus(422);

        $this->postJson('/generate-invoice', [
            'phone' => '+260571234567',
            'amount_sats' => 1000,
            'total_sats' => 500,
        ])->assertStatus(422);

        // Valid sell request computes authoritative server pricing and normalizes phone
        $sellRes = $this->postJson('/generate-invoice', [
            'phone' => '+260571234567',
            'amount_sats' => 1000,
        ]);

        $sellRes->assertStatus(200);
        if ($qrPath = $sellRes->json('qr_code_path')) {
            $this->createdQrFiles[] = public_path('images/qrcodes/' . $qrPath);
        }

        $sellTx = BitCoinToMobileMoney::latest('id')->first();
        $this->assertNotNull($sellTx);
        $this->assertSame('0571234567', $sellTx->mobile_number);
        // Server-computed: 1000 * 0.95 * 0.023 = 21.85 ZMW; total_sats = 1000 + 50 + 10 = 1060
        $this->assertEquals(21.85, (float) $sellTx->amount_kwacha);
        $this->assertSame(1060, (int) $sellTx->total_sats);

        // Airtime: attacker tries to buy 100 ZMW airtime for 1 sat -> rejected with 422
        $this->postJson('/generate-airtime-invoice', [
            'phone' => '+260551234567',
            'amount_kwacha' => 100,
            'total_sats' => 1,
        ])->assertStatus(422);

        // Valid airtime request computes server pricing
        $airtimeRes = $this->postJson('/generate-airtime-invoice', [
            'phone' => '+260551234567',
            'amount_kwacha' => 100,
        ]);

        $airtimeRes->assertStatus(200);
        $airtimeTx = AirtimePurchase::latest('id')->first();
        $this->assertNotNull($airtimeTx);
        $this->assertSame('0551234567', $airtimeTx->mobile_number);
        // 100 / 0.023 = 4347.826 -> + 2% = 4435 sats
        $this->assertSame(4435, (int) $airtimeTx->total_sats);
    }

    public function test_cors_allows_configured_origin_and_blocks_untrusted_origin(): void
    {
        $allowed = $this->getJson('/api/exchange-rates', [
            'Origin' => 'https://bit2kwacha.example',
        ]);
        $allowed->assertHeader('Access-Control-Allow-Origin', 'https://bit2kwacha.example');

        $disallowed = $this->getJson('/api/exchange-rates', [
            'Origin' => 'https://evil.attacker',
        ]);
        $this->assertNull($disallowed->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_minimum_buy_bitcoin_amount_is_1_zmw_and_below_1_zmw_is_rejected(): void
    {
        Http::fake([
            'https://api.lenco.co/access/v2/resolve/mobile-money' => Http::response([
                'status' => true,
                'data' => [
                    'accountName' => 'ALICE ZULU',
                    'phone' => '0961234567',
                    'operator' => 'mtn',
                    'country' => 'zm',
                ],
            ], 200),
            'https://api.lenco.co/access/v2/collections/status/*' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 'col-k1',
                    'reference' => 'b2k-k1-ref',
                    'status' => 'successful',
                    'currency' => 'ZMW',
                    'amount' => '2.05',
                ],
            ], 200),
            'https://api.opennode.com/v2/withdrawals' => Http::response([
                'data' => [
                    'id' => 'wd-opennode-k1',
                    'type' => 'ln',
                    'amount' => 43,
                    'status' => 'pending',
                ],
            ], 201),
        ]);

        // Below K1 must be rejected
        $this->postJson('/subscription/payment', [
            'phone' => '0961234567',
            'amount_kwacha' => 0.50,
            'lightning_invoice' => $this->sampleLightningInvoiceK1,
        ])->assertStatus(422);

        // Missing Lightning invoice must be rejected
        $this->postJson('/subscription/payment', [
            'phone' => '0961234567',
            'amount_kwacha' => 1,
        ])->assertStatus(422);

        // Wrong invoice amount (4348 sats) for a K1 buy (43 sats) must be rejected
        $this->postJson('/subscription/payment', [
            'phone' => '0961234567',
            'amount_kwacha' => 1,
            'lightning_invoice' => $this->sampleLightningInvoice,
        ])->assertStatus(422)
            ->assertJsonFragment(['message' => 'Paste the exact Lightning invoice of 43 sats.']);

        // Exactly K1 must succeed with a matching 43-sat invoice
        $checkoutRes = $this->post('/subscription/payment', [
            'phone' => '0961234567',
            'amount_kwacha' => 1,
            'lightning_invoice' => $this->sampleLightningInvoiceK1,
        ]);
        $checkoutRes->assertRedirect(route('subscription.lenco'));

        $checkoutSession = session('pending_transaction_data');
        $this->assertNotNull($checkoutSession);
        $this->assertEquals(1.0, $checkoutSession['amount_kwacha']);
        $this->assertEquals(2.05, $checkoutSession['total_amount']);

        $checkoutSession['reference'] = 'b2k-k1-ref';
        session(['pending_transaction_data' => $checkoutSession]);

        $completeRes = $this->postJson('/complete-subscription', [
            'reference' => 'b2k-k1-ref',
        ]);
        $completeRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'message' => 'Sats sent. Check your wallet.',
            ]);

        $record = MobileToBitcoin::where('external_id', 'b2k-k1-ref')->first();
        $this->assertNotNull($record);
        $this->assertSame(43, (int) $record->amount_sats);
        $this->assertSame($this->sampleLightningInvoiceK1, $record->lightning_invoice_address);

        Http::assertSent(function ($req) {
            return str_contains($req->url(), '/withdrawals')
                && $req['type'] === 'ln'
                && $req['amount'] === 43
                && $req['address'] === $this->sampleLightningInvoiceK1;
        });
    }

    public function test_complete_subscription_rejects_invoice_amount_mismatch_before_opennode(): void
    {
        Http::fake([
            'https://api.lenco.co/access/v2/resolve/mobile-money' => Http::response([
                'status' => true,
                'data' => [
                    'accountName' => 'ALICE ZULU',
                    'phone' => '0961234567',
                    'operator' => 'mtn',
                    'country' => 'zm',
                ],
            ], 200),
            'https://api.lenco.co/access/v2/collections/status/*' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 'col-mismatch',
                    'reference' => 'b2k-mismatch-ref',
                    'status' => 'successful',
                    'currency' => 'ZMW',
                    'amount' => '106.00',
                ],
            ], 200),
            'https://api.opennode.com/v2/withdrawals' => Http::response(['data' => ['id' => 'should-not-call']], 201),
        ]);

        // Checkout with matching 4348-sat invoice for K100
        $checkoutRes = $this->post('/subscription/payment', [
            'phone' => '0961234567',
            'amount_kwacha' => 100,
            'lightning_invoice' => $this->sampleLightningInvoice,
        ]);
        $checkoutRes->assertRedirect(route('subscription.lenco'));

        $checkoutSession = session('pending_transaction_data');
        $this->assertNotNull($checkoutSession);

        // Tamper session invoice to a different amount before payout
        $checkoutSession['reference'] = 'b2k-mismatch-ref';
        $checkoutSession['lightning_invoice'] = $this->sampleLightningInvoiceK1;
        session(['pending_transaction_data' => $checkoutSession]);

        $completeRes = $this->postJson('/complete-subscription', [
            'reference' => 'b2k-mismatch-ref',
        ]);
        $completeRes->assertStatus(422)
            ->assertJsonFragment(['message' => 'Paste the exact Lightning invoice of 4,348 sats.']);

        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/withdrawals'));
    }

    public function test_log_sanitizer_masks_phones_and_redacts_secrets(): void
    {
        $this->assertSame('096****567', LogSanitizer::maskPhone('0961234567'));

        $sanitized = LogSanitizer::sanitizeArray([
            'phone' => '0971234567',
            'hashed_order' => 'secret_hmac_value',
            'x-lenco-signature' => 'secret_lenco_sig',
            'api_key' => 'super_secret_key',
            'nested' => [
                'email' => 'alice@example.com',
                'lnurl' => 'lnurl1secret',
                'status' => 'paid',
            ],
        ]);

        $this->assertSame('097****567', $sanitized['phone']);
        $this->assertSame('[REDACTED]', $sanitized['hashed_order']);
        $this->assertSame('[REDACTED]', $sanitized['x-lenco-signature']);
        $this->assertSame('[REDACTED]', $sanitized['api_key']);
        $this->assertSame('[REDACTED]', $sanitized['nested']['lnurl']);
        $this->assertStringContainsString('***@example.com', $sanitized['nested']['email']);
        $this->assertSame('paid', $sanitized['nested']['status']);
    }
}
