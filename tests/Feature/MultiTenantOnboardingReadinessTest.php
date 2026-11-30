<?php

namespace Tests\Feature;

use App\Models\Hospital;
use App\Models\HospitalIntegrationCredential;
use App\Models\User;
use App\Services\HospitalSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MultiTenantOnboardingReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_credential_writes_reject_invalid_values_without_persisting_them(): void
    {
        $cases = [
            ['whatsapp', ['phone_number_id' => 'not-a-number'], 'phone_number_id'],
            ['whatsapp', ['access_token' => 'test-access-token'], 'access_token'],
            ['whatsapp', ['app_secret' => 'short'], 'app_secret'],
            ['mpesa', ['shortcode' => 'ABC123'], 'shortcode'],
            ['mpesa', ['consumer_secret' => 'changeme'], 'consumer_secret'],
            ['sms', ['api_key' => 'your-token-here'], 'api_key'],
            ['sms', ['account_sid' => 'not-a-twilio-sid'], 'account_sid'],
            ['email', ['resend_api_key' => 'changeme'], 'resend_api_key'],
            ['groq', ['api_key' => 'xxxx'], 'api_key'],
        ];

        foreach ($cases as [$provider, $credentials, $field]) {
            $hospital = Hospital::factory()->create();

            try {
                (new HospitalSettings)->for($hospital)->setCredential($provider, $credentials);
                $this->fail("Expected {$provider} {$field} to be rejected.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }

            $this->assertDatabaseMissing('hospital_integration_credentials', [
                'hospital_id' => $hospital->id,
                'provider' => $provider,
            ]);
            $this->assertNull($hospital->whatsapp_phone_number_id);
            $this->assertNull($hospital->whatsapp_access_token);
        }
    }

    public function test_mpesa_credential_writes_keep_integration_and_legacy_sources_in_sync(): void
    {
        $hospital = Hospital::factory()->create();
        $credentials = [
            'consumer_key' => 'consumer-key-value',
            'consumer_secret' => 'consumer-secret-value',
            'shortcode' => '123456',
            'passkey' => 'passkey-value-123456',
        ];

        (new HospitalSettings)->for($hospital)->setCredential('mpesa', $credentials);

        $freshHospital = $hospital->fresh();
        $this->assertSame($credentials['consumer_key'], $freshHospital->mpesa_consumer_key);
        $this->assertSame($credentials['consumer_secret'], $freshHospital->mpesa_consumer_secret);
        $this->assertSame($credentials['shortcode'], $freshHospital->mpesa_shortcode);
        $this->assertSame($credentials['passkey'], $freshHospital->mpesa_passkey);
        $this->assertSame($credentials, (new HospitalSettings)->for($hospital)->credential('mpesa'));
    }

    public function test_audit_command_flags_disagreeing_sources_without_printing_credentials(): void
    {
        $hospital = Hospital::factory()->create(['slug' => 'audit-disagreement']);
        $token = $this->validWhatsAppToken();
        (new HospitalSettings)->for($hospital)->setCredential('whatsapp', [
            'phone_number_id' => '123456789012345',
            'access_token' => $token,
            'app_secret' => 'app-secret-value-12345',
            'verify_token' => 'verify-token-value',
        ]);
        $hospital->forceFill(['whatsapp_access_token' => $this->validWhatsAppToken('B')])->save();

        $exitCode = Artisan::call('integrations:audit', ['slug' => $hospital->slug]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('whatsapp', $output);
        $this->assertStringContainsString('NO', $output);
        $this->assertStringNotContainsString($token, $output);
    }

    public function test_hospital_verify_passes_for_a_fully_configured_tenant(): void
    {
        $hospital = Hospital::factory()->create([
            'slug' => 'ready-hospital',
            'is_active' => true,
            'subscription_status' => 'active',
        ]);
        (new HospitalSettings)->for($hospital)->setCredential('whatsapp', [
            'phone_number_id' => '123456789012345',
            'access_token' => $this->validWhatsAppToken(),
            'app_secret' => 'app-secret-value-12345',
            'verify_token' => 'verify-token-value',
        ]);

        $this->artisan('hospital:verify', ['slug' => $hospital->slug])
            ->expectsOutputToContain('WhatsApp webhook signature validation: PASS')
            ->assertExitCode(0);
    }

    public function test_hospital_verify_names_missing_whatsapp_requirements(): void
    {
        $hospital = Hospital::factory()->create([
            'slug' => 'partial-hospital',
            'is_active' => true,
            'subscription_status' => 'active',
        ]);
        (new HospitalSettings)->for($hospital)->setCredential('whatsapp', [
            'phone_number_id' => '123456789012345',
        ]);

        $this->artisan('hospital:verify', ['slug' => $hospital->slug])
            ->expectsOutputToContain('WhatsApp app_secret present: FAIL')
            ->expectsOutputToContain('WhatsApp access_token well-formed: FAIL')
            ->expectsOutputToContain('WhatsApp webhook signature validation: FAIL')
            ->assertExitCode(1);
    }

    public function test_duplicate_phone_number_id_integration_credential_is_rejected(): void
    {
        $phoneNumberId = '123456789012345';
        $firstHospital = Hospital::factory()->create();
        (new HospitalSettings)->for($firstHospital)->setCredential('whatsapp', [
            'phone_number_id' => $phoneNumberId,
        ]);

        $secondHospital = Hospital::factory()->create();
        $secondHospital->forceFill(['whatsapp_phone_number_id' => null])->save();
        $secondHospital->integrationCredentials()->create([
            'provider' => HospitalIntegrationCredential::PROVIDER_WHATSAPP,
            'credentials' => ['phone_number_id' => $phoneNumberId],
            'is_active' => true,
        ]);

        $auditExitCode = Artisan::call('integrations:audit', ['slug' => $firstHospital->slug]);
        $this->assertSame(1, $auditExitCode);
        $this->assertStringContainsString('phone_number_id is not unique', Artisan::output());

        $thirdHospital = Hospital::factory()->create();
        try {
            (new HospitalSettings)->for($thirdHospital)->setCredential('whatsapp', [
                'phone_number_id' => $phoneNumberId,
            ]);
            $this->fail('Expected duplicate WhatsApp phone number ID to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('phone_number_id', $exception->errors());
        }

        $this->assertSame(0, DB::table('hospital_integration_credentials')
            ->where('hospital_id', $thirdHospital->id)
            ->where('provider', HospitalIntegrationCredential::PROVIDER_WHATSAPP)
            ->count());
    }

    public function test_super_admin_cannot_create_a_second_hospital_with_the_same_phone_number_id(): void
    {
        Mail::fake();
        Hospital::factory()->create([
            'whatsapp_phone_number_id' => '123456789012345',
        ]);
        $superAdmin = User::factory()->create([
            'is_super_admin' => true,
            'role' => 'super_admin',
        ]);
        $superAdmin->syncRolesFromFlags();

        $this->actingAs($superAdmin)
            ->from(route('superadmin.hospitals.create'))
            ->post(route('superadmin.hospitals.store'), [
                'name' => 'Duplicate Facility',
                'slug' => 'duplicate-facility',
                'whatsapp_phone_number_id' => '123456789012345',
                'deposit_amount' => 500,
                'slot_duration_minutes' => 30,
                'no_show_grace_minutes' => 30,
                'hours_emergency' => '24/7',
                'hours_outpatient' => '8:00 AM - 6:00 PM',
                'default_language' => 'en',
                'supported_languages' => ['en', 'sw'],
                'subscription_plan' => 'professional',
                'admin_name' => 'Duplicate Admin',
                'admin_email' => 'duplicate-admin@example.test',
                'admin_password' => 'SecureStart!2026',
                'admin_password_confirmation' => 'SecureStart!2026',
            ])
            ->assertRedirect(route('superadmin.hospitals.create'))
            ->assertSessionHasErrors('whatsapp_phone_number_id');

        $this->assertDatabaseMissing('hospitals', ['slug' => 'duplicate-facility']);
    }

    private function validWhatsAppToken(string $fill = 'A'): string
    {
        return 'EAA'.str_repeat($fill, 60);
    }
}
