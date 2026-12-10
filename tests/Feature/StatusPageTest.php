<?php

namespace Tests\Feature;

use App\Models\ServiceIncident;
use App\Services\StatusMonitoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StatusPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('app.url', 'https://bit2kwacha.xyz');
        Config::set('services.opennode.api_key', 'test_opennode_key');
        Config::set('services.opennode.balance_check_token', 'test_balance_token');
        Config::set('services.opennode.exchange_rates_token', 'test_rates_token');
        Config::set('services.opennode.base_uri', 'https://api.opennode.com/v1');
        Config::set('services.lenco.token', 'test_lenco_token');
        Config::set('services.lenco.wallet_uuid', 'wallet-uuid-123');
        Config::set('services.lenco.base_uri', 'https://api.lenco.co/access/v2');
        Config::set('services.status.cache_seconds', 45);
        Config::set('services.status.support_url', 'mailto:info@bit2kwacha.info');
        Config::set('services.status.mtn_probe_phone', null);
        Config::set('services.status.airtel_probe_phone', null);

        Cache::flush();
    }

    public function test_status_page_and_health_json_are_public_and_safe(): void
    {
        Http::fake([
            'https://bit2kwacha.xyz/' => Http::response('<html>ok</html>', 200),
            'https://bit2kwacha.xyz/up' => Http::response(['status' => 'ok'], 200),
            'https://api.opennode.com/v1/account/balance' => Http::response([
                'data' => ['balance' => ['BTC' => 1000]],
            ], 200),
            'https://api.opennode.com/v1/rates' => Http::response([
                'data' => ['BTCZMW' => ['ZMW' => 2500000]],
            ], 200),
            'https://api.lenco.co/access/v2/accounts/wallet-uuid-123/balance' => Http::response([
                'status' => true,
                'data' => ['availableBalance' => 5000, 'currency' => 'ZMW'],
            ], 200),
        ]);

        $page = $this->get('/status');
        $page->assertOk();
        $page->assertSee('System Status');
        $page->assertSee('Main website');
        $page->assertSee('Lenco payment gateway');
        $page->assertDontSee('availableBalance');
        $page->assertDontSee('test_opennode_key');
        $page->assertDontSee('test_lenco_token');

        $health = $this->getJson('/status/health');
        $health->assertOk()
            ->assertJsonPath('status', StatusMonitoringService::STATUS_OPERATIONAL)
            ->assertJsonPath('support_url', 'mailto:info@bit2kwacha.info')
            ->assertJsonStructure([
                'status',
                'updated_at',
                'checked_at',
                'support_url',
                'services' => [
                    ['id', 'name', 'description', 'status', 'last_checked_at', 'uptime_percentage_24h', 'uptime_percentage_7d'],
                ],
                'incidents',
            ]);

        $body = $health->json();
        $this->assertSame([
            'website',
            'api',
            'bitcoin',
            'mtn',
            'airtel',
            'exchange_rates',
            'lenco',
        ], array_column($body['services'], 'id'));

        $encoded = json_encode($body);
        $this->assertStringNotContainsString('availableBalance', $encoded);
        $this->assertStringNotContainsString('test_opennode_key', $encoded);
        $this->assertStringNotContainsString('wallet-uuid-123', $encoded);

        $this->getJson('/api/status')->assertOk()->assertJsonPath('status', 'operational');
    }

    public function test_health_endpoint_returns_503_on_major_outage_and_hides_provider_errors(): void
    {
        Http::fake([
            'https://bit2kwacha.xyz/' => Http::response('down', 500),
            'https://bit2kwacha.xyz/up' => Http::response('down', 500),
            'https://api.opennode.com/v1/account/balance' => Http::response(['error' => 'secret failure detail'], 500),
            'https://api.opennode.com/v1/rates' => Http::response(['error' => 'secret rates failure'], 500),
            'https://api.lenco.co/access/v2/accounts/wallet-uuid-123/balance' => Http::response(['message' => 'secret lenco failure'], 500),
        ]);

        $health = $this->getJson('/status/health');
        $health->assertStatus(503)
            ->assertJsonPath('status', StatusMonitoringService::STATUS_MAJOR);

        $encoded = json_encode($health->json());
        $this->assertStringNotContainsString('secret failure detail', $encoded);
        $this->assertStringNotContainsString('secret rates failure', $encoded);
        $this->assertStringNotContainsString('secret lenco failure', $encoded);

        $this->assertDatabaseHas('service_incidents', [
            'title' => 'Automated platform health alert',
            'status' => 'investigating',
        ]);
    }

    public function test_incident_history_is_included_when_present(): void
    {
        ServiceIncident::create([
            'title' => 'Scheduled maintenance window',
            'status' => 'resolved',
            'impact' => StatusMonitoringService::STATUS_PARTIAL,
            'affected_services' => ['api'],
            'message' => 'Brief API maintenance completed.',
            'started_at' => now()->subHours(2),
            'resolved_at' => now()->subHour(),
        ]);

        Http::fake([
            'https://bit2kwacha.xyz/' => Http::response('ok', 200),
            'https://bit2kwacha.xyz/up' => Http::response('ok', 200),
            'https://api.opennode.com/v1/account/balance' => Http::response(['data' => ['balance' => ['BTC' => 1]]], 200),
            'https://api.opennode.com/v1/rates' => Http::response(['data' => ['BTCZMW' => ['ZMW' => 1]]], 200),
            'https://api.lenco.co/access/v2/accounts/*' => Http::response(['status' => true, 'data' => ['availableBalance' => 1]], 200),
        ]);

        $this->getJson('/status/health')
            ->assertOk()
            ->assertJsonFragment([
                'title' => 'Scheduled maintenance window',
                'message' => 'Brief API maintenance completed.',
            ]);
    }
}
