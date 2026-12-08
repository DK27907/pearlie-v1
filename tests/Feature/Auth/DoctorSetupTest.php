<?php

namespace Tests\Feature\Auth;

use App\Mail\DoctorInviteMail;
use App\Models\DoctorInvite;
use App\Models\Hospital;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class DoctorSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_doctor_can_set_password_using_single_use_invite_token(): void
    {
        Mail::fake();
        $hospital = Hospital::factory()->create([
            'slug' => 'doctor-setup-tenant',
            'subscription_plan' => 'professional',
            'subscription_status' => 'active',
        ]);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'is_admin' => true,
        ]);

        $this->actingAs($admin)->post(route('admin.doctors.store'), [
            'name' => 'Dr. Ada Kamau',
            'email' => 'ada@example.test',
            'specialization' => 'General Medicine',
            'phone' => '0712345678',
        ])->assertRedirect(route('admin.doctors.index'));

        $mail = null;
        Mail::assertSent(DoctorInviteMail::class, function (DoctorInviteMail $sent) use (&$mail): bool {
            $mail = $sent;

            return $sent->doctor->email === 'ada@example.test';
        });

        auth()->logout();

        $setupUrl = $mail->content()->with['setupUrl'];
        $setupPath = parse_url($setupUrl, PHP_URL_PATH).'?'.parse_url($setupUrl, PHP_URL_QUERY);

        $this->get(route('doctor.setup', ['token' => $mail->token, 'hospital' => $hospital->slug]))
            ->assertForbidden();

        $this->get($setupPath)
            ->assertOk()
            ->assertSee('Set up your doctor account')
            ->assertSee($setupUrl);

        $this->post($setupPath, [
            'password' => 'StrongDoctorPass123',
            'password_confirmation' => 'StrongDoctorPass123',
        ])->assertRedirect(route('doctor.dashboard'))
            ->assertSessionHasNoErrors();

        $doctor = User::query()->where('email', 'ada@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($doctor);
        $this->assertTrue(Hash::check('StrongDoctorPass123', $doctor->password));
        $this->assertNotNull($doctor->doctor_activated_at);
        $this->assertNotNull(DoctorInvite::query()->firstOrFail()->used_at);

        auth()->logout();
        $this->get($setupPath)->assertNotFound();
    }

    public function test_expired_doctor_invite_token_is_rejected(): void
    {
        $hospital = Hospital::factory()->create();
        $doctor = User::factory()->for($hospital)->create(['is_doctor' => true]);
        $rawToken = 'expired-doctor-invite-token';
        DoctorInvite::factory()->for($doctor, 'doctor')->create([
            'token' => hash('sha256', $rawToken),
            'expires_at' => now()->subSecond(),
        ]);
        $signedUrl = URL::temporarySignedRoute(
            'doctor.setup',
            now()->addHour(),
            ['token' => $rawToken, 'hospital' => $hospital->slug],
        );

        $signedPath = parse_url($signedUrl, PHP_URL_PATH).'?'.parse_url($signedUrl, PHP_URL_QUERY);
        $this->get($signedPath)->assertNotFound();

        $this->post($signedPath, [
            'password' => 'StrongDoctorPass123',
            'password_confirmation' => 'StrongDoctorPass123',
        ])->assertNotFound();
        $this->assertGuest();
    }

    public function test_unactivated_doctor_cannot_log_in(): void
    {
        $hospital = Hospital::factory()->create([
            'subscription_status' => 'active',
        ]);
        $doctor = User::factory()->for($hospital)->create([
            'is_doctor' => true,
            'role' => 'doctor',
            'doctor_activated_at' => null,
        ]);

        $this->post(route('tenant.login', ['hospital' => $hospital->slug]), [
            'email' => $doctor->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_password_edit_route_displays_the_change_password_form(): void
    {
        $doctor = User::factory()->create(['is_doctor' => true]);

        $this->actingAs($doctor)
            ->get(route('password.edit'))
            ->assertOk()
            ->assertSee('Change Password')
            ->assertSee('Current Password');
    }
}
