<?php

namespace Tests\Feature;

use App\Jobs\ProcessWhatsAppInboundMessage;
use App\Jobs\SendAppointmentConfirmation;
use App\Models\AppointmentRequest;
use App\Models\Hospital;
use App\Services\BookingChatService;
use App\Services\Chat\ChatResponse;
use App\Services\HospitalSettings;
use App\Services\WhatsAppBookingService;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_verification(): void
    {
        $hospital = Hospital::factory()->create();
        app(HospitalSettings::class)->for($hospital)->setCredential('whatsapp', [
            'verify_token' => 'verify-secret',
        ]);

        $this->get('/api/whatsapp/webhook?hub_mode=subscribe&hub_verify_token=verify-secret&hub_challenge=challenge-123')
            ->assertOk()
            ->assertSeeText('challenge-123');
    }

    public function test_webhook_rejects_invalid_signature(): void
    {
        $this->createWhatsAppWebhookHospital('123456789012345', 'webhook-secret-value');

        $this->postJson('/api/whatsapp/webhook', [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789012345'],
                    ],
                ]],
            ]],
        ], [
            'X-Hub-Signature-256' => 'sha256=invalid',
        ])->assertForbidden();
    }

    public function test_whatsapp_message_uses_the_configured_access_token(): void
    {
        app()->instance('currentHospital', Hospital::factory()->create());
        $accessToken = $this->validWhatsAppAccessToken();

        config([
            'whatsapp.access_token' => $accessToken,
            'whatsapp.phone_number_id' => 'test-phone-number-id',
            'whatsapp.api_version' => 'v20.0',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.test']]]),
        ]);

        $result = app(WhatsAppService::class)->sendMessage('254712345678', 'Test message');

        $this->assertTrue($result['success']);
        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer '.$accessToken));
    }

    public function test_whatsapp_message_uses_the_integration_phone_id_when_sources_disagree(): void
    {
        $accessToken = $this->validWhatsAppAccessToken();
        $hospital = Hospital::factory()->create([
            'whatsapp_phone_number_id' => '123456789012346',
        ]);
        app()->instance('currentHospital', $hospital);
        app(HospitalSettings::class)->for($hospital)->setCredential('whatsapp', [
            'phone_number_id' => '123456789012347',
            'access_token' => $accessToken,
            'app_secret' => 'webhook-secret-value',
        ]);
        $hospital->forceFill(['whatsapp_phone_number_id' => '123456789012346'])->save();
        config(['whatsapp.api_version' => 'v20.0']);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.canonical']]]),
        ]);

        $result = app(WhatsAppService::class)->sendMessage('254712345678', 'Test message');

        $this->assertTrue($result['success']);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://graph.facebook.com/v20.0/123456789012347/messages'
            && $request->hasHeader('Authorization', 'Bearer '.$accessToken));
    }

    public function test_whatsapp_interactive_list_is_bounded_and_uses_quick_reply_values(): void
    {
        $accessToken = $this->validWhatsAppAccessToken();
        config([
            'whatsapp.access_token' => $accessToken,
            'whatsapp.phone_number_id' => 'test-phone-number-id',
            'whatsapp.api_version' => 'v20.0',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.list']]]),
        ]);
        $quickReplies = collect(range(1, 12))
            ->map(fn (int $number): array => [
                'id' => 'service-'.$number,
                'label' => 'Service '.$number,
                'value' => '__service:'.$number.'__',
            ])
            ->all();

        $result = app(WhatsAppService::class)->sendInteractiveList(
            '254712345678',
            'Choose a service.',
            $quickReplies,
        );

        $this->assertTrue($result['success']);
        Http::assertSent(fn ($request): bool => $request['type'] === 'interactive'
            && $request['interactive']['type'] === 'list'
            && count($request['interactive']['action']['sections'][0]['rows']) === 10
            && $request['interactive']['action']['sections'][0]['rows'][0]['id'] === '__service:1__');
    }

    public function test_whatsapp_yes_no_replies_use_interactive_buttons(): void
    {
        $accessToken = $this->validWhatsAppAccessToken();
        config([
            'whatsapp.access_token' => $accessToken,
            'whatsapp.phone_number_id' => 'test-phone-number-id',
            'whatsapp.api_version' => 'v20.0',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.buttons']]]),
        ]);

        $result = app(WhatsAppService::class)->sendInteractiveButtons(
            '254712345678',
            'Confirm your booking?',
            [
                ['id' => 'yes', 'label' => 'Yes', 'value' => 'yes'],
                ['id' => 'no', 'label' => 'No', 'value' => 'no'],
            ],
        );

        $this->assertTrue($result['success']);
        Http::assertSent(fn ($request): bool => $request['type'] === 'interactive'
            && $request['interactive']['type'] === 'button'
            && $request['interactive']['action']['buttons'][0]['reply']['id'] === 'yes'
            && $request['interactive']['action']['buttons'][1]['reply']['id'] === 'no');
    }

    public function test_whatsapp_webhook_passes_interactive_list_reply_id_to_booking_flow(): void
    {
        $this->createWhatsAppWebhookHospital('123456789012346', 'webhook-secret-value');
        Queue::fake();
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789012346'],
                        'messages' => [[
                            'id' => 'wamid.interactive-42',
                            'from' => '254712345678',
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'list_reply',
                                'list_reply' => ['id' => '__service:42__', 'title' => 'Consultation'],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $body, 'webhook-secret-value');

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body)->assertOk();

        Queue::assertPushed(ProcessWhatsAppInboundMessage::class, fn (ProcessWhatsAppInboundMessage $job): bool => $job->from === '254712345678'
            && $job->message === '__service:42__'
            && $job->providerMessageId === 'wamid.interactive-42');
    }

    public function test_whatsapp_webhook_preserves_rebooking_selection_id_for_state_transition(): void
    {
        $this->createWhatsAppWebhookHospital('123456789012346', 'webhook-secret-value');
        Queue::fake();
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789012346'],
                        'messages' => [[
                            'id' => 'wamid.rebook-yes',
                            'from' => '254712345678',
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'list_reply',
                                'list_reply' => ['id' => 'rebook_yes', 'title' => 'Yes, rebook'],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $body, 'webhook-secret-value');

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body)->assertOk();

        Queue::assertPushed(ProcessWhatsAppInboundMessage::class, fn (ProcessWhatsAppInboundMessage $job): bool => $job->message === 'rebook_yes'
            && $job->providerMessageId === 'wamid.rebook-yes');
    }

    public function test_whatsapp_webhook_queues_button_and_template_replies_for_chat_processing(): void
    {
        $this->createWhatsAppWebhookHospital('123456789012346', 'webhook-secret-value');
        Queue::fake();
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789012346'],
                        'messages' => [
                            [
                                'id' => 'wamid.button-reply',
                                'from' => '254712345678',
                                'type' => 'interactive',
                                'interactive' => [
                                    'type' => 'button_reply',
                                    'button_reply' => ['id' => 'directions', 'title' => 'Directions'],
                                ],
                            ],
                            [
                                'id' => 'wamid.template-button',
                                'from' => '254712345679',
                                'type' => 'button',
                                'button' => ['payload' => 'Hello', 'text' => 'Send Message'],
                            ],
                        ],
                    ],
                ]],
            ]],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $body, 'webhook-secret-value');

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body)->assertOk();

        Queue::assertPushed(ProcessWhatsAppInboundMessage::class, fn (ProcessWhatsAppInboundMessage $job): bool => $job->providerMessageId === 'wamid.button-reply'
            && $job->message === 'directions');
        Queue::assertPushed(ProcessWhatsAppInboundMessage::class, fn (ProcessWhatsAppInboundMessage $job): bool => $job->providerMessageId === 'wamid.template-button'
            && $job->message === 'Hello');
    }

    public function test_whatsapp_webhook_normalizes_interactive_reminder_buttons(): void
    {
        $this->createWhatsAppWebhookHospital('123456789012346', 'webhook-secret-value');
        Queue::fake();
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789012346'],
                        'messages' => [
                            [
                                'id' => 'wamid.confirm-button',
                                'from' => '254712345678',
                                'type' => 'interactive',
                                'interactive' => [
                                    'type' => 'button_reply',
                                    'button_reply' => ['id' => 'confirm_appointment', 'title' => 'Confirm'],
                                ],
                            ],
                            [
                                'id' => 'wamid.reschedule-button',
                                'from' => '254712345678',
                                'type' => 'interactive',
                                'interactive' => [
                                    'type' => 'button_reply',
                                    'button_reply' => ['id' => 'manage_appointment', 'title' => 'Reschedule'],
                                ],
                            ],
                            [
                                'id' => 'wamid.confirm-yes-button',
                                'from' => '254712345678',
                                'type' => 'interactive',
                                'interactive' => [
                                    'type' => 'button_reply',
                                    'button_reply' => ['id' => 'confirm_yes', 'title' => 'Yes'],
                                ],
                            ],
                            [
                                'id' => 'wamid.yes-title-button',
                                'from' => '254712345678',
                                'type' => 'interactive',
                                'interactive' => [
                                    'type' => 'button_reply',
                                    'button_reply' => ['id' => 'button_1', 'title' => 'Yes'],
                                ],
                            ],
                            [
                                'id' => 'wamid.confirm-no-button',
                                'from' => '254712345678',
                                'type' => 'interactive',
                                'interactive' => [
                                    'type' => 'button_reply',
                                    'button_reply' => ['id' => 'confirm_no', 'title' => 'No'],
                                ],
                            ],
                        ],
                    ],
                ]],
            ]],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $body, 'webhook-secret-value');

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body)->assertOk();

        Queue::assertPushed(ProcessWhatsAppInboundMessage::class, fn (ProcessWhatsAppInboundMessage $job): bool => $job->providerMessageId === 'wamid.confirm-button'
            && $job->message === '1'
            && $job->messageType === 'interactive');
        Queue::assertPushed(ProcessWhatsAppInboundMessage::class, fn (ProcessWhatsAppInboundMessage $job): bool => $job->providerMessageId === 'wamid.reschedule-button'
            && $job->message === '2');
        Queue::assertPushed(ProcessWhatsAppInboundMessage::class, fn (ProcessWhatsAppInboundMessage $job): bool => $job->providerMessageId === 'wamid.confirm-yes-button'
            && $job->message === '1');
        Queue::assertPushed(ProcessWhatsAppInboundMessage::class, fn (ProcessWhatsAppInboundMessage $job): bool => $job->providerMessageId === 'wamid.yes-title-button'
            && $job->message === '1');
        Queue::assertPushed(ProcessWhatsAppInboundMessage::class, fn (ProcessWhatsAppInboundMessage $job): bool => $job->providerMessageId === 'wamid.confirm-no-button'
            && $job->message === '2');
    }

    public function test_incoming_message_triggers_the_booking_flow(): void
    {
        $this->createWhatsAppWebhookHospital('123456789012346', 'webhook-secret-value');
        Queue::fake();

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789012346'],
                        'messages' => [[
                            'id' => 'wamid.incoming',
                            'from' => '254712345678',
                            'type' => 'text',
                            'text' => ['body' => 'Book an appointment'],
                        ]],
                    ],
                ]],
            ]],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $body, 'webhook-secret-value');

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body)->assertOk();

        $this->assertDatabaseMissing('appointment_requests', [
            'phone' => '254712345678',
            'session_id' => 'whatsapp:254712345678',
        ]);
        $this->assertDatabaseMissing('conversations', [
            'session_id' => 'whatsapp:254712345678',
            'channel' => 'whatsapp',
        ]);
        Queue::assertPushed(ProcessWhatsAppInboundMessage::class, fn (ProcessWhatsAppInboundMessage $job): bool => $job->message === 'Book an appointment'
            && $job->providerMessageId === 'wamid.incoming'
            && $job->webhookReceivedAt !== null
            && $job->messageType === 'text');
    }

    public function test_queued_whatsapp_job_sends_before_marking_read_and_logs_round_trip_timings(): void
    {
        $hospital = Hospital::factory()->create();
        $previousHospital = Hospital::factory()->create();
        app()->instance('currentHospital', $previousHospital);
        Log::spy();
        $booking = \Mockery::mock(BookingChatService::class);
        $booking->shouldReceive('handle')
            ->once()
            ->with('254712345678', 'Do you have ultrasound?', 'whatsapp')
            ->andReturnUsing(function () use ($hospital): ChatResponse {
                $this->assertSame($hospital->id, hospital()->id);

                return new ChatResponse('Yes, we offer Ultrasound Scan.', 'IDLE');
            });
        $whatsApp = \Mockery::mock(WhatsAppService::class);
        $whatsApp->shouldReceive('sendMessage')
            ->once()
            ->ordered()
            ->with('254712345678', 'Yes, we offer Ultrasound Scan.')
            ->andReturn(['success' => true, 'message' => 'sent']);
        $whatsApp->shouldReceive('markAsRead')
            ->once()
            ->ordered()
            ->with('wamid.typing', false);
        $job = new ProcessWhatsAppInboundMessage(
            (int) $hospital->id,
            '254712345678',
            'Do you have ultrasound?',
            'wamid.typing',
            '1793380000',
            microtime(true) - 0.02,
            'text',
            microtime(true) - 0.01,
        );

        $job->handle($booking, $whatsApp);

        $this->assertSame($previousHospital->id, hospital()->id);
        Log::shouldHaveReceived('info')
            ->once()
            ->with('WhatsApp round-trip timing.', \Mockery::on(static fn (array $context): bool => $context['hospital_id'] === $hospital->id
                && $context['message_type'] === 'text'
                && $context['queue_wait_ms'] >= 0
                && $context['webhook_to_job_start_ms'] >= 0
                && $context['chat_service_ms'] >= 0
                && $context['outbound_graph_ms'] >= 0
                && $context['webhook_to_graph_ms'] >= 0
                && $context['job_total_ms'] >= 0
                && $context['delivery_succeeded'] === true));
    }

    public function test_confirmed_booking_uses_one_queued_confirmation_instead_of_a_duplicate_chat_reply(): void
    {
        $hospital = Hospital::factory()->create();
        Queue::fake([SendAppointmentConfirmation::class]);
        $booking = \Mockery::mock(BookingChatService::class);
        $booking->shouldReceive('handle')
            ->once()
            ->with('254712345678', '1', 'whatsapp')
            ->andReturnUsing(function () use ($hospital): ChatResponse {
                $appointment = AppointmentRequest::factory()->for($hospital)->create([
                    'status' => AppointmentRequest::STATUS_CONFIRMED,
                    'booking_source' => 'chat',
                ]);

                return new ChatResponse(
                    'Your appointment is confirmed.',
                    'COMPLETED',
                    (int) $appointment->id,
                    confirmationNotificationQueued: true,
                );
            });
        $whatsApp = \Mockery::mock(WhatsAppService::class);
        $whatsApp->shouldNotReceive('sendMessage');
        $whatsApp->shouldReceive('markAsRead')
            ->once()
            ->with('wamid.confirmed-booking', false);
        $job = new ProcessWhatsAppInboundMessage(
            (int) $hospital->id,
            '254712345678',
            '1',
            'wamid.confirmed-booking',
            '1793380000',
        );

        $job->handle($booking, $whatsApp);

        Queue::assertPushed(SendAppointmentConfirmation::class, 1);
    }

    public function test_whatsapp_typing_indicator_is_sent_with_the_read_receipt(): void
    {
        app()->instance('currentHospital', Hospital::factory()->create());
        $accessToken = $this->validWhatsAppAccessToken();
        config([
            'whatsapp.access_token' => $accessToken,
            'whatsapp.phone_number_id' => 'test-phone-number-id',
            'whatsapp.api_version' => 'v20.0',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['success' => true]),
        ]);

        app(WhatsAppService::class)->markAsRead('wamid.typing', showTypingIndicator: true);

        Http::assertSent(fn ($request): bool => $request['status'] === 'read'
            && $request['message_id'] === 'wamid.typing'
            && $request['typing_indicator'] === ['type' => 'text']);
    }

    public function test_booking_flow_collects_email_and_creates_an_appointment_with_payment(): void
    {
        app()->instance(
            'currentHospital',
            Hospital::query()->where('slug', 'pearl')->firstOrFail(),
        );
        config([
            'pearlie.booking_fee' => 500,
            'mpesa.consumer_key' => 'consumer',
            'mpesa.consumer_secret' => 'secret',
            'mpesa.shortcode' => '174379',
            'mpesa.passkey' => 'passkey',
            'mpesa.callback_url' => 'https://example.test/api/mpesa/callback',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            '*oauth/v1/generate*' => Http::response(['access_token' => 'token']),
            '*mpesa/stkpush/v1/processrequest' => Http::response([
                'ResponseCode' => '0',
                'MerchantRequestID' => 'merchant-booking',
                'CheckoutRequestID' => 'checkout-booking',
                'CustomerMessage' => 'Success',
            ]),
        ]);

        $service = app(WhatsAppBookingService::class);
        $firstReply = $service->handleMessage(
            '254712345678',
            'Book appointment. My name is Jane Doe tomorrow for consultation.',
        );
        $this->assertStringContainsString('email address', $firstReply['response']);

        $result = $service->handleMessage('254712345678', 'jane@example.com');

        $this->assertSame('whatsapp_booking', $result['source']);
        $this->assertDatabaseHas('appointment_requests', [
            'id' => $result['appointment_id'],
            'email' => 'jane@example.com',
            'payment_status' => 'pending',
            'mpesa_checkout_request_id' => 'checkout-booking',
        ]);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'stkpush/v1/processrequest'));
    }

    public function test_swahili_booking_starts_a_localized_booking_flow(): void
    {
        $result = app(WhatsAppBookingService::class)->handleMessage(
            '254712345678',
            'Ninataka kuweka miadi',
        );

        $this->assertSame('whatsapp_booking', $result['source']);
        $this->assertStringContainsString('Tafadhali', $result['response']);
        $this->assertStringContainsString('jina lako kamili', $result['response']);
        $this->assertDatabaseHas('appointment_requests', [
            'id' => $result['appointment_id'],
            'phone' => '254712345678',
            'status' => 'pending',
        ]);
        $this->assertSame(
            'sw',
            Cache::get('whatsapp_booking_254712345678')['language'],
        );
    }

    public function test_phone_number_is_normalized_to_254_format(): void
    {
        $this->assertSame('254712345678', app(WhatsAppService::class)->formatPhone('0712 345 678'));
    }

    private function createWhatsAppWebhookHospital(string $phoneNumberId, string $appSecret): Hospital
    {
        $hospital = Hospital::factory()->create([
            'whatsapp_phone_number_id' => $phoneNumberId,
        ]);
        app(HospitalSettings::class)->for($hospital)->setCredential('whatsapp', [
            'phone_number_id' => $phoneNumberId,
            'access_token' => 'EAA'.str_repeat('W', 60),
            'app_secret' => $appSecret,
        ]);

        return $hospital;
    }

    private function validWhatsAppAccessToken(): string
    {
        return 'EAA'.str_repeat('A', 60);
    }
}
