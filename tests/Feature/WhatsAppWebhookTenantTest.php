<?php

namespace Tests\Feature;

use App\Jobs\ProcessWhatsAppInboundMessage;
use App\Models\Hospital;
use App\Services\BookingChatService;
use App\Services\Chat\ChatResponse;
use App\Services\HospitalSettings;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppWebhookTenantTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_resolves_the_correct_hospital_by_phone_number_id(): void
    {
        $pearl = $this->createHospitalWithWhatsAppCredentials('pearl-default-test', '123456789012345', 'pearl-app-secret-value');
        $demo = $this->createHospitalWithWhatsAppCredentials('demo-test', '123456789012346', 'demo-app-secret-value');
        app()->instance('currentHospital', $pearl);
        config(['whatsapp.app_secret' => 'global-wrong-secret']);
        Queue::fake([ProcessWhatsAppInboundMessage::class]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789012346'],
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
        $signature = 'sha256='.hash_hmac('sha256', $body, 'demo-app-secret-value');
        $response = $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body);

        $response->assertOk()->assertContent('EVENT_RECEIVED');
        Queue::assertPushed(ProcessWhatsAppInboundMessage::class);
        $job = Queue::pushed(ProcessWhatsAppInboundMessage::class)->sole();
        $this->assertSame($demo->id, $job->hospitalId);

        $booking = \Mockery::mock(BookingChatService::class);
        $booking->shouldReceive('handle')
            ->once()
            ->with('254712345678', 'Hi', 'whatsapp')
            ->andReturnUsing(function () use ($demo): ChatResponse {
                $this->assertSame($demo->id, hospital()->id);

                return new ChatResponse('Hello from Demo Hospital.', 'IDLE');
            });
        $whatsApp = \Mockery::mock(WhatsAppService::class);
        $whatsApp->shouldReceive('sendMessage')
            ->once()
            ->with('254712345678', 'Hello from Demo Hospital.')
            ->andReturnUsing(function () use ($demo): array {
                $this->assertSame($demo->id, hospital()->id);

                return ['success' => true, 'message' => 'sent'];
            });

        $job->handle($booking, $whatsApp);
    }

    public function test_webhook_resolves_phone_number_id_from_encrypted_credentials_when_legacy_column_is_empty(): void
    {
        $hospital = $this->createHospitalWithWhatsAppCredentials('credential-only', null, 'credential-app-secret-value');
        Queue::fake([ProcessWhatsAppInboundMessage::class]);
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789012347'],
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
        $signature = 'sha256='.hash_hmac('sha256', $body, 'credential-app-secret-value');

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body)->assertOk();

        Queue::assertPushed(ProcessWhatsAppInboundMessage::class);
        $job = Queue::pushed(ProcessWhatsAppInboundMessage::class)->sole();
        $this->assertSame($hospital->id, $job->hospitalId);
    }

    private function createHospitalWithWhatsAppCredentials(
        string $slug,
        ?string $legacyPhoneNumberId,
        string $appSecret,
    ): Hospital {
        $hospital = Hospital::factory()->create([
            'slug' => $slug,
            'whatsapp_phone_number_id' => $legacyPhoneNumberId,
        ]);
        app(HospitalSettings::class)->for($hospital)->setCredential('whatsapp', [
            'phone_number_id' => $legacyPhoneNumberId ?? '123456789012347',
            'access_token' => 'EAA'.str_repeat('T', 60),
            'app_secret' => $appSecret,
        ]);
        if ($legacyPhoneNumberId === null) {
            $hospital->forceFill(['whatsapp_phone_number_id' => null])->save();
        }

        return $hospital;
    }
}
