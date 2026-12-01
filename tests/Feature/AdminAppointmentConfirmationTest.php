<?php

namespace Tests\Feature;

use App\Jobs\SendAppointmentConfirmation;
use App\Models\AppointmentRequest;
use App\Models\Hospital;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AdminAppointmentConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_confirmation_updates_status_timestamp_and_notifies_patient_once(): void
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
        $appointment = AppointmentRequest::query()->create([
            'session_id' => 'manual-confirmation-session',
            'name' => 'Jane Doe',
            'phone' => '254748249882',
            'preferred_date' => '2026-10-10',
            'reason' => 'Consultation',
            'raw_message' => 'Jane booked a consultation.',
            'status' => AppointmentRequest::STATUS_PENDING,
            'payment_status' => 'paid',
            'paid_at' => now()->subMinute(),
        ]);

        $this->freezeTime();
        $confirmedAt = now();

        $this->actingAs($admin)
            ->post(route('admin.appointments.confirm', $appointment->id))
            ->assertRedirect(route('admin.appointments.show', $appointment->id))
            ->assertSessionHas('status', 'Appointment confirmed; patient notification queued.');

        $confirmedAppointment = $appointment->fresh();
        $this->assertSame(AppointmentRequest::STATUS_CONFIRMED, $confirmedAppointment->status);
        $this->assertSame(
            $confirmedAt->toDateTimeString(),
            $confirmedAppointment->status_updated_at->toDateTimeString(),
        );
        $queueConnection = config('queue.default');
        $queueName = config('queue.connections.'.$queueConnection.'.queue', 'default');
        Queue::assertPushedOn($queueName, SendAppointmentConfirmation::class, fn (
            SendAppointmentConfirmation $job,
        ): bool => $job->connection === $queueConnection);

        $this->actingAs($admin)
            ->post(route('admin.appointments.confirm', $appointment->id))
            ->assertSessionHas('status', 'Appointment is already confirmed.');

        $this->assertSame(
            $confirmedAt->toDateTimeString(),
            $appointment->fresh()->status_updated_at->toDateTimeString(),
        );
        Queue::assertPushed(SendAppointmentConfirmation::class, 1);
    }

    public function test_pending_appointment_does_not_dispatch_confirmation_until_confirmed(): void
    {
        Queue::fake();
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);

        AppointmentRequest::factory()->for($hospital)->create([
            'status' => AppointmentRequest::STATUS_PENDING,
        ]);

        Queue::assertNothingPushed();
    }
}
