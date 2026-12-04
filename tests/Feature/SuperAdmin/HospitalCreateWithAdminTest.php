<?php

namespace Tests\Feature\SuperAdmin;

use App\Mail\HospitalAdminWelcomeMail;
use App\Models\Hospital;
use App\Models\Service;
use App\Models\User;
use App\Services\HospitalManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class HospitalCreateWithAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_create_hospital_and_admin_in_one_request(): void
    {
        Mail::fake();
        $superAdmin = $this->superAdmin();

        $response = $this->actingAs($superAdmin)->post(route('superadmin.hospitals.store'), $this->hospitalPayload());

        $temporaryPassword = $this->temporaryPasswordFromHandoff();
        $hospital = Hospital::withoutGlobalScopes()->where('slug', 'nairobi-medical-centre')->firstOrFail();
        $admin = User::withoutGlobalScopes()->where('email', 'admin@nairobi-medical.test')->firstOrFail();
        $services = Service::withoutGlobalScopes()->where('hospital_id', $hospital->id)->get();

        $response->assertRedirect(route('superadmin.hospitals.show', $hospital))
            ->assertSessionHas(
                'status',
                'Hospital created. Patient chat: '.route('tenant.chat.page', ['slug' => $hospital->slug])
                    .'. Admin can log in at '.route('tenant.login', ['hospital' => $hospital->slug])
                    .' with admin@nairobi-medical.test. Welcome email queued to admin@nairobi-medical.test.',
            );
        Mail::assertQueued(HospitalAdminWelcomeMail::class, function (HospitalAdminWelcomeMail $mail) use ($hospital, $admin, $temporaryPassword): bool {
            if (! $mail->hasTo($admin->email) || $mail->hospital->id !== $hospital->id || $mail->admin->id !== $admin->id) {
                return false;
            }

            $serializedMail = serialize($mail);
            $rendered = $mail->render();

            return str_contains($rendered, $temporaryPassword)
                && str_contains($rendered, 'Change this password immediately on first login')
                && str_contains($rendered, route('tenant.login', ['hospital' => $hospital->slug]))
                && ! str_contains($serializedMail, $temporaryPassword);
        });
        $this->assertSame($hospital->id, $admin->hospital_id);
        $this->assertSame('hospital_admin', $admin->role);
        $this->assertTrue($admin->is_admin);
        $this->assertFalse($admin->is_doctor);
        $this->assertFalse($admin->is_super_admin);
        $this->assertTrue($admin->is_active);
        $this->assertTrue($admin->must_change_password);
        $this->assertTrue($admin->hasRole('hospital_admin'));
        $this->assertSame(32, strlen($temporaryPassword));
        $this->assertTrue(Hash::check($temporaryPassword, $admin->password));
        $this->assertCount(2, $services);
        $this->assertTrue($services->contains(
            fn (Service $service): bool => $service->name === 'General Consultation' && $service->is_active,
        ));
        $this->assertTrue($services->contains(
            fn (Service $service): bool => $service->name === 'Dental Checkup & Cleaning' && $service->is_active,
        ));
    }

    public function test_new_hospital_form_defaults_to_professional_plan(): void
    {
        $this->actingAs($this->superAdmin())
            ->get(route('superadmin.hospitals.create'))
            ->assertSee('<option value="professional" selected>Professional</option>', false)
            ->assertDontSee('<option value="starter" selected>Starter</option>', false)
            ->assertSee('A secure temporary password will be generated and shown once after creation.')
            ->assertDontSee('name="admin_password"', false);
    }

    public function test_generated_handoff_password_is_shown_once_with_copy_details_and_no_store_headers(): void
    {
        Mail::fake();
        $this->actingAs($this->superAdmin())
            ->post(route('superadmin.hospitals.store'), $this->hospitalPayload());

        $temporaryPassword = $this->temporaryPasswordFromHandoff();
        $hospital = Hospital::withoutGlobalScopes()->where('slug', 'nairobi-medical-centre')->firstOrFail();
        $handoffPage = $this->get(route('superadmin.hospitals.show', $hospital));

        $handoffPage->assertSee('Handoff Checklist')
            ->assertSee(route('tenant.chat.page', ['slug' => $hospital->slug]), false)
            ->assertSee(route('tenant.login', ['hospital' => $hospital->slug]), false)
            ->assertSee('admin@nairobi-medical.test')
            ->assertSee($temporaryPassword)
            ->assertSee('Copy All Details')
            ->assertSee('change their password, and go to Integration Settings');

        $this->assertStringContainsString('no-store', (string) $handoffPage->headers->get('Cache-Control'));
        $this->get(route('superadmin.hospitals.show', $hospital))
            ->assertDontSee($temporaryPassword);
    }

    public function test_handoff_password_is_not_disclosed_on_another_hospital_page(): void
    {
        Mail::fake();
        $this->actingAs($this->superAdmin())
            ->post(route('superadmin.hospitals.store'), $this->hospitalPayload());

        $temporaryPassword = $this->temporaryPasswordFromHandoff();
        $hospital = Hospital::withoutGlobalScopes()->where('slug', 'nairobi-medical-centre')->firstOrFail();
        $otherHospital = Hospital::factory()->create();

        $this->get(route('superadmin.hospitals.show', $otherHospital))
            ->assertDontSee($temporaryPassword);
        $this->get(route('superadmin.hospitals.show', $hospital))
            ->assertDontSee($temporaryPassword);
    }

    public function test_new_hospital_chat_and_admin_login_links_are_immediately_reachable(): void
    {
        Mail::fake();
        $superAdmin = $this->superAdmin();

        $response = $this->actingAs($superAdmin)->post(
            route('superadmin.hospitals.store'),
            $this->hospitalPayload([
                'name' => 'Nairobi Wellness',
                'slug' => 'Nairobi Wellness',
                'admin_email' => 'admin@nairobi-wellness.test',
            ]),
        );
        $hospital = Hospital::withoutGlobalScopes()->where('slug', 'nairobi-wellness')->firstOrFail();
        $patientChatUrl = route('tenant.chat.page', ['slug' => $hospital->slug]);
        $adminLoginUrl = route('tenant.login', ['hospital' => $hospital->slug]);

        $this->assertModelExists($hospital);
        $response->assertRedirect(route('superadmin.hospitals.show', $hospital))
            ->assertSessionHas(
                'status',
                "Hospital created. Patient chat: {$patientChatUrl}. Admin can log in at {$adminLoginUrl} with admin@nairobi-wellness.test. Welcome email queued to admin@nairobi-wellness.test.",
            );
        Mail::assertQueued(HospitalAdminWelcomeMail::class);
        $this->get(route('superadmin.hospitals.show', $hospital))
            ->assertSee($patientChatUrl, false)
            ->assertSee($adminLoginUrl, false);

        $this->get($patientChatUrl)->assertOk();

        auth()->logout();
        $this->get($adminLoginUrl)->assertOk();
    }

    public function test_newly_created_hospital_tenant_home_is_reachable_while_super_admin_is_authenticated(): void
    {
        Mail::fake();
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->post(route('superadmin.hospitals.store'), $this->hospitalPayload())
            ->assertRedirect(route(
                'superadmin.hospitals.show',
                Hospital::withoutGlobalScopes()->where('slug', 'nairobi-medical-centre')->firstOrFail(),
            ));

        $this->get(route('tenant.home', ['slug' => 'nairobi-medical-centre']))
            ->assertOk();
    }

    public function test_new_hospital_admin_can_log_in_and_is_required_to_change_password(): void
    {
        Mail::fake();
        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin)->post(route('superadmin.hospitals.store'), $this->hospitalPayload());
        $temporaryPassword = $this->temporaryPasswordFromHandoff();
        auth()->logout();

        $this->get(route('tenant.login', ['hospital' => 'nairobi-medical-centre']))
            ->assertOk();

        $this->post(route('tenant.login.store', ['hospital' => 'nairobi-medical-centre']), [
            'email' => 'admin@nairobi-medical.test',
            'password' => $temporaryPassword,
        ])->assertRedirect(route('password.force.edit'));

        $this->assertAuthenticated();
        $this->get(route('password.force.edit'))->assertOk();
    }

    public function test_hospital_slug_is_normalized_before_creation(): void
    {
        Mail::fake();
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->post(route('superadmin.hospitals.store'), $this->hospitalPayload([
                'slug' => 'Bug Test',
                'admin_email' => 'normalized-admin@nairobi-medical.test',
            ]))
            ->assertRedirect();

        $this->assertDatabaseHas('hospitals', ['slug' => 'bug-test']);
    }

    public function test_reserved_hospital_slug_is_rejected(): void
    {
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->from(route('superadmin.hospitals.create'))
            ->post(route('superadmin.hospitals.store'), $this->hospitalPayload([
                'slug' => 'admin',
            ]))
            ->assertRedirect(route('superadmin.hospitals.create'))
            ->assertSessionHasErrors('slug');

        $this->assertDatabaseMissing('hospitals', ['slug' => 'admin']);
    }

    public function test_unknown_hospital_slug_returns_a_friendly_not_found_response(): void
    {
        $this->get('/h/not-a-real-hospital')
            ->assertNotFound()
            ->assertSeeText('This hospital is not available yet. Please contact the platform administrator.');
    }

    public function test_duplicate_hospital_slug_is_rejected_without_creating_a_second_hospital(): void
    {
        Mail::fake();
        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin)->post(route('superadmin.hospitals.store'), $this->hospitalPayload());

        $this->from(route('superadmin.hospitals.create'))
            ->post(route('superadmin.hospitals.store'), $this->hospitalPayload([
                'admin_email' => 'second-admin@nairobi-medical.test',
            ]))
            ->assertRedirect(route('superadmin.hospitals.create'))
            ->assertSessionHasErrors('slug');

        $this->assertSame(1, Hospital::withoutGlobalScopes()
            ->where('slug', 'nairobi-medical-centre')
            ->count());
    }

    public function test_hospital_service_defaults_missing_plan_to_professional(): void
    {
        Mail::fake();
        $attributes = $this->hospitalPayload([
            'slug' => 'professional-plan-default',
            'admin_email' => 'professional-admin@nairobi-medical.test',
            'admin_password' => 'ServiceOnly!2026',
        ]);
        unset($attributes['subscription_plan']);

        $hospital = app(HospitalManagementService::class)->createWithAdmin($attributes);

        $this->assertSame('professional', $hospital->subscription_plan);
        $this->assertDatabaseHas('hospitals', [
            'id' => $hospital->id,
            'subscription_plan' => 'professional',
        ]);
    }

    public function test_created_admin_must_change_password_before_accessing_dashboard(): void
    {
        Mail::fake();
        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin)->post(route('superadmin.hospitals.store'), $this->hospitalPayload());
        $temporaryPassword = $this->temporaryPasswordFromHandoff();
        auth()->logout();

        $this->post(route('tenant.login.store', ['hospital' => 'nairobi-medical-centre']), [
            'email' => 'admin@nairobi-medical.test',
            'password' => $temporaryPassword,
        ])->assertRedirect(route('password.force.edit'));
        $this->assertAuthenticated();
        $this->get(route('admin.dashboard'))->assertRedirect(route('password.force.edit'));
        $this->get(route('password.force.edit'))->assertOk();

        $this->put(route('password.force.update'), [
            'password' => 'ChangedPass!2026x',
            'password_confirmation' => 'ChangedPass!2026x',
        ])->assertRedirect(route('admin.dashboard'));

        $admin = User::withoutGlobalScopes()->where('email', 'admin@nairobi-medical.test')->firstOrFail();
        $this->assertFalse($admin->must_change_password);
        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Welcome to MediDesk');
    }

    public function test_onboarding_keeps_new_admin_and_services_in_the_new_tenant_context(): void
    {
        Mail::fake();
        $previousHospital = Hospital::factory()->create();
        app()->instance('currentHospital', $previousHospital);

        $hospital = app(HospitalManagementService::class)->createWithAdmin($this->hospitalPayload([
            'slug' => 'tenant-context-onboarding',
            'admin_email' => 'context-admin@nairobi-medical.test',
            'admin_password' => 'ServiceOnly!2026',
        ]));
        $admin = User::withoutGlobalScopes()
            ->where('email', 'context-admin@nairobi-medical.test')
            ->firstOrFail();
        $services = Service::withoutGlobalScopes()->where('hospital_id', $hospital->id)->get();

        $this->assertSame($previousHospital->id, hospital()->id);
        $this->assertSame($hospital->id, $admin->hospital_id);
        $this->assertSame('hospital_admin', $admin->role);
        $this->assertTrue($admin->hasRole('hospital_admin'));
        $this->assertCount(2, $services);
        $this->assertTrue($services->every(
            fn (Service $service): bool => $service->hospital_id === $hospital->id,
        ));
    }

    public function test_welcome_email_escapes_hospital_and_admin_names(): void
    {
        Mail::fake();
        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin)->post(route('superadmin.hospitals.store'), $this->hospitalPayload([
            'name' => '<script>alert("hospital")</script>',
            'admin_name' => '<script>alert("admin")</script>',
        ]));

        Mail::assertQueued(HospitalAdminWelcomeMail::class, function (HospitalAdminWelcomeMail $mail): bool {
            $rendered = $mail->render();

            return str_contains($rendered, '&lt;script&gt;')
                && ! str_contains($rendered, '<script>alert(');
        });
    }

    public function test_duplicate_admin_email_is_rejected_without_creating_hospital(): void
    {
        User::factory()->create(['email' => 'existing@nairobi-medical.test']);
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->post(route('superadmin.hospitals.store'), $this->hospitalPayload([
                'admin_email' => 'existing@nairobi-medical.test',
            ]))
            ->assertSessionHasErrors('admin_email');

        $this->assertDatabaseMissing('hospitals', ['slug' => 'nairobi-medical-centre']);
    }

    public function test_missing_admin_name_is_rejected_without_creating_hospital(): void
    {
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->post(route('superadmin.hospitals.store'), $this->hospitalPayload([
                'admin_name' => '',
            ]))
            ->assertSessionHasErrors('admin_name');

        $this->assertDatabaseMissing('hospitals', ['slug' => 'nairobi-medical-centre']);
    }

    public function test_missing_admin_email_is_rejected_without_creating_hospital(): void
    {
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin)
            ->post(route('superadmin.hospitals.store'), $this->hospitalPayload([
                'admin_email' => '',
            ]))
            ->assertSessionHasErrors('admin_email');

        $this->assertDatabaseMissing('hospitals', ['slug' => 'nairobi-medical-centre']);
    }

    public function test_admin_creation_failure_rolls_back_hospital_creation(): void
    {
        Mail::fake();
        $superAdmin = $this->superAdmin();
        User::creating(function (User $user): void {
            if ($user->email === 'admin@nairobi-medical.test') {
                throw new RuntimeException('Admin creation failed.');
            }
        });
        $response = $this->actingAs($superAdmin)
            ->post(route('superadmin.hospitals.store'), $this->hospitalPayload());

        $response->assertServerError();
        $this->assertDatabaseMissing('hospitals', ['slug' => 'nairobi-medical-centre']);
        Mail::assertNothingQueued();
    }

    public function test_existing_hospital_invitation_routes_remain_registered(): void
    {
        $this->assertTrue(Route::has('hospital.invitation.setup'));
        $this->assertTrue(Route::has('hospital.invitation.store'));
    }

    private function superAdmin(): User
    {
        $superAdmin = User::factory()->create([
            'is_super_admin' => true,
            'role' => 'super_admin',
        ]);
        $superAdmin->syncRolesFromFlags();

        return $superAdmin;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function hospitalPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Nairobi Medical Centre',
            'slug' => 'nairobi-medical-centre',
            'phone' => '+254711000000',
            'address' => 'Upper Hill, Nairobi',
            'deposit_amount' => 500,
            'slot_duration_minutes' => 30,
            'no_show_grace_minutes' => 30,
            'hours_emergency' => '24/7',
            'hours_outpatient' => '8:00 AM - 6:00 PM',
            'default_language' => 'en',
            'supported_languages' => ['en', 'sw'],
            'subscription_plan' => 'professional',
            'trial_days' => 14,
            'admin_name' => 'Nairobi Admin',
            'admin_email' => 'admin@nairobi-medical.test',
        ], $overrides);
    }

    private function temporaryPasswordFromHandoff(): string
    {
        $handoff = session('hospital_handoff');
        $this->assertIsArray($handoff);
        $this->assertIsString($handoff['temporary_password'] ?? null);

        return Crypt::decryptString($handoff['temporary_password']);
    }
}
