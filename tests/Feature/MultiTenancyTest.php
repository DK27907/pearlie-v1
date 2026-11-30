<?php

namespace Tests\Feature;

use App\Mail\HospitalAdminInviteMail;
use App\Models\AppointmentRequest;
use App\Models\Hospital;
use App\Models\Invite;
use App\Models\KnowledgeBase;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MultiTenancyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_hospital_admin_only_sees_appointments_from_their_hospital(): void
    {
        $pearl = $this->createHospital('pearl-a');
        $karibu = $this->createHospital('karibu-a');

        app()->instance('currentHospital', $pearl);
        $admin = User::factory()->create([
            'hospital_id' => $pearl->id,
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        AppointmentRequest::query()->create([
            'name' => 'Pearl Patient',
            'phone' => '0700000001',
            'session_id' => 'pearl-patient-session',
            'preferred_date' => today(),
            'reason' => 'Check-up',
            'raw_message' => 'Book a check-up',
            'status' => 'pending',
        ]);

        app()->instance('currentHospital', $karibu);
        AppointmentRequest::query()->create([
            'name' => 'Karibu Patient',
            'phone' => '0700000002',
            'session_id' => 'karibu-patient-session',
            'preferred_date' => today(),
            'reason' => 'Consultation',
            'raw_message' => 'Book a consultation',
            'status' => 'pending',
        ]);
        app()->forgetInstance('currentHospital');

        $this->actingAs($admin)
            ->get(route('admin.appointments.index'))
            ->assertOk()
            ->assertSee('Pearl Patient')
            ->assertDontSee('Karibu Patient');
    }

    public function test_hospital_admin_cannot_view_another_hospitals_appointment(): void
    {
        $pearl = $this->createHospital('pearl-b');
        $karibu = $this->createHospital('karibu-b');

        app()->instance('currentHospital', $pearl);
        $admin = User::factory()->create([
            'hospital_id' => $pearl->id,
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        app()->instance('currentHospital', $karibu);
        $appointment = AppointmentRequest::query()->create([
            'name' => 'Private Karibu Patient',
            'phone' => '0700000003',
            'session_id' => 'private-karibu-session',
            'preferred_date' => today(),
            'reason' => 'Private consultation',
            'raw_message' => 'Private booking message',
            'status' => 'pending',
        ]);
        app()->forgetInstance('currentHospital');

        $this->actingAs($admin)
            ->get(route('admin.appointments.show', $appointment->id))
            ->assertNotFound();
    }

    public function test_platform_admin_must_impersonate_a_hospital_before_using_hospital_admin_routes(): void
    {
        $hospital = $this->createHospital('platform-test');
        $pearl = Hospital::query()->where('slug', 'pearl')->firstOrFail();
        $platformAdmin = User::factory()->create([
            'hospital_id' => $pearl->id,
            'role' => 'super_admin',
            'is_super_admin' => true,
        ]);

        $this->actingAs($platformAdmin)
            ->get(route('admin.dashboard'))
            ->assertForbidden();

        $this->post(route('superadmin.hospitals.impersonate', $hospital))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('impersonating_hospital_id', $hospital->id);

        $this->get(route('admin.dashboard'))->assertOk();
    }

    public function test_starter_plan_cannot_use_doctor_management_or_ai_booking(): void
    {
        Http::preventStrayRequests();
        $hospital = $this->createHospital('starter-test', 'starter');
        app()->instance('currentHospital', $hospital);
        $doctor = User::factory()->create([
            'hospital_id' => $hospital->id,
            'is_doctor' => true,
            'role' => 'doctor',
        ]);
        app()->forgetInstance('currentHospital');

        $this->actingAs($doctor)
            ->get(route('doctor.dashboard'))
            ->assertForbidden();

        $this->post(route('pearlie.chat'), ['message' => 'I want to book an appointment'])
            ->assertOk()
            ->assertJsonPath('source', 'subscription_feature_unavailable');

        Http::preventStrayRequests(false);
    }

    public function test_tenant_path_selects_the_public_assistants_hospital(): void
    {
        $hospital = $this->createHospital('path-tenant');

        $this->get(route('tenant.home', 'path-tenant'))
            ->assertOk()
            ->assertSee($hospital->name)
            ->assertSee('id="services"', false)
            ->assertSee('id="doctors"', false)
            ->assertSee('id="how-it-works"', false)
            ->assertSee('id="about"', false)
            ->assertSee('id="contact"', false)
            ->assertSee('href="'.route('tenant.home', 'path-tenant').'"', false)
            ->assertSee('href="#services"', false)
            ->assertSee('href="#doctors"', false)
            ->assertSee('href="#how-it-works"', false)
            ->assertSee('>Appointments</a>', false)
            ->assertSee('href="#about"', false)
            ->assertSee('href="#contact"', false)
            ->assertSee('href="'.route('tenant.chat.page', 'path-tenant').'"', false)
            ->assertSee(route('tenant.chat.post', $hospital->slug), false);
    }

    public function test_root_marketing_homepage_is_tenant_neutral_even_when_a_tenant_is_selected(): void
    {
        $hospital = $this->createHospital('root-tenant');
        app()->instance('currentHospital', $hospital);
        KnowledgeBase::query()->create([
            'category' => 'services',
            'subcategory' => 'imaging',
            'keywords' => ['imaging'],
            'question' => 'What imaging services are available?',
            'answer' => 'Tenant imaging services.',
            'source' => 'Feature test',
            'last_updated' => now(),
        ]);
        User::factory()->create([
            'hospital_id' => $hospital->id,
            'name' => 'Root Tenant Doctor',
            'is_doctor' => true,
            'role' => 'doctor',
        ]);
        app()->forgetInstance('currentHospital');

        $this->get(route('home', ['hospital' => $hospital->slug]))
            ->assertOk()
            ->assertSee('MediDesk Assistant')
            ->assertDontSee($hospital->name)
            ->assertDontSee('Tenant imaging services.')
            ->assertDontSee('Root Tenant Doctor');
    }

    public function test_doctor_profile_uses_the_master_layout_and_exposes_password_changes(): void
    {
        $hospital = $this->createHospital('doctor-profile');
        $doctor = User::factory()->create([
            'hospital_id' => $hospital->id,
            'is_doctor' => true,
            'role' => 'doctor',
        ]);

        $this->actingAs($doctor)
            ->get(route('doctor.profile'))
            ->assertOk()
            ->assertSee($doctor->email)
            ->assertSee('Update Password')
            ->assertSee('Powered by AxiomForge');
    }

    public function test_tenant_chat_alias_selects_hospital_and_uses_its_chat_endpoint(): void
    {
        $hospital = $this->createHospital('chat-alias');
        $hospital->update(['chatbot_name' => 'Pearlie']);

        $this->get(route('tenant.chat.page', 'chat-alias'))
            ->assertOk()
            ->assertSee('aria-label="Message the hospital assistant"', false)
            ->assertSee('data-chat-url="'.route('tenant.chat.post', 'chat-alias').'"', false)
            ->assertSee('data-reset-url="'.route('tenant.chat.reset', 'chat-alias').'"', false)
            ->assertSee('href="'.route('tenant.home', 'chat-alias').'"', false)
            ->assertSee('data-welcome-en="Hello! 👋🏾 I\'m Pearlie, Chat Alias\'s AI health assistant.', false)
            ->assertSee('<title>Chat with Chat Alias | MediDesk Assistant</title>', false)
            ->assertSee('<meta name="csrf-token"', false);
    }

    public function test_tenant_chat_omits_the_service_selector_and_prices(): void
    {
        $hospital = $this->createHospital('chat-service-price');
        app()->instance('currentHospital', $hospital);
        Service::factory()->create([
            'name' => 'General Consultation',
            'price' => 1500,
            'duration_minutes' => 30,
        ]);
        app()->forgetInstance('currentHospital');

        $this->get(route('tenant.chat.page', $hospital->slug))
            ->assertOk()
            ->assertDontSee('Choose a service')
            ->assertDontSee('data-price="1500.00"', false)
            ->assertDontSee('General Consultation — KSh 1,500.00 (30 min)', false);
    }

    public function test_tenant_chat_reset_starts_a_fresh_session_for_that_hospital(): void
    {
        $hospital = $this->createHospital('chat-reset');
        $sessionKey = 'tenant_chat_session_id_'.$hospital->id;
        $previousSessionId = 'previous-conversation';
        $pendingBookingKey = 'pending_appointment_booking_'.hash('sha256', $previousSessionId);

        app()->instance('currentHospital', $hospital);
        KnowledgeBase::query()->create([
            'category' => 'greeting',
            'subcategory' => 'hello',
            'keywords' => ['hello'],
            'question' => 'Greeting',
            'answer' => 'Welcome to Chat Reset Hospital.',
            'source' => 'Feature test',
            'last_updated' => now(),
        ]);
        app()->forgetInstance('currentHospital');
        Cache::put($pendingBookingKey, ['name' => 'Stale booking'], now()->addMinutes(30));
        $expectedGreeting = "Hello! 👋🏾 I'm {$hospital->chatbotName()}, {$hospital->name}'s AI health assistant. How can I help you today? I can help you book an appointment, check doctor availability, or answer any questions about our services.";

        $this->withSession([$sessionKey => $previousSessionId])
            ->postJson(route('tenant.chat.reset', $hospital->slug))
            ->assertOk()
            ->assertJsonPath('reset', true)
            ->assertSessionHas($sessionKey);

        $this->assertNotSame($previousSessionId, session($sessionKey));

        $this->postJson(route('tenant.chat.post', $hospital->slug), ['message' => 'hello'])
            ->assertOk()
            ->assertJsonPath('response', $expectedGreeting)
            ->assertJsonPath('source', 'hospital_greeting');

        $this->assertTrue(Cache::has($pendingBookingKey));
    }

    public function test_tenant_chat_greeting_uses_the_resolved_hospital_instead_of_stale_knowledge_base_copy(): void
    {
        $hospital = $this->createHospital('chat-post');
        app()->instance('currentHospital', $hospital);
        KnowledgeBase::query()->create([
            'category' => 'greeting',
            'subcategory' => 'hello',
            'keywords' => ['hello'],
            'question' => 'Greeting',
            'answer' => 'Welcome to Chat Post Hospital.',
            'source' => 'Feature test',
            'last_updated' => now(),
        ]);
        app()->forgetInstance('currentHospital');
        $expectedGreeting = "Hello! 👋🏾 I'm {$hospital->chatbotName()}, {$hospital->name}'s AI health assistant. How can I help you today? I can help you book an appointment, check doctor availability, or answer any questions about our services.";

        $this->postJson(route('tenant.chat.post', $hospital->slug), ['message' => 'hello'])
            ->assertOk()
            ->assertJsonPath('response', $expectedGreeting)
            ->assertJsonPath('source', 'hospital_greeting');

        $this->assertDatabaseHas('conversations', [
            'hospital_id' => $hospital->id,
            'user_message' => 'hello',
            'ai_response' => $expectedGreeting,
        ]);
    }

    public function test_tenant_chat_post_returns_a_prompt_for_an_empty_message(): void
    {
        $hospital = $this->createHospital('chat-validation');

        $this->postJson(route('tenant.chat.post', $hospital->slug), ['message' => ''])
            ->assertOk()
            ->assertJsonPath('response', 'Please type a message so I can help.');

        $this->assertDatabaseCount('conversations', 1);
    }

    public function test_tenant_specific_whatsapp_webhook_resolves_the_requested_hospital(): void
    {
        $hospital = $this->createHospital('webhook-alias');
        $hospital->update(['whatsapp_verify_token' => 'tenant-verify-token']);

        $this->get(route('tenant.whatsapp.webhook.verify', [
            'hospitalSlug' => $hospital->slug,
            'hub.mode' => 'subscribe',
            'hub.verify_token' => 'tenant-verify-token',
            'hub.challenge' => 'tenant-challenge',
        ]))
            ->assertOk()
            ->assertSeeText('tenant-challenge');
    }

    public function test_tenant_specific_mpesa_callback_is_reachable_without_authentication(): void
    {
        $this->createHospital('callback-alias');

        $this->postJson(route('tenant.mpesa.callback', 'callback-alias'), [
            'Body' => [
                'stkCallback' => [
                    'CheckoutRequestID' => 'callback-alias-checkout',
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('ResultCode', 0)
            ->assertJsonPath('ResultDesc', 'Accepted');
    }

    public function test_tenant_models_are_assigned_and_can_be_queried_without_the_hospital_scope(): void
    {
        $pearl = $this->createHospital('assignment-pearl');
        $demo = $this->createHospital('assignment-demo');

        app()->instance('currentHospital', $pearl);
        $pearlAppointment = AppointmentRequest::query()->create([
            'name' => 'Pearl Patient',
            'phone' => '0700000001',
            'session_id' => 'assignment-pearl-session',
            'preferred_date' => today(),
            'reason' => 'Check-up',
            'raw_message' => 'Book a check-up',
            'status' => 'pending',
        ]);

        app()->instance('currentHospital', $demo);
        $demoAppointment = AppointmentRequest::query()->create([
            'name' => 'Demo Patient',
            'phone' => '0700000002',
            'session_id' => 'assignment-demo-session',
            'preferred_date' => today(),
            'reason' => 'Consultation',
            'raw_message' => 'Book a consultation',
            'status' => 'pending',
        ]);
        app()->forgetInstance('currentHospital');

        $this->assertSame($pearl->id, $pearlAppointment->hospital_id);
        $this->assertSame($demo->id, $demoAppointment->hospital_id);
        $this->assertEqualsCanonicalizing(
            [$pearlAppointment->id, $demoAppointment->id],
            AppointmentRequest::withoutGlobalScope('hospital')->pluck('id')->all(),
        );
    }

    public function test_tenant_scopes_fail_closed_without_a_hospital_context(): void
    {
        $pearl = $this->createHospital('fail-closed-pearl');
        $karibu = $this->createHospital('fail-closed-karibu');

        AppointmentRequest::factory()->create(['hospital_id' => $pearl->id]);
        AppointmentRequest::factory()->create(['hospital_id' => $karibu->id]);

        app()->forgetInstance('currentHospital');

        $this->assertSame(0, AppointmentRequest::query()->count());
        $this->assertCount(2, AppointmentRequest::withoutGlobalScope('hospital')->get());

        app()->instance('currentHospital', $pearl);
        $this->assertSame(
            1,
            AppointmentRequest::query()->where('hospital_id', $pearl->id)->count(),
        );
    }

    public function test_doctor_dashboard_does_not_show_appointments_from_another_hospital(): void
    {
        $pearl = $this->createHospital('doctor-pearl');
        $demo = $this->createHospital('doctor-demo');

        app()->instance('currentHospital', $pearl);
        $doctor = User::factory()->create([
            'hospital_id' => $pearl->id,
            'is_doctor' => true,
            'role' => 'doctor',
        ]);
        AppointmentRequest::query()->create([
            'doctor_id' => $doctor->id,
            'name' => 'Pearl Patient',
            'phone' => '0700000001',
            'session_id' => 'doctor-pearl-session',
            'preferred_date' => today(),
            'reason' => 'Pearl appointment',
            'raw_message' => 'Pearl booking',
            'status' => 'pending',
        ]);

        app()->instance('currentHospital', $demo);
        AppointmentRequest::query()->create([
            'name' => 'Private Demo Patient',
            'phone' => '0700000002',
            'session_id' => 'doctor-demo-session',
            'preferred_date' => today(),
            'reason' => 'Private appointment',
            'raw_message' => 'Private demo booking',
            'status' => 'pending',
        ]);
        app()->forgetInstance('currentHospital');

        $this->actingAs($doctor)
            ->get(route('doctor.appointments'))
            ->assertOk()
            ->assertSee('Pearl Patient')
            ->assertDontSee('Private Demo Patient');
    }

    public function test_super_admin_dashboard_lists_all_hospitals(): void
    {
        $this->createHospital('listed-hospital');
        $platformAdmin = User::factory()->create([
            'role' => 'super_admin',
            'is_super_admin' => true,
        ]);

        $this->actingAs($platformAdmin)
            ->get(route('superadmin.dashboard'))
            ->assertOk()
            ->assertSee('Listed Hospital');
    }

    public function test_hospital_admin_can_view_the_onboarding_checklist(): void
    {
        $hospital = $this->createHospital('onboarding-hospital');
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        app()->forgetInstance('currentHospital');

        $this->actingAs($admin)
            ->get(route('hospital.onboarding'))
            ->assertOk()
            ->assertSee('Onboarding checklist')
            ->assertSee('Needs attention');
    }

    public function test_suspended_hospital_is_blocked_from_tenant_routes(): void
    {
        $hospital = $this->createHospital('suspended-hospital');
        $hospital->update(['subscription_status' => 'suspended']);
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        app()->forgetInstance('currentHospital');

        $this->actingAs($admin)
            ->get(route('tenant.home', 'suspended-hospital'))
            ->assertNotFound()
            ->assertSeeText('This hospital is not available yet. Please contact the platform administrator.');
    }

    public function test_super_admin_can_invite_an_admin_to_an_existing_hospital_and_the_admin_can_complete_setup(): void
    {
        Mail::fake();
        $pearl = Hospital::query()->where('slug', 'pearl')->firstOrFail();
        $hospital = Hospital::factory()->create([
            'name' => 'Invitation Test Hospital',
            'slug' => 'invitation-test',
        ]);
        $platformAdmin = User::factory()->create([
            'hospital_id' => $pearl->id,
            'role' => 'super_admin',
            'is_super_admin' => true,
        ]);

        $this->actingAs($platformAdmin)
            ->post(route('superadmin.hospitals.invite-admin', $hospital), [
                'email' => 'first-admin@invitation-test.co.ke',
            ])
            ->assertRedirect();

        $sentInvite = null;
        Mail::assertSent(HospitalAdminInviteMail::class, function (HospitalAdminInviteMail $mail) use (&$sentInvite): bool {
            $sentInvite = $mail;

            return str_contains($mail->inviteUrl, '/hospital/invitation-test/invitation/');
        });
        $this->assertNotNull($sentInvite);

        $setupResponse = $this->get($sentInvite->inviteUrl)->assertOk();
        $invite = Invite::withoutGlobalScope('hospital')
            ->where('hospital_id', $hospital->id)
            ->where('email', 'first-admin@invitation-test.co.ke')
            ->firstOrFail();
        $setupUrl = URL::temporarySignedRoute(
            'hospital.invitation.store',
            $invite->expires_at,
            ['slug' => $hospital->slug, 'token' => $invite->token],
        );
        $setupResponse->assertSee('action="'.e($setupUrl).'"', false);

        $this->post($setupUrl, [
            'name' => 'First Hospital Admin',
            'password' => 'secure-password-123',
            'password_confirmation' => 'secure-password-123',
        ])->assertRedirect(route('hospital.onboarding'));

        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'hospital_id' => $hospital->id,
            'email' => 'first-admin@invitation-test.co.ke',
            'role' => 'hospital_admin',
        ]);
        $this->assertDatabaseHas('invites', [
            'hospital_id' => $hospital->id,
            'email' => 'first-admin@invitation-test.co.ke',
        ]);

        $this->post($setupUrl, [
            'name' => 'First Hospital Admin',
            'password' => 'secure-password-123',
            'password_confirmation' => 'secure-password-123',
        ])->assertNotFound();

        $this->assertSame(
            1,
            User::withoutGlobalScopes()->where('email', 'first-admin@invitation-test.co.ke')->count(),
        );
    }

    private function createHospital(string $slug, string $plan = 'enterprise'): Hospital
    {
        return Hospital::query()->create([
            'name' => str($slug)->headline()->toString(),
            'slug' => $slug,
            'subscription_plan' => $plan,
            'subscription_status' => 'active',
            'is_active' => true,
        ]);
    }
}
