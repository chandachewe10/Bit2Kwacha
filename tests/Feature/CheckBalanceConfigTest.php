<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckBalanceConfigTest extends TestCase
{
    use RefreshDatabase;

    private array $createdQrFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.opennode.api_key', 'test_opennode_key');
        Config::set('services.opennode.balance_check_token', 'test_opennode_balance_key');
        Config::set('services.opennode.base_uri', 'https://api.opennode.com/v1');
        Config::set('services.opennode.mobile_money', 'https://bit2kwacha.example/api/confirm-bitcoin-to-mobile');
        Config::set('services.opennode.success_url', 'https://bit2kwacha.example');
        Config::set('services.lenco.token', 'test_lenco_token');
        Config::set('services.lenco.base_uri', 'https://api.lenco.co/access/v2');
        Config::set('services.lenco.wallet_uuid', 'wallet-uuid-123');
        Config::set('services.bitcoin.conversion_rate', 0.023);
        Config::set('services.bitcoin.sell_service_fee_rate', 0.05);
        Config::set('services.bitcoin.sell_network_fee', 10);
        Config::set('services.bitcoin.use_open_node_exchange_rate', false);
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

    public function test_check_balance_true_queries_both_opennode_and_lenco_and_enforces_sufficiency(): void
    {
        Config::set('services.balance_check.enabled', true);

        Http::fake([
            'https://api.opennode.com/v1/account/balance' => Http::response([
                'data' => [
                    'balance' => [
                        'BTC' => 50000, // 50,000 sats
                    ],
                ],
            ], 200),
            'https://api.lenco.co/access/v2/accounts/wallet-uuid-123/balance' => Http::response([
                'status' => true,
                'data' => [
                    'availableBalance' => '500.00',
                    'currency' => 'ZMW',
                ],
            ], 200),
        ]);

        // OpenNode balance check (sufficient)
        $this->postJson('/api/check-balance', ['amount_sats' => 10000])
            ->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'sufficient' => true,
            ]);

        // OpenNode balance check (insufficient)
        $this->postJson('/api/check-balance', ['amount_sats' => 100000])
            ->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'sufficient' => false,
            ]);

        // Lenco float check (sufficient)
        $this->postJson('/api/check-lenco-balance', ['amount_kwacha' => 200])
            ->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'sufficient' => true,
            ]);

        // Lenco float check (insufficient)
        $this->postJson('/api/check-lenco-balance', ['amount_kwacha' => 900])
            ->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'sufficient' => false,
            ]);

        Http::assertSent(fn ($req) => $req->url() === 'https://api.opennode.com/v1/account/balance');
        Http::assertSent(fn ($req) => $req->url() === 'https://api.lenco.co/access/v2/accounts/wallet-uuid-123/balance');
    }

    public function test_check_balance_false_skips_both_provider_balance_endpoints_while_keeping_validations(): void
    {
        Config::set('services.balance_check.enabled', false);

        Http::fake([
            'https://api.lenco.co/access/v2/resolve/mobile-money' => Http::response([
                'status' => true,
                'data' => [
                    'accountName' => 'TEST USER',
                    'phone' => '0561234567',
                    'operator' => 'mtn',
                    'country' => 'zm',
                ],
            ], 200),
            'https://api.opennode.com/v1/charges' => Http::response([
                'data' => [
                    'id' => 'charge_skip_bal_1',
                    'lightning_invoice' => [
                        'payreq' => 'lnbc100n1ptestinvoice',
                    ],
                ],
            ], 200),
        ]);

        // OpenNode endpoints are NOT called
        $this->postJson('/api/check-balance', ['amount_sats' => 100000])
            ->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'sufficient' => true,
                'balance_check_skipped' => true,
            ]);

        $this->getJson('/api/get-balance')
            ->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'balance_check_skipped' => true,
            ]);

        // Lenco balance endpoint is NOT called
        $this->postJson('/api/check-lenco-balance', ['amount_kwacha' => 500])
            ->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'sufficient' => true,
                'balance_check_skipped' => true,
            ]);

        // Sell invoice generation skips Lenco /accounts, still resolves recipient & creates OpenNode charge
        $sellRes = $this->postJson('/generate-invoice', [
            'phone' => '0561234567',
            'amount_sats' => 1000,
        ]);

        $sellRes->assertStatus(200)->assertJson(['status' => 'success']);
        $qrPath = $sellRes->json('qr_code_path');
        if ($qrPath) {
            $this->createdQrFiles[] = public_path('images/qrcodes/' . $qrPath);
        }

        // Amount validation still enforced when CHECK_BALANCE=false
        $this->postJson('/generate-invoice', [
            'phone' => '0561234567',
            'amount_sats' => 100, // below 500 minimum
        ])->assertStatus(422);

        // Webhook signature checks remain strictly enforced even when CHECK_BALANCE=false
        $this->post('/api/confirm-bitcoin-to-mobile', [
            'id' => 'charge_skip_bal_1',
            'status' => 'paid',
            'hashed_order' => 'bad_signature',
        ])->assertStatus(401);

        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/account/balance'));
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/accounts'));
        Http::assertSent(fn ($req) => $req->url() === 'https://api.opennode.com/v1/charges');
    }

    public function test_insufficient_lenco_float_blocks_sell_invoice_creation_when_enabled(): void
    {
        Config::set('services.balance_check.enabled', true);

        Http::fake([
            'https://api.lenco.co/access/v2/resolve/mobile-money' => Http::response([
                'status' => true,
                'data' => [
                    'accountName' => 'TEST USER',
                    'phone' => '0961234567',
                    'operator' => 'mtn',
                    'country' => 'zm',
                ],
            ], 200),
            'https://api.lenco.co/access/v2/accounts/wallet-uuid-123/balance' => Http::response([
                'status' => true,
                'data' => [
                    'availableBalance' => '5.00', // too low for 1000 sats * 0.023 = 23 ZMW
                    'currency' => 'ZMW',
                ],
            ], 200),
        ]);

        $response = $this->postJson('/generate-invoice', [
            'phone' => '0961234567',
            'amount_sats' => 1000,
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'error',
                'insufficient_float' => true,
            ]);

        Http::assertNotSent(fn ($req) => $req->url() === 'https://api.opennode.com/v1/charges');
    }

    public function test_provider_api_failures_are_handled_safely_without_leaking_internals(): void
    {
        Config::set('services.balance_check.enabled', true);

        Http::fake([
            'https://api.opennode.com/v1/account/balance' => Http::response([
                'message' => 'Internal OpenNode secret error stack',
            ], 500),
            'https://api.lenco.co/access/v2/accounts/wallet-uuid-123/balance' => Http::response([
                'status' => false,
                'message' => 'Internal Lenco database stack',
            ], 500),
        ]);

        $openNodeRes = $this->postJson('/api/check-balance', ['amount_sats' => 1000]);
        $openNodeRes->assertStatus(502)
            ->assertJson(['status' => 'error'])
            ->assertJsonMissingPath('raw_response')
            ->assertJsonMissingPath('error');

        $lencoRes = $this->postJson('/api/check-lenco-balance', ['amount_kwacha' => 50]);
        $lencoRes->assertStatus(503)
            ->assertJson(['status' => 'error'])
            ->assertJsonMissingPath('details');
    }

    public function test_config_helper_defaults_to_true_when_balance_check_env_is_unset(): void
    {
        $freshConfig = require config_path('services.php');
        $this->assertIsBool($freshConfig['balance_check']['enabled']);
        $this->assertTrue($freshConfig['balance_check']['enabled']);
    }
}
