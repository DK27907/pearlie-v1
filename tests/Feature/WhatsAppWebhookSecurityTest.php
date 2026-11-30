<?php

namespace Tests\Feature;

use App\Models\Hospital;
use App\Services\HospitalSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppWebhookSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_does_not_fall_back_to_a_global_app_secret(): void
    {
        $this->createWhatsAppHospital('123456789012345', null);
        config(['whatsapp.app_secret' => 'global-app-secret']);
        $payload = $this->payloadFor('123456789012345');
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $body, 'global-app-secret');

        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body)
            ->assertForbidden()
            ->assertSeeText('App Secret is not configured for this hospital.');
    }

    public function test_webhook_rejects_an_invalid_signature(): void
    {
        $this->createWhatsAppHospital('123456789012346', 'test-app-secret-value');

        $this->postJson('/api/webhooks/whatsapp', $this->payloadFor('123456789012346'), [
            'X-Hub-Signature-256' => 'sha256=invalid',
        ])->assertForbidden();
    }

    public function test_webhook_accepts_a_valid_signature(): void
    {
        $this->createWhatsAppHospital('123456789012347', 'test-app-secret-value');
        $payload = $this->payloadFor('123456789012347');
        $content = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $content, 'test-app-secret-value');

        $this->call(
            'POST',
            '/api/webhooks/whatsapp',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $signature,
            ],
            $content,
        )->assertOk()->assertContent('EVENT_RECEIVED');
    }

    public function test_webhook_uses_the_integration_app_secret_when_sources_disagree(): void
    {
        $hospital = $this->createWhatsAppHospital('123456789012348', 'integration-app-secret-value');
        $hospital->forceFill(['whatsapp_app_secret' => 'legacy-app-secret-value'])->save();
        $payload = $this->payloadFor('123456789012348');
        $content = json_encode($payload, JSON_THROW_ON_ERROR);
        $legacySignature = 'sha256='.hash_hmac('sha256', $content, 'legacy-app-secret-value');
        $integrationSignature = 'sha256='.hash_hmac('sha256', $content, 'integration-app-secret-value');

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $legacySignature,
        ], $content)->assertForbidden();

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $integrationSignature,
        ], $content)->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadFor(string $phoneNumberId): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => $phoneNumberId],
                    ],
                ]],
            ]],
        ];
    }

    private function createWhatsAppHospital(string $phoneNumberId, ?string $appSecret): Hospital
    {
        $hospital = Hospital::factory()->create([
            'whatsapp_phone_number_id' => $phoneNumberId,
        ]);
        $credentials = [
            'phone_number_id' => $phoneNumberId,
            'access_token' => 'EAA'.str_repeat('W', 60),
        ];
        if ($appSecret !== null) {
            $credentials['app_secret'] = $appSecret;
        }

        app(HospitalSettings::class)->for($hospital)->setCredential('whatsapp', $credentials);

        return $hospital;
    }
}
