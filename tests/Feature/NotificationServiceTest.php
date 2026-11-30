<?php

namespace Tests\Feature;

use App\Models\Hospital;
use App\Models\HospitalIntegrationCredential;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NotificationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_africas_talking_used_when_credentials_present()
    {
        app()->instance('currentHospital', Hospital::factory()->create());

        config([
            'services.sms_provider' => 'africastalking',
            'services.africastalking.username' => 'testuser',
            'services.africastalking.api_key' => 'testkey',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.africastalking.com/version1/messaging' => Http::response('ok', 200),
        ]);

        $svc = new NotificationService;
        $svc->sendSms('+254700000000', 'Test message');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'api.africastalking.com') && $request->method() === 'POST';
        });

    }

    public function test_twilio_is_used_when_selected_as_the_provider()
    {
        app()->instance('currentHospital', Hospital::factory()->create());

        config([
            'services.sms_provider' => 'twilio',
            'services.africastalking.username' => null,
            'services.africastalking.api_key' => null,
            'services.twilio.account_sid' => 'testsid',
            'services.twilio.auth_token' => 'testtoken',
            'services.twilio.from_number' => '+15005550006',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.twilio.com/2010-04-01/Accounts/*/Messages.json' => Http::response(['sid' => 'SM123'], 201),
        ]);

        $svc = new NotificationService;
        $svc->sendSms('+15005550006', 'Fallback message');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'api.twilio.com') && $request->method() === 'POST';
        });

    }

    public function test_twilio_api_key_credentials_are_supported(): void
    {
        app()->instance('currentHospital', Hospital::factory()->create());

        config([
            'services.sms_provider' => 'twilio',
            'services.africastalking.username' => null,
            'services.africastalking.api_key' => null,
            'services.twilio.account_sid' => 'ACtest',
            'services.twilio.api_key' => 'SKtest',
            'services.twilio.api_secret' => 'test-secret',
            'services.twilio.from_number' => '+15005550006',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.twilio.com/2010-04-01/Accounts/*/Messages.json' => Http::response(['sid' => 'SM123'], 201),
        ]);

        app(NotificationService::class)->sendSms('+254700000000', 'Confirmed');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'api.twilio.com/2010-04-01/Accounts/ACtest/Messages.json')
                && $request->method() === 'POST'
                && $request->hasHeader('Authorization');
        });
    }

    public function test_sms_is_not_configured_when_tenant_api_key_is_malformed(): void
    {
        app()->instance('currentHospital', Hospital::factory()->create());
        config(['integrations.allow_global_fallback' => false]);
        HospitalIntegrationCredential::factory()->create([
            'provider' => HospitalIntegrationCredential::PROVIDER_SMS,
            'credentials' => [
                'provider' => 'africastalking',
                'username' => 'demo',
                'api_key' => 'invalid',
            ],
        ]);

        $this->assertFalse(app(NotificationService::class)->smsIsConfigured());
    }

    public function test_sms_is_configured_when_tenant_africas_talking_credentials_are_well_formed(): void
    {
        app()->instance('currentHospital', Hospital::factory()->create());
        config(['integrations.allow_global_fallback' => false]);
        HospitalIntegrationCredential::factory()->create([
            'provider' => HospitalIntegrationCredential::PROVIDER_SMS,
            'credentials' => [
                'provider' => 'africastalking',
                'username' => 'demo',
                'api_key' => str_repeat('a', 32),
            ],
        ]);

        $this->assertTrue(app(NotificationService::class)->smsIsConfigured());
    }
}
