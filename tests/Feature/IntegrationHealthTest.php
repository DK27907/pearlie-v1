<?php

namespace Tests\Feature;

use App\Models\Hospital;
use App\Models\HospitalIntegrationCredential;
use App\Services\HospitalSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntegrationHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_command_probes_configured_providers_without_exposing_credentials(): void
    {
        $hospital = Hospital::factory()->create(['slug' => 'health-hospital']);
        $settings = (new HospitalSettings)->for($hospital);
        $whatsAppToken = 'EAA'.str_repeat('w', 60);
        $settings->setCredential(HospitalIntegrationCredential::PROVIDER_WHATSAPP, [
            'phone_number_id' => '123456789012345',
            'access_token' => $whatsAppToken,
            'api_version' => 'v20.0',
        ]);
        $settings->setCredential(HospitalIntegrationCredential::PROVIDER_MPESA, [
            'consumer_key' => 'consumer-key-value',
            'consumer_secret' => 'consumer-secret-value',
            'shortcode' => '123456',
            'passkey' => str_repeat('p', 24),
            'environment' => 'sandbox',
        ]);
        $settings->setCredential(HospitalIntegrationCredential::PROVIDER_SMS, [
            'provider' => 'twilio',
            'account_sid' => 'AC'.str_repeat('a', 32),
            'auth_token' => str_repeat('t', 32),
            'from_number' => '+15005550006',
        ]);
        $settings->setCredential(HospitalIntegrationCredential::PROVIDER_GROQ, [
            'api_key' => 'groq-key-value-123456',
        ]);
        $settings->setCredential(HospitalIntegrationCredential::PROVIDER_EMAIL, [
            'mailer' => 'resend',
            'resend_api_key' => 're_resend-key-value-123456',
        ]);

        config([
            'mpesa.ca_bundle' => null,
            'services.groq.base_url' => 'https://api.groq.com/openai/v1',
            'mail.default' => 'log',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v20.0/123456789012345*' => Http::response([
                'id' => '123456789012345',
            ]),
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'short-lived-test-token',
            ]),
            'https://api.twilio.com/2010-04-01/Accounts/*' => Http::response([
                'status' => 'active',
            ]),
            'https://api.groq.com/openai/v1/models' => Http::response(['data' => []]),
            'https://api.resend.com/domains' => Http::response(['data' => []]),
        ]);

        $exitCode = Artisan::call('integrations:health', ['slug' => $hospital->slug]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('WhatsApp', $output);
        $this->assertStringContainsString('M-Pesa', $output);
        $this->assertStringContainsString('SMS', $output);
        $this->assertStringContainsString('Groq', $output);
        $this->assertStringContainsString('Email', $output);
        $this->assertStringContainsString('PASS', $output);
        $this->assertStringNotContainsString($whatsAppToken, $output);
        $this->assertStringNotContainsString('consumer-secret-value', $output);
        $this->assertStringNotContainsString('groq-key-value-123456', $output);
        $this->assertStringNotContainsString('resend-key-value-123456', $output);

        Http::assertSent(fn ($request): bool => $request->method() === 'GET');
    }

    public function test_health_command_returns_success_and_marks_absent_providers_not_configured(): void
    {
        $hospital = Hospital::factory()->create(['slug' => 'empty-health-hospital']);
        config([
            'integrations.allow_global_fallback' => false,
            'integrations.allow_mpesa_global_fallback' => false,
            'whatsapp.phone_number_id' => null,
            'whatsapp.access_token' => null,
            'mpesa.consumer_key' => null,
            'mpesa.consumer_secret' => null,
            'services.groq.api_key' => null,
            'services.resend.key' => null,
            'mail.default' => 'log',
        ]);
        Http::preventStrayRequests();

        $exitCode = Artisan::call('integrations:health', ['slug' => $hospital->slug]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('NOT CONFIGURED', $output);
        $this->assertStringContainsString('SKIPPED', $output);
    }

    public function test_health_command_fails_when_a_configured_provider_rejects_credentials(): void
    {
        $hospital = Hospital::factory()->create(['slug' => 'rejected-health-hospital']);
        $token = 'EAA'.str_repeat('x', 60);
        (new HospitalSettings)->for($hospital)->setCredential(HospitalIntegrationCredential::PROVIDER_WHATSAPP, [
            'phone_number_id' => '123456789012345',
            'access_token' => $token,
            'api_version' => 'v20.0',
        ]);
        config([
            'integrations.allow_global_fallback' => false,
            'integrations.allow_mpesa_global_fallback' => false,
            'whatsapp.phone_number_id' => null,
            'whatsapp.access_token' => null,
            'mpesa.consumer_key' => null,
            'mpesa.consumer_secret' => null,
            'services.groq.api_key' => null,
            'services.resend.key' => null,
            'mail.default' => 'log',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v20.0/123456789012345*' => Http::response([
                'error' => ['message' => 'token rejected '.$token],
            ], 401),
        ]);

        $exitCode = Artisan::call('integrations:health', ['slug' => $hospital->slug]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('FAIL', $output);
        $this->assertStringNotContainsString($token, $output);
    }

    public function test_health_command_probes_africas_talking_without_sending_sms(): void
    {
        $hospital = Hospital::factory()->create(['slug' => 'africas-talking-health-hospital']);
        (new HospitalSettings)->for($hospital)->setCredential(HospitalIntegrationCredential::PROVIDER_SMS, [
            'provider' => 'africastalking',
            'username' => 'production-user',
            'api_key' => 'africas-talking-key-123456',
        ]);
        config([
            'integrations.allow_global_fallback' => false,
            'services.groq.api_key' => null,
            'mail.default' => 'log',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.africastalking.com/version1/user*' => Http::response([
                'UserData' => ['username' => 'production-user', 'balance' => 'KES 0'],
            ]),
        ]);

        $exitCode = Artisan::call('integrations:health', ['slug' => $hospital->slug]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Africa\'s Talking accepted the API key.', $output);
        Http::assertSent(fn ($request): bool => $request->method() === 'GET'
            && str_contains($request->url(), '/version1/user')
            && $request->hasHeader('apiKey', 'africas-talking-key-123456'));
    }
}
