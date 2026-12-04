<?php

namespace Tests\Feature\Admin;

use App\Models\Hospital;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FacilityAdminOnboardingChecklistTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_checklist_uses_only_the_current_hospitals_setup_state(): void
    {
        $hospital = Hospital::factory()->create();
        $otherHospital = Hospital::factory()->create();

        app()->instance('currentHospital', $otherHospital);
        $otherHospital->integrationCredentials()->createMany([
            [
                'provider' => 'whatsapp',
                'credentials' => [
                    'phone_number_id' => '1234567890',
                    'access_token' => 'other-tenant-whatsapp-secret',
                ],
                'is_active' => true,
            ],
            [
                'provider' => 'mpesa',
                'credentials' => [
                    'shortcode' => '174379',
                    'consumer_key' => 'other-tenant-mpesa-key',
                    'consumer_secret' => 'other-tenant-mpesa-secret',
                    'passkey' => 'other-tenant-mpesa-passkey',
                ],
                'is_active' => true,
            ],
        ]);
        $otherHospital->services()->create([
            'name' => 'Other tenant service',
            'price' => 100,
            'duration_minutes' => 30,
            'is_active' => true,
        ]);
        $otherHospital->forceFill([
            'settings' => [
                'facility_admin_onboarding' => [
                    'services_reviewed_at' => now()->toIso8601String(),
                ],
            ],
        ])->save();
        User::factory()->create([
            'hospital_id' => $otherHospital->id,
            'role' => 'doctor',
            'is_doctor' => true,
            'is_active' => true,
        ]);

        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => 'hospital_admin',
            'is_admin' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertSee('Welcome to MediDesk')
            ->assertSee('Step 1: Add your WhatsApp API Credentials')
            ->assertSee('data-onboarding-step="whatsapp" data-status="pending"', false)
            ->assertSee('data-onboarding-step="mpesa" data-status="pending"', false)
            ->assertSee('data-onboarding-step="services" data-status="pending"', false)
            ->assertSee('data-onboarding-step="doctors" data-status="pending"', false)
            ->assertDontSee('other-tenant-whatsapp-secret')
            ->assertDontSee('other-tenant-mpesa-secret');
    }

    public function test_dashboard_checklist_marks_saved_credentials_and_active_doctors_complete_without_exposing_secrets(): void
    {
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => 'hospital_admin',
            'is_admin' => true,
        ]);
        $hospital->integrationCredentials()->createMany([
            [
                'provider' => 'whatsapp',
                'credentials' => [
                    'phone_number_id' => '1234567890',
                    'access_token' => 'private-whatsapp-access-token',
                ],
                'is_active' => true,
            ],
            [
                'provider' => 'mpesa',
                'credentials' => [
                    'shortcode' => '174379',
                    'consumer_key' => 'private-mpesa-consumer-key',
                    'consumer_secret' => 'private-mpesa-consumer-secret',
                    'passkey' => 'private-mpesa-passkey',
                ],
                'is_active' => true,
            ],
        ]);
        User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => 'doctor',
            'is_doctor' => true,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertSee('data-onboarding-step="whatsapp" data-status="complete"', false)
            ->assertSee('data-onboarding-step="mpesa" data-status="complete"', false)
            ->assertSee('data-onboarding-step="services" data-status="pending"', false)
            ->assertSee('data-onboarding-step="doctors" data-status="complete"', false)
            ->assertDontSee('private-whatsapp-access-token')
            ->assertDontSee('private-mpesa-consumer-secret');
    }

    public function test_service_catalog_review_action_completes_the_dashboard_step(): void
    {
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => 'hospital_admin',
            'is_admin' => true,
        ]);
        $hospital->services()->create([
            'name' => 'General Consultation',
            'price' => 1500,
            'duration_minutes' => 30,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.services.mark-reviewed'))
            ->assertRedirect(route('admin.services.index'))
            ->assertSessionHas('status', 'Service catalog marked as reviewed.');

        $hospital->refresh();
        $this->assertNotNull(data_get($hospital->settings, 'facility_admin_onboarding.services_reviewed_at'));
        $this->get(route('admin.dashboard'))
            ->assertSee('data-onboarding-step="services" data-status="complete"', false);
    }

    public function test_service_catalog_cannot_be_marked_reviewed_without_services(): void
    {
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => 'hospital_admin',
            'is_admin' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.services.mark-reviewed'))
            ->assertUnprocessable();

        $hospital->refresh();
        $this->assertNull(data_get($hospital->settings, 'facility_admin_onboarding.services_reviewed_at'));
    }

    public function test_doctor_cannot_mark_service_catalog_reviewed(): void
    {
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $doctor = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => 'doctor',
            'is_doctor' => true,
        ]);
        $hospital->services()->create([
            'name' => 'General Consultation',
            'price' => 1500,
            'duration_minutes' => 30,
            'is_active' => true,
        ]);

        $this->actingAs($doctor)
            ->post(route('admin.services.mark-reviewed'))
            ->assertForbidden();

        $hospital->refresh();
        $this->assertNull(data_get($hospital->settings, 'facility_admin_onboarding.services_reviewed_at'));
    }
}
