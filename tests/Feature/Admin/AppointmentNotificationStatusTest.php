<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendAppointmentConfirmation;
use App\Models\AppointmentRequest;
use App\Models\Hospital;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AppointmentNotificationStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_appointment_index_shows_channel_status_and_admin_can_resend_confirmation(): void
    {
        Queue::fake();
        $hospital = Hospital::factory()->create([
            'subscription_plan' => 'enterprise',
            'subscription_status' => 'active',
            'is_active' => true,
        ]);
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $appointment = AppointmentRequest::factory()->for($hospital)->create([
            'name' => 'Notification Status Patient',
            'status' => AppointmentRequest::STATUS_PENDING,
        ]);
        $appointment->forceFill(['status' => AppointmentRequest::STATUS_CONFIRMED])->saveQuietly();
        NotificationLog::query()->create([
            'hospital_id' => $hospital->id,
            'appointment_request_id' => $appointment->id,
            'channel' => 'whatsapp',
            'provider' => 'meta_whatsapp',
            'status' => 'sent',
        ]);
        NotificationLog::query()->create([
            'hospital_id' => $hospital->id,
            'appointment_request_id' => $appointment->id,
            'channel' => 'sms',
            'provider' => 'africastalking',
            'status' => 'failed',
            'failure_code' => 'http_401',
        ]);
        $this->assertDatabaseCount('notification_logs', 2);

        $this->actingAs($admin)
            ->get(route('admin.appointments.index'))
            ->assertOk()
            ->assertSee('WA: Sent')
            ->assertSee('SMS: Failed')
            ->assertSee('http_401');

        $this->actingAs($admin)
            ->post(route('admin.appointments.resend-notification', $appointment->id))
            ->assertRedirect(route('admin.appointments.show', $appointment->id))
            ->assertSessionHas('status', 'Appointment confirmation notification queued for resend.');

        Queue::assertPushed(SendAppointmentConfirmation::class, 1);
    }

    public function test_appointment_detail_shows_only_the_five_most_recent_patient_notifications(): void
    {
        Queue::fake();
        $hospital = Hospital::factory()->create([
            'subscription_plan' => 'enterprise',
            'subscription_status' => 'active',
            'is_active' => true,
        ]);
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $appointment = AppointmentRequest::factory()->for($hospital)->create([
            'phone' => '254712345678',
            'status' => AppointmentRequest::STATUS_PENDING,
        ]);

        foreach (range(1, 6) as $index) {
            NotificationLog::query()->create([
                'hospital_id' => $hospital->id,
                'appointment_request_id' => $appointment->id,
                'channel' => $index % 2 === 0 ? 'sms' : 'whatsapp',
                'provider' => 'test-provider',
                'status' => 'failed',
                'failure_code' => 'failure_'.$index,
                'created_at' => now()->addSeconds($index),
                'updated_at' => now()->addSeconds($index),
            ]);
        }

        $this->actingAs($admin)
            ->get(route('admin.appointments.show', $appointment->id))
            ->assertOk()
            ->assertSee('Recent notifications for this patient')
            ->assertSee('failure_6')
            ->assertSee('failure_2')
            ->assertDontSee('failure_1');
    }

    public function test_patient_profile_shows_only_the_five_most_recent_notifications_for_that_patient(): void
    {
        $hospital = Hospital::factory()->create([
            'subscription_plan' => 'enterprise',
            'subscription_status' => 'active',
            'is_active' => true,
        ]);
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $patient = User::factory()->for($hospital, 'hospital')->create([
            'role' => 'patient',
        ]);
        $otherPatient = User::factory()->for($hospital, 'hospital')->create([
            'role' => 'patient',
        ]);

        foreach (range(1, 6) as $index) {
            $appointment = AppointmentRequest::factory()->for($hospital)->create([
                'patient_id' => $patient->id,
                'status' => AppointmentRequest::STATUS_PENDING,
            ]);
            NotificationLog::query()->create([
                'hospital_id' => $hospital->id,
                'appointment_request_id' => $appointment->id,
                'channel' => 'whatsapp',
                'provider' => 'test-provider',
                'status' => 'failed',
                'failure_code' => 'patient_failure_'.$index,
                'created_at' => now()->addSeconds($index),
                'updated_at' => now()->addSeconds($index),
            ]);
        }

        $otherAppointment = AppointmentRequest::factory()->for($hospital)->create([
            'patient_id' => $otherPatient->id,
            'status' => AppointmentRequest::STATUS_PENDING,
        ]);
        NotificationLog::query()->create([
            'hospital_id' => $hospital->id,
            'appointment_request_id' => $otherAppointment->id,
            'channel' => 'sms',
            'provider' => 'test-provider',
            'status' => 'failed',
            'failure_code' => 'other_patient_failure',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.edit', $patient->id))
            ->assertOk()
            ->assertSee('Recent notifications')
            ->assertSee('patient_failure_6')
            ->assertSee('patient_failure_2')
            ->assertDontSee('patient_failure_1')
            ->assertDontSee('other_patient_failure');
    }
}
