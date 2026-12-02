<?php

namespace Tests\Feature;

use App\Console\Commands\SyncDemoWhatsAppToken;
use App\Exceptions\MissingProviderCredentialsException;
use App\Jobs\ProcessWhatsAppInboundMessage;
use App\Models\Hospital;
use App\Models\HospitalIntegrationCredential;
use App\Services\BookingChatService;
use App\Services\Chat\ChatResponse;
use App\Services\HospitalSettings;
use App\Services\IntegrationCredentialValidator;
use App\Services\ProviderCredentialResolver;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

class WhatsAppTokenResolutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_resolves_well_formed_legacy_token_when_integration_token_is_malformed(): void
    {
        $hospital = $this->createHospitalWithWhatsAppCredentials('test-access-token', 'demo');
        $legacyToken = $this->validAccessToken();
        $hospital->forceFill(['whatsapp_access_token' => $legacyToken])->save();

        $resolved = $this->resolveWhatsAppCredentials($hospital);

        $this->assertSame($legacyToken, $resolved['access_token']);
    }

    public function test_resolves_valid_integration_token_when_legacy_token_is_missing(): void
    {
        $integrationToken = $this->validAccessToken();
        $hospital = $this->createHospitalWithWhatsAppCredentials($integrationToken);
        $hospital->forceFill(['whatsapp_access_token' => null])->save();

        $resolved = $this->resolveWhatsAppCredentials($hospital);

        $this->assertSame($integrationToken, $resolved['access_token']);
    }

    public function test_resolves_valid_legacy_token_when_integration_token_is_missing(): void
    {
        $hospital = $this->createHospitalWithWhatsAppCredentials(null);
        $legacyToken = $this->validAccessToken();
        $hospital->forceFill(['whatsapp_access_token' => $legacyToken])->save();

        $resolved = $this->resolveWhatsAppCredentials($hospital);

        $this->assertSame($legacyToken, $resolved['access_token']);
    }

    public function test_rejects_malformed_token_before_any_outbound_request(): void
    {
        $hospital = $this->createHospitalWithWhatsAppCredentials('test-access-token');
        $hospital->forceFill(['whatsapp_access_token' => null])->save();
        app()->instance('currentHospital', $hospital);
        Http::preventStrayRequests();

        try {
            app(WhatsAppService::class)->sendMessage('254712345678', 'Test message');
            $this->fail('A malformed WhatsApp access token should be rejected.');
        } catch (MissingProviderCredentialsException $exception) {
            $this->assertStringContainsString('malformed', $exception->getMessage());
            $this->assertStringContainsString($hospital->slug, $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_blank_global_token_is_treated_as_unconfigured_when_resolving_tenant_verify_token(): void
    {
        $hospital = Hospital::factory()->create([
            'whatsapp_verify_token' => 'tenant-verify-token',
        ]);
        config([
            'integrations.allow_global_fallback' => true,
            'whatsapp.access_token' => '',
            'whatsapp.phone_number_id' => '',
        ]);

        $resolved = app(ProviderCredentialResolver::class)->resolve(
            $hospital,
            'WhatsApp',
            (array) config('whatsapp'),
            [
                'phone_number_id' => 'whatsapp_phone_number_id',
                'access_token' => 'whatsapp_access_token',
                'verify_token' => 'whatsapp_verify_token',
            ],
            ['verify_token'],
        );

        $this->assertSame('tenant-verify-token', $resolved['verify_token']);
        $this->assertArrayNotHasKey('access_token', $resolved);
    }

    public function test_rejects_malformed_legacy_fallback_when_integration_token_is_missing(): void
    {
        $hospital = $this->createHospitalWithWhatsAppCredentials(null);
        $hospital->forceFill(['whatsapp_access_token' => 'short-legacy-token'])->save();

        try {
            $this->resolveWhatsAppCredentials($hospital);
            $this->fail('A malformed legacy WhatsApp token should be rejected.');
        } catch (MissingProviderCredentialsException $exception) {
            $this->assertStringContainsString('malformed', $exception->getMessage());
            $this->assertStringContainsString('legacy hospital column', $exception->getMessage());
        }
    }

    public function test_signed_webhook_job_sends_with_valid_canonical_integration_token(): void
    {
        $accessToken = $this->validAccessToken();
        $hospital = $this->createHospitalWithWhatsAppCredentials(
            $accessToken,
            'demo',
            '123456789012345',
            'demo-app-secret-value',
        );
        app()->instance('currentHospital', Hospital::query()->where('slug', 'pearl')->firstOrFail());
        Queue::fake([ProcessWhatsAppInboundMessage::class]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v21.0/123456789012345/messages' => Http::response([
                'messages' => [['id' => 'wamid.outbound-test']],
            ]),
        ]);
        config(['whatsapp.api_version' => 'v21.0']);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789012345'],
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

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body)->assertOk();

        $job = Queue::pushed(ProcessWhatsAppInboundMessage::class)->sole();
        $this->assertSame($hospital->id, $job->hospitalId);
        $this->assertTrue(app(WhatsAppService::class)->isConfigured());

        $booking = \Mockery::mock(BookingChatService::class);
        $booking->shouldReceive('handle')
            ->once()
            ->with('254712345678', 'Hi', 'whatsapp')
            ->andReturn(new ChatResponse('Hello from Demo.', 'IDLE'));

        $job->handle($booking, app(WhatsAppService::class));

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request): bool => $request->url()
            === 'https://graph.facebook.com/v21.0/123456789012345/messages'
            && $request->hasHeader('Authorization', 'Bearer '.$accessToken));
    }

    public function test_signed_demo_webhook_dispatches_when_integration_token_is_placeholder_and_legacy_token_is_valid(): void
    {
        $accessToken = $this->validAccessToken();
        $legacyAppSecret = 'legacy-demo-app-secret-value';
        $hospital = Hospital::factory()->create([
            'slug' => 'demo',
            'whatsapp_phone_number_id' => '123456789012345',
            'whatsapp_access_token' => $accessToken,
            'whatsapp_app_secret' => $legacyAppSecret,
            'whatsapp_api_version' => 'v21.0',
        ]);
        $hospital->forceFill(['id' => 6])->save();
        $hospital->integrationCredentials()->create([
            'provider' => HospitalIntegrationCredential::PROVIDER_WHATSAPP,
            'credentials' => [
                'phone_number_id' => 'test-phone-id',
                'access_token' => 'test-access-token',
                'app_secret' => 'stale-integration-app-secret',
                'api_version' => 'v21.0',
            ],
            'is_active' => true,
        ]);
        Queue::fake([ProcessWhatsAppInboundMessage::class]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v21.0/123456789012345/messages' => Http::response([
                'messages' => [['id' => 'wamid.demo-fallback-test']],
            ]),
        ]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456789012345'],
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
        $signature = 'sha256='.hash_hmac('sha256', $body, $legacyAppSecret);
        $response = $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body);

        $response->assertOk()->assertContent('EVENT_RECEIVED');
        Queue::assertPushed(ProcessWhatsAppInboundMessage::class);
        $job = Queue::pushed(ProcessWhatsAppInboundMessage::class)->sole();
        $this->assertSame(6, $job->hospitalId);

        $booking = \Mockery::mock(BookingChatService::class);
        $booking->shouldReceive('handle')
            ->once()
            ->with('254712345678', 'Hi', 'whatsapp')
            ->andReturn(new ChatResponse('Hello from Demo.', 'IDLE'));

        $job->handle($booking, app(WhatsAppService::class));

        Http::assertSent(fn (ClientRequest $request): bool => $request->url()
            === 'https://graph.facebook.com/v21.0/123456789012345/messages'
            && $request->hasHeader('Authorization', 'Bearer '.$accessToken));
    }

    public function test_sync_command_updates_both_encrypted_sources_and_preserves_other_credentials(): void
    {
        $hospital = $this->createHospitalWithWhatsAppCredentials(
            'test-access-token',
            'demo',
            '123456789012345',
            'demo-app-secret-value',
        );
        $settings = app(HospitalSettings::class)->for($hospital);
        $hospital->forceFill(['whatsapp_access_token' => 'test-access-token'])->save();
        $accessToken = $this->validAccessToken();

        putenv('WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT='.$accessToken);
        $this->artisan('whatsapp:sync-demo-token')
            ->expectsOutput('Demo Hospital WhatsApp credentials were synchronized.')
            ->assertSuccessful();

        $credentials = $settings->credential(HospitalIntegrationCredential::PROVIDER_WHATSAPP);
        $hospital->refresh();
        $this->assertSame($accessToken, $credentials['access_token']);
        $this->assertSame($accessToken, $hospital->whatsapp_access_token);
        $this->assertSame('demo-app-secret-value', $credentials['app_secret']);
        $this->assertSame('v21.0', $credentials['api_version']);
        $this->assertFalse(getenv('WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT') !== false);

        putenv('WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT='.$accessToken);
        $this->artisan('whatsapp:sync-demo-token')->assertSuccessful();
        $this->assertSame(
            $accessToken,
            app(HospitalSettings::class)->for($hospital)
                ->credential(HospitalIntegrationCredential::PROVIDER_WHATSAPP)['access_token'],
        );
    }

    public function test_sync_command_reads_a_valid_token_from_stdin_when_environment_variable_is_absent(): void
    {
        $hospital = $this->createHospitalWithWhatsAppCredentials(
            'test-access-token',
            'demo',
            '123456789012345',
            'demo-app-secret-value',
        );
        $accessToken = $this->validAccessToken();
        $settings = app(HospitalSettings::class)->for($hospital);

        putenv('WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT');
        unset($_ENV['WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT'], $_SERVER['WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT']);

        $command = app(SyncDemoWhatsAppToken::class);
        $command->setLaravel($this->app);
        $result = (new CommandTester($command))->run([], [$accessToken]);

        $credentials = $settings->credential(HospitalIntegrationCredential::PROVIDER_WHATSAPP);
        $hospital->refresh();

        $this->assertSame(0, $result->statusCode);
        $this->assertStringContainsString('Demo Hospital WhatsApp credentials were synchronized.', $result->getDisplay());
        $this->assertStringNotContainsString($accessToken, $result->getDisplay());
        $this->assertSame($accessToken, $credentials['access_token']);
        $this->assertSame($accessToken, $hospital->whatsapp_access_token);
        $this->assertNotSame('test-access-token', $credentials['access_token']);
        $this->assertNotSame('test-access-token', $hospital->whatsapp_access_token);
        $this->assertFalse(getenv('WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT') !== false);
    }

    public function test_sync_command_rejects_malformed_stdin_without_changing_credentials(): void
    {
        $hospital = $this->createHospitalWithWhatsAppCredentials(
            'test-access-token',
            'demo',
            '123456789012345',
            'demo-app-secret-value',
        );
        $settings = app(HospitalSettings::class)->for($hospital);
        $hospital->forceFill(['whatsapp_access_token' => 'test-access-token'])->save();
        putenv('WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT');
        unset($_ENV['WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT'], $_SERVER['WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT']);

        $command = app(SyncDemoWhatsAppToken::class);
        $command->setLaravel($this->app);
        $result = (new CommandTester($command))->run([], ['test-access-token']);

        $this->assertSame(1, $result->statusCode);
        $this->assertStringContainsString('The supplied WhatsApp access token is malformed; no credentials were changed.', $result->getDisplay());
        $this->assertStringNotContainsString('test-access-token', $result->getDisplay());
        $this->assertSame(
            'test-access-token',
            $settings->credential(HospitalIntegrationCredential::PROVIDER_WHATSAPP)['access_token'],
        );
        $this->assertSame('test-access-token', $hospital->fresh()->whatsapp_access_token);
    }

    private function createHospitalWithWhatsAppCredentials(
        mixed $accessToken,
        string $slug = 'token-test-hospital',
        string $phoneNumberId = '123456789012348',
        string $appSecret = 'token-test-app-secret-value',
    ): Hospital {
        $hospital = Hospital::factory()->create([
            'slug' => $slug,
            'whatsapp_phone_number_id' => $phoneNumberId,
        ]);
        $credentials = [
            'phone_number_id' => $phoneNumberId,
            'app_secret' => $appSecret,
            'api_version' => 'v21.0',
        ];
        $validator = app(IntegrationCredentialValidator::class);
        if ($accessToken !== null && ! $validator->isWellFormedWhatsAppAccessToken($accessToken)) {
            $hospital->integrationCredentials()->create([
                'provider' => HospitalIntegrationCredential::PROVIDER_WHATSAPP,
                'credentials' => [...$credentials, 'access_token' => $accessToken],
                'is_active' => true,
            ]);
            $hospital->forceFill(['whatsapp_app_secret' => $appSecret, 'whatsapp_access_token' => $accessToken])->save();
        } else {
            if ($accessToken !== null) {
                $credentials['access_token'] = $accessToken;
            }

            app(HospitalSettings::class)->for($hospital)->setCredential('whatsapp', $credentials);
        }

        return $hospital;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveWhatsAppCredentials(Hospital $hospital): array
    {
        return app(ProviderCredentialResolver::class)->resolve(
            $hospital,
            'WhatsApp',
            (array) config('whatsapp'),
            ['access_token' => 'whatsapp_access_token'],
            ['access_token'],
        );
    }

    private function validAccessToken(): string
    {
        return 'EAA'.str_repeat('A', 60);
    }
}
