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

    public function test_malformed_canonical_integration_token_does_not_fall_through_to_valid_legacy_token(): void
    {
        $hospital = $this->createHospitalWithWhatsAppCredentials('test-access-token');
        $legacyToken = $this->validAccessToken();
        $hospital->forceFill(['whatsapp_access_token' => $legacyToken])->save();

        try {
            $this->resolveWhatsAppCredentials($hospital);
            $this->fail('A malformed canonical integration token should not fall through to the legacy source.');
        } catch (MissingProviderCredentialsException $exception) {
            $this->assertStringContainsString('malformed', $exception->getMessage());
            $this->assertStringContainsString('integration credentials', $exception->getMessage());
        }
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
            'demo-phone-id',
            'demo-app-secret',
        );
        app()->instance('currentHospital', Hospital::query()->where('slug', 'pearl')->firstOrFail());
        Queue::fake([ProcessWhatsAppInboundMessage::class]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v21.0/demo-phone-id/messages' => Http::response([
                'messages' => [['id' => 'wamid.outbound-test']],
            ]),
        ]);
        config(['whatsapp.api_version' => 'v21.0']);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => 'demo-phone-id'],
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
        $signature = 'sha256='.hash_hmac('sha256', $body, 'demo-app-secret');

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
            === 'https://graph.facebook.com/v21.0/demo-phone-id/messages'
            && $request->hasHeader('Authorization', 'Bearer '.$accessToken));
    }

    public function test_sync_command_updates_both_encrypted_sources_and_preserves_other_credentials(): void
    {
        $hospital = $this->createHospitalWithWhatsAppCredentials(
            'test-access-token',
            'demo',
            'demo-phone-id',
            'demo-app-secret',
        );
        $settings = app(HospitalSettings::class)->for($hospital);
        $settings->setCredential(HospitalIntegrationCredential::PROVIDER_WHATSAPP, [
            'phone_number_id' => 'demo-phone-id',
            'app_secret' => 'demo-app-secret',
            'api_version' => 'v21.0',
            'access_token' => 'test-access-token',
        ]);
        $accessToken = $this->validAccessToken();

        putenv('WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT='.$accessToken);
        $this->artisan('whatsapp:sync-demo-token')
            ->expectsOutput('Demo Hospital WhatsApp credentials were synchronized.')
            ->assertSuccessful();

        $credentials = $settings->credential(HospitalIntegrationCredential::PROVIDER_WHATSAPP);
        $hospital->refresh();
        $this->assertSame($accessToken, $credentials['access_token']);
        $this->assertSame($accessToken, $hospital->whatsapp_access_token);
        $this->assertSame('demo-app-secret', $credentials['app_secret']);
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
            'demo-phone-id',
            'demo-app-secret',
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
            'demo-phone-id',
            'demo-app-secret',
        );
        $settings = app(HospitalSettings::class)->for($hospital);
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
        string $phoneNumberId = 'token-test-phone-id',
        string $appSecret = 'token-test-app-secret',
    ): Hospital {
        $hospital = Hospital::factory()->create([
            'slug' => $slug,
            'whatsapp_phone_number_id' => $phoneNumberId,
        ]);
        app(HospitalSettings::class)->for($hospital)->setCredential('whatsapp', [
            'phone_number_id' => $phoneNumberId,
            'access_token' => $accessToken,
            'app_secret' => $appSecret,
            'api_version' => 'v21.0',
        ]);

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
