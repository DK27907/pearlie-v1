<?php

namespace Tests\Feature;

use App\Jobs\ProcessWhatsAppInboundMessage;
use App\Models\Hospital;
use App\Models\MpesaPayment;
use App\Services\HospitalSettings;
use App\Services\MpesaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TenantResolutionIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unscoped_whatsapp_routes_do_not_use_the_default_tenant(): void
    {
        Hospital::factory()->create(['slug' => 'default-tenant-sentinel']);
        config([
            'pearlie.default_hospital_slug' => 'default-tenant-sentinel',
            'whatsapp.verify_token' => 'global-verify-token',
        ]);

        foreach (['/api/webhooks/whatsapp', '/api/whatsapp/webhook', '/webhooks/whatsapp'] as $path) {
            app()->forgetInstance('currentHospital');
            $response = $this->call('POST', $path, [], [], [], [
                'CONTENT_TYPE' => 'application/json',
            ], '{}');

            $response->assertBadRequest();
            $this->assertFalse(app()->bound('currentHospital'));
        }

        foreach (['/api/webhooks/whatsapp', '/api/whatsapp/webhook', '/webhooks/whatsapp'] as $path) {
            app()->forgetInstance('currentHospital');
            $this->get($path.'?hub_mode=subscribe&hub_verify_token=global-verify-token&hub_challenge=challenge')
                ->assertNotFound();
            $this->assertFalse(app()->bound('currentHospital'));
        }
    }

    public function test_platform_auth_routes_retain_the_legacy_default_tenant(): void
    {
        $hospital = Hospital::factory()->create(['slug' => 'default-tenant-sentinel']);
        config(['pearlie.default_hospital_slug' => 'default-tenant-sentinel']);

        $this->get('/login')->assertOk();

        $this->assertSame($hospital->id, hospital()->id);
    }

    public function test_unscoped_whatsapp_verification_resolves_a_unique_tenant_by_verify_token(): void
    {
        $hospital = Hospital::factory()->create(['slug' => 'verify-token-tenant']);
        (new HospitalSettings)->for($hospital)->setCredential('whatsapp', [
            'verify_token' => 'tenant-verify-token',
        ]);

        $this->get('/api/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=tenant-verify-token&hub_challenge=challenge')
            ->assertOk()
            ->assertSeeText('challenge');

        $this->assertSame($hospital->id, hospital()->id);
    }

    public function test_unscoped_mpesa_callbacks_reject_payloads_without_a_checkout_identity(): void
    {
        config(['mpesa.enforce_safaricom_ip_allowlist' => false]);
        Hospital::factory()->create(['slug' => 'default-tenant-sentinel']);
        config(['pearlie.default_hospital_slug' => 'default-tenant-sentinel']);

        foreach (['/api/mpesa/callback', '/mpesa/callback'] as $path) {
            app()->forgetInstance('currentHospital');
            $this->postJson($path, [])
                ->assertBadRequest()
                ->assertJsonPath('ResultCode', 1);
            $this->assertFalse(app()->bound('currentHospital'));
        }

        $this->assertDatabaseCount('mpesa_callback_inbox', 0);
    }

    public function test_mpesa_status_resolves_the_tenant_from_the_checkout_record(): void
    {
        $hospital = Hospital::factory()->create([
            'subscription_plan' => 'enterprise',
            'subscription_status' => 'active',
            'is_active' => true,
        ]);
        app()->instance('currentHospital', $hospital);
        MpesaPayment::factory()->create([
            'hospital_id' => $hospital->id,
            'checkout_request_id' => 'tenant-specific-checkout',
        ]);
        app()->forgetInstance('currentHospital');

        $mpesa = \Mockery::mock(MpesaService::class);
        $mpesa->shouldReceive('verifyPayment')
            ->once()
            ->with('tenant-specific-checkout')
            ->andReturnUsing(function () use ($hospital): array {
                $this->assertSame($hospital->id, hospital()->id);

                return ['ResponseCode' => '0'];
            });
        $this->app->instance(MpesaService::class, $mpesa);

        $this->getJson('/api/mpesa/status/tenant-specific-checkout')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.ResponseCode', '0');
    }

    public function test_tenant_scoped_whatsapp_path_must_match_the_payload_phone_number_id(): void
    {
        $pathHospital = Hospital::factory()->create(['slug' => 'path-hospital']);
        $payloadHospital = Hospital::factory()->create(['slug' => 'payload-hospital']);
        (new HospitalSettings)->for($pathHospital)->setCredential('whatsapp', [
            'phone_number_id' => '123456789012345',
            'access_token' => $this->validWhatsAppToken(),
            'app_secret' => 'path-app-secret-value',
        ]);
        (new HospitalSettings)->for($payloadHospital)->setCredential('whatsapp', [
            'phone_number_id' => '987654321098765',
            'access_token' => $this->validWhatsAppToken('B'),
            'app_secret' => 'payload-app-secret-value',
        ]);
        Queue::fake([ProcessWhatsAppInboundMessage::class]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '987654321098765'],
                        'messages' => [[
                            'from' => '254712345678',
                            'type' => 'text',
                            'text' => ['body' => 'Hi'],
                        ]],
                    ],
                ]],
            ]],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $body, 'payload-app-secret-value');

        $this->call('POST', '/api/whatsapp/webhook/'.$pathHospital->slug, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body)->assertNotFound();

        Queue::assertNothingPushed();
    }

    private function validWhatsAppToken(string $fill = 'A'): string
    {
        return 'EAA'.str_repeat($fill, 60);
    }
}
