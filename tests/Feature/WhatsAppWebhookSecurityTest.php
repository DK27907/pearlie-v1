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
        $this->createWhatsAppHospital('missing-secret-phone-id', null);
        config(['whatsapp.app_secret' => 'global-app-secret']);
        $payload = $this->payloadFor('missing-secret-phone-id');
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
        $this->createWhatsAppHospital('invalid-signature-phone-id', 'test-app-secret');

        $this->postJson('/api/webhooks/whatsapp', $this->payloadFor('invalid-signature-phone-id'), [
            'X-Hub-Signature-256' => 'sha256=invalid',
        ])->assertForbidden();
    }

    public function test_webhook_accepts_a_valid_signature(): void
    {
        $this->createWhatsAppHospital('valid-signature-phone-id', 'test-app-secret');
        $payload = $this->payloadFor('valid-signature-phone-id');
        $content = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $content, 'test-app-secret');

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

    public function test_webhook_uses_the_legacy_hospital_app_secret_when_saved_credentials_are_stale(): void
    {
        $hospital = $this->createWhatsAppHospital('canonical-secret-phone-id', 'stale-app-secret');
        $hospital->forceFill(['whatsapp_app_secret' => 'canonical-app-secret'])->save();
        $payload = $this->payloadFor('canonical-secret-phone-id');
        $content = json_encode($payload, JSON_THROW_ON_ERROR);
        $staleSignature = 'sha256='.hash_hmac('sha256', $content, 'stale-app-secret');
        $canonicalSignature = 'sha256='.hash_hmac('sha256', $content, 'canonical-app-secret');

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $staleSignature,
        ], $content)->assertForbidden();

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $canonicalSignature,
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
            'access_token' => 'whatsapp-access-token',
        ];
        if ($appSecret !== null) {
            $credentials['app_secret'] = $appSecret;
        }

        app(HospitalSettings::class)->for($hospital)->setCredential('whatsapp', $credentials);

        return $hospital;
    }
}
