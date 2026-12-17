<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AirtimeBalanceCheckTest extends TestCase
{
    use RefreshDatabase;

    private array $createdQrFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.africastalking.username', 'macroit');
        Config::set('services.africastalking.api_key', 'test_at_zm_key');
        Config::set('services.africastalking.base_uri', 'https://api.africastalking.com/version1');
        Config::set('services.africastalking.zambia', [
            'username' => 'macroit',
            'api_key' => 'test_at_zm_key',
            'base_uri' => 'https://api.africastalking.com/version1',
        ]);
        Config::set('services.africastalking.malawi', [
            'username' => 'bit2kwacha_mw',
            'api_key' => 'test_at_mw_key',
            'base_uri' => 'https://api.africastalking.com/version1',
        ]);
        Config::set('services.opennode.api_key', 'test_opennode_key');
        Config::set('services.opennode.base_uri', 'https://api.opennode.com/v1');
        Config::set('services.opennode.airtime', 'https://bit2kwacha.example/api/confirm-bitcoin-to-airtime');
        Config::set('services.opennode.success_url', 'https://bit2kwacha.example');
        Config::set('services.balance_check.enabled', true);
        Config::set('services.bitcoin.conversion_rate', 0.023);
        Config::set('services.bitcoin.mwk_conversion_rate', 0.78);
        Config::set('services.bitcoin.airtime_service_fee_rate', 0.02);
        Config::set('services.bitcoin.use_open_node_exchange_rate', false);
        Config::set('services.bitcoin.airtime_limits.ZMW', ['min' => 5, 'max' => 1000]);
        Config::set('services.bitcoin.airtime_limits.MWK', ['min' => 500, 'max' => 30000]);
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

    public function test_airtime_balance_check_reports_available_stock_and_blocks_overspend(): void
    {
        Http::fake([
            'https://api.africastalking.com/version1/user*' => Http::response([
                'UserData' => ['balance' => 'ZMW 0.9350'],
            ], 200),
        ]);

        $ok = $this->postJson('/api/check-airtime-balance', [
            'amount_kwacha' => 0.50,
        ]);
        $ok->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('sufficient', true)
            ->assertJsonPath('available_balance', 0.935)
            ->assertJsonPath('currency', 'ZMW');

        $tooMuch = $this->postJson('/api/check-airtime-balance', [
            'amount_kwacha' => 5,
        ]);
        $tooMuch->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('sufficient', false)
            ->assertJsonPath('insufficient_airtime_balance', true)
            ->assertJsonPath('message', 'Please buy not more than 0.93 ZMW');
    }

    public function test_generate_airtime_invoice_rejects_when_at_balance_is_too_low(): void
    {
        Http::fake([
            'https://api.africastalking.com/version1/user*' => Http::response([
                'UserData' => ['balance' => 'ZMW 0.9350'],
            ], 200),
            'https://api.opennode.com/v1/charges' => Http::response([
                'data' => [
                    'id' => 'should-not-be-created',
                    'lightning_invoice' => ['payreq' => 'lnbc1shouldnot'],
                ],
            ], 200),
        ]);

        $this->postJson('/api/generate-airtime-invoice', [
            'phone' => '0961234567',
            'amount_kwacha' => 5,
        ])->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('insufficient_airtime_balance', true)
            ->assertJsonPath('message', 'Please buy not more than 0.93 ZMW');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/charges'));
    }

    public function test_generate_airtime_invoice_proceeds_when_at_balance_is_sufficient(): void
    {
        Http::fake([
            'https://api.africastalking.com/version1/user*' => Http::response([
                'UserData' => ['balance' => 'ZMW 25.0000'],
            ], 200),
            'https://api.opennode.com/v1/charges' => Http::response([
                'data' => [
                    'id' => 'charge_airtime_ok',
                    'lightning_invoice' => ['payreq' => 'lnbc100n1pairtimeok'],
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/generate-airtime-invoice', [
            'phone' => '0961234567',
            'amount_kwacha' => 5,
        ]);

        $response->assertOk()->assertJsonPath('status', 'success');
        if ($qrPath = $response->json('qr_code_path')) {
            $this->createdQrFiles[] = public_path('images/qrcodes/' . $qrPath);
        }

        Http::assertSent(fn ($request) => str_contains($request->url(), '/charges'));
    }

    public function test_airtime_balance_check_can_be_skipped_via_config(): void
    {
        Config::set('services.balance_check.enabled', false);

        Http::fake();

        $this->postJson('/api/check-airtime-balance', [
            'amount_kwacha' => 100,
        ])->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('sufficient', true)
            ->assertJsonPath('balance_check_skipped', true);

        Http::assertNothingSent();
    }

    public function test_mwk_airtime_balance_check_and_invoice_use_malawian_currency(): void
    {
        Http::fake([
            'https://api.africastalking.com/version1/user*' => Http::response([
                'UserData' => ['balance' => 'MWK 25000.0000'],
            ], 200),
            'https://api.opennode.com/v1/charges' => Http::response([
                'data' => [
                    'id' => 'charge_airtime_mwk',
                    'lightning_invoice' => ['payreq' => 'lnbc100n1pairtimemwk'],
                ],
            ], 200),
        ]);

        $this->postJson('/api/check-airtime-balance', [
            'amount_kwacha' => 1000,
            'currency' => 'MWK',
        ])->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('sufficient', true)
            ->assertJsonPath('currency', 'MWK');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/user')
                && $request->header('apiKey')[0] === 'test_at_mw_key'
                && ($request['username'] ?? null) === 'bit2kwacha_mw';
        });

        $response = $this->postJson('/api/generate-airtime-invoice', [
            'phone' => '0999123456',
            'amount_kwacha' => 1000,
            'currency' => 'MWK',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('currency', 'MWK')
            ->assertJsonPath('amount_kwacha', 1000);

        if ($qrPath = $response->json('qr_code_path')) {
            $this->createdQrFiles[] = public_path('images/qrcodes/' . $qrPath);
        }

        $this->assertDatabaseHas('airtime_purchases', [
            'checking_id' => 'charge_airtime_mwk',
            'mobile_number' => '0999123456',
            'currency' => 'MWK',
            'amount_kwacha' => 1000,
        ]);
    }

    public function test_mwk_airtime_rejects_zambian_phone_and_below_minimum(): void
    {
        Http::fake([
            'https://api.africastalking.com/version1/user*' => Http::response([
                'UserData' => ['balance' => 'MWK 25000.0000'],
            ], 200),
        ]);

        $this->postJson('/api/generate-airtime-invoice', [
            'phone' => '0961234567',
            'amount_kwacha' => 1000,
            'currency' => 'MWK',
        ])->assertStatus(422);

        $this->postJson('/api/generate-airtime-invoice', [
            'phone' => '0999123456',
            'amount_kwacha' => 100,
            'currency' => 'MWK',
        ])->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    public function test_airtime_balance_rejects_when_malawi_credentials_missing(): void
    {
        Config::set('services.africastalking.malawi', [
            'username' => '',
            'api_key' => '',
            'base_uri' => 'https://api.africastalking.com/version1',
        ]);

        Http::fake();

        $this->postJson('/api/check-airtime-balance', [
            'amount_kwacha' => 1000,
            'currency' => 'MWK',
        ])->assertStatus(503)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'Airtime balance check is not configured.');

        Http::assertNothingSent();
    }

    public function test_zmw_balance_check_uses_zambia_credentials(): void
    {
        Http::fake([
            'https://api.africastalking.com/version1/user*' => Http::response([
                'UserData' => ['balance' => 'ZMW 10.0000'],
            ], 200),
        ]);

        $this->postJson('/api/check-airtime-balance', [
            'amount_kwacha' => 5,
            'currency' => 'ZMW',
        ])->assertOk()
            ->assertJsonPath('currency', 'ZMW');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/user')
                && $request->header('apiKey')[0] === 'test_at_zm_key'
                && ($request['username'] ?? null) === 'macroit';
        });
    }
}
