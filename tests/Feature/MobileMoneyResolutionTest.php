<?php

namespace Tests\Feature;

use App\Services\MalawianMobileNumber;
use App\Services\ZambianMobileNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MobileMoneyResolutionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.lenco.token', 'test_lenco_token');
        Config::set('services.lenco.base_uri', 'https://api.lenco.co/access/v2');
    }

    public function test_successful_mtn_name_resolution_across_formats_and_056_prefix(): void
    {
        Http::fake([
            'https://api.lenco.co/access/v2/resolve/mobile-money' => Http::response([
                'status' => true,
                'message' => '',
                'data' => [
                    'type' => 'mobile-money',
                    'accountName' => 'JANE BANDA',
                    'phone' => '0561234567',
                    'operator' => 'mtn',
                    'country' => 'zm',
                ],
            ], 200),
        ]);

        foreach (['0961234567', '0761234567', '0561234567', '+260561234567', '260961234567'] as $phone) {
            $response = $this->postJson('/api/resolve-mobile-money', [
                'phone' => $phone,
                'operator' => 'MTN',
            ]);

            $response->assertStatus(200)
                ->assertJson([
                    'status' => 'success',
                    'data' => [
                        'account_name' => 'JANE BANDA',
                        'operator' => 'mtn',
                    ],
                ]);
        }

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.lenco.co/access/v2/resolve/mobile-money'
                && $request['country'] === 'zm'
                && $request['operator'] === 'mtn'
                && preg_match('/^0[579]6\d{7}$/', $request['phone']) === 1;
        });
    }

    public function test_successful_airtel_name_resolution_including_057_prefix(): void
    {
        Http::fake([
            'https://api.lenco.co/access/v2/resolve/mobile-money' => Http::response([
                'status' => true,
                'message' => '',
                'data' => [
                    'type' => 'mobile-money',
                    'accountName' => 'JOHN PHIRI',
                    'phone' => '0579876543',
                    'operator' => 'airtel',
                    'country' => 'zm',
                ],
            ], 200),
        ]);

        foreach (['0979876543', '0779876543', '0579876543', '+260579876543'] as $phone) {
            $response = $this->postJson('/api/resolve-mobile-money', [
                'phone' => $phone,
                'operator' => 'airtel',
            ]);

            $response->assertStatus(200)
                ->assertJson([
                    'status' => 'success',
                    'data' => [
                        'account_name' => 'JOHN PHIRI',
                        'operator' => 'airtel',
                    ],
                ]);
        }
    }

    public function test_successful_zamtel_name_resolution_including_055_prefix(): void
    {
        Http::fake([
            'https://api.lenco.co/access/v2/resolve/mobile-money' => Http::response([
                'status' => true,
                'message' => '',
                'data' => [
                    'type' => 'mobile-money',
                    'accountName' => 'MARY MWANZA',
                    'phone' => '0551122334',
                    'operator' => 'zamtel',
                    'country' => 'zm',
                ],
            ], 200),
        ]);

        foreach (['0951122334', '0751122334', '0551122334', '+260551122334'] as $phone) {
            $response = $this->postJson('/api/resolve-mobile-money', [
                'phone' => $phone,
                'operator' => 'zamtel',
            ]);

            $response->assertStatus(200)
                ->assertJson([
                    'status' => 'success',
                    'data' => [
                        'account_name' => 'MARY MWANZA',
                        'operator' => 'zamtel',
                    ],
                ]);
        }
    }

    public function test_invalid_phone_numbers_are_rejected(): void
    {
        Http::fake();

        foreach (['12345', '096123', '+254712345678', '0881234567', 'abcdefghij'] as $invalidPhone) {
            $response = $this->postJson('/api/resolve-mobile-money', [
                'phone' => $invalidPhone,
            ]);

            $response->assertStatus(422)
                ->assertJson([
                    'status' => 'error',
                ]);
        }

        Http::assertNothingSent();
    }

    public function test_unsupported_mobile_money_providers_and_prefix_mismatches_are_rejected(): void
    {
        Http::fake();

        $unsupportedProvider = $this->postJson('/api/resolve-mobile-money', [
            'phone' => '0961234567',
            'operator' => 'vodacom',
        ]);
        $unsupportedProvider->assertStatus(422)->assertJsonValidationErrors(['operator']);

        $unsupportedPrefix = $this->postJson('/api/resolve-mobile-money', [
            'phone' => '0981234567',
        ]);
        $unsupportedPrefix->assertStatus(422)->assertJson(['status' => 'error']);

        $mismatchedOperator = $this->postJson('/api/resolve-mobile-money', [
            'phone' => '0971234567',
            'operator' => 'mtn',
        ]);
        $mismatchedOperator->assertStatus(422)->assertJson(['status' => 'error']);

        Http::assertNothingSent();
    }

    public function test_unregistered_number_from_lenco_returns_422_and_provider_error_returns_502(): void
    {
        Http::fake([
            'https://api.lenco.co/access/v2/resolve/mobile-money' => Http::sequence()
                ->push(['status' => false, 'message' => 'Account details was not found', 'data' => null], 400)
                ->push(['status' => false, 'message' => 'Internal server error'], 500)
                ->whenEmpty(function () {
                    throw new ConnectionException('Connection timed out');
                }),
        ]);

        $notFound = $this->postJson('/api/resolve-mobile-money', [
            'phone' => '0961234567',
        ]);
        $notFound->assertStatus(422)->assertJson(['status' => 'error']);

        $serverError = $this->postJson('/api/resolve-mobile-money', [
            'phone' => '0961234567',
        ]);
        $serverError->assertStatus(502)->assertJson(['status' => 'error']);

        $networkError = $this->postJson('/api/resolve-mobile-money', [
            'phone' => '0961234567',
        ]);
        $networkError->assertStatus(502)->assertJson(['status' => 'error']);
    }

    public function test_zambian_mobile_number_helper_maps_all_prefixes_accurately(): void
    {
        $this->assertSame('0561234567', ZambianMobileNumber::normalize('+260561234567'));
        $this->assertSame('0571234567', ZambianMobileNumber::normalize('2600571234567'));
        $this->assertSame('0551234567', ZambianMobileNumber::normalize('260551234567'));
        $this->assertSame('mtn', ZambianMobileNumber::operator('0561234567'));
        $this->assertSame('airtel', ZambianMobileNumber::operator('0571234567'));
        $this->assertSame('zamtel', ZambianMobileNumber::operator('0551234567'));

        $this->expectException(\InvalidArgumentException::class);
        ZambianMobileNumber::operator('0981234567');
    }

    public function test_malawian_mobile_number_helper_maps_airtel_and_tnm(): void
    {
        $this->assertSame('0999123456', MalawianMobileNumber::normalize('+265999123456'));
        $this->assertSame('0888123456', MalawianMobileNumber::normalize('265888123456'));
        $this->assertSame('0987123456', MalawianMobileNumber::normalize('0987123456'));
        $this->assertSame('+265999123456', MalawianMobileNumber::toE164('0999123456'));
        $this->assertSame('airtel', MalawianMobileNumber::operator('0999123456'));
        $this->assertSame('tnm', MalawianMobileNumber::operator('0888123456'));

        $this->expectException(\InvalidArgumentException::class);
        MalawianMobileNumber::normalize('0961234567');
    }
}
