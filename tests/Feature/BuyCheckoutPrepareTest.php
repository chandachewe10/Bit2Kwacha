<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BuyCheckoutPrepareTest extends TestCase
{
    use RefreshDatabase;

    private string $sampleLightningInvoice = 'lnbc43480n1p4320z3pp5ejhcgsydg72yguznw5u89zz2edx7snvpawdux7c6hj2x2aqwya8qdp82pshjgr5dusyymrfde4jq4mpd3kx2apq24ek2uscqzpuxqyz5vqsp526vsdz85c6pk48jlrausptfg2wk00k32w6t6lp5cwa495fr2h4xq9qxpqysgq4j0c5nq99870qvshdx3z0kxtnengwc6kaqfdj8x38nn8wwjy8xq5uf5n9xvld3satjrty3tg94h6a029rcktjv2nuk5m8cmx8h3dnqqp3eehtn';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.lenco.token', 'test_lenco_token');
        Config::set('services.lenco.base_uri', 'https://api.lenco.co/access/v2');
        Config::set('services.bitcoin.conversion_rate', 0.023);
        Config::set('services.bitcoin.service_fee_rate', 0.05);
        Config::set('services.bitcoin.buy_network_fee', 1);
        Config::set('services.bitcoin.use_open_node_exchange_rate', false);
        Config::set('services.balance_check.enabled', false);
    }

    public function test_prepare_buy_checkout_returns_short_checkout_url_and_token_loads_payment_page(): void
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
        ]);

        $prepare = $this->postJson('/api/prepare-buy-checkout', [
            'phone' => '0961234567',
            'amount_kwacha' => 100,
            'lightning_invoice' => $this->sampleLightningInvoice,
            'type' => 'buy',
        ]);

        $prepare->assertOk()
            ->assertJsonPath('status', 'success');

        $checkoutUrl = $prepare->json('checkout_url');
        $this->assertIsString($checkoutUrl);
        $this->assertStringContainsString('/subscription/payment?checkout=', $checkoutUrl);
        $this->assertStringNotContainsString('lightning_invoice=', $checkoutUrl);

        $token = substr($checkoutUrl, strpos($checkoutUrl, 'checkout=') + strlen('checkout='));
        $page = $this->get('/subscription/payment?checkout=' . $token);
        $page->assertOk();
        $this->assertNotNull(session('pending_transaction_data'));
        $this->assertSame(4348, (int) session('pending_transaction_data.amount_sats'));

        // Token is single-use
        $this->get('/subscription/payment?checkout=' . $token)
            ->assertRedirect('/');
    }
}
