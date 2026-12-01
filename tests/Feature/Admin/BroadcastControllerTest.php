<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendBulkNotification;
use App\Models\Announcement;
use App\Models\AppointmentRequest;
use App\Models\Hospital;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class BroadcastControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_broadcast_to_selected_eligible_appointments_in_batches(): void
    {
        Bus::fake();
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
        $appointments = AppointmentRequest::factory()
            ->for($hospital)
            ->count(2)
            ->create([
                'preferred_date' => today()->addDays(3),
                'status' => AppointmentRequest::STATUS_CONFIRMED,
            ]);

        $response = $this->actingAs($admin)->post(route('admin.broadcast.send'), [
            'appointment_ids' => $appointments->modelKeys(),
            'channels' => ['whatsapp', 'sms'],
            'message' => 'Hello {patient_name}, your visit is {appointment_date}.',
        ]);
        $announcement = Announcement::query()->firstOrFail();

        $response->assertRedirect(route('admin.announcements.show', $announcement->id))
            ->assertSessionHas('status', 'Broadcast queued for 2 appointment recipients.');
        $this->assertSame('both', $announcement->channel);
        $this->assertSame(
            $appointments->modelKeys(),
            $announcement->audience_filter['appointment_ids'],
        );
        $this->assertDatabaseCount('announcement_recipients', 2);
        Bus::assertBatchCount(1);
        $queueConnection = config('queue.default');
        $queueName = config('queue.connections.'.$queueConnection.'.queue', 'default');
        Bus::assertBatched(fn ($batch): bool => $batch->name === 'Announcement '.$announcement->id.' recipients'
            && $batch->jobs->count() === 2
            && $batch->options['connection'] === $queueConnection
            && $batch->options['queue'] === $queueName
            && $batch->jobs->every(fn ($job): bool => $job instanceof SendBulkNotification));
    }

    public function test_broadcast_jobs_are_batched_in_groups_of_fifty(): void
    {
        Bus::fake();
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
        $appointments = AppointmentRequest::factory()
            ->for($hospital)
            ->count(51)
            ->create([
                'preferred_date' => today()->addDays(2),
                'status' => AppointmentRequest::STATUS_PENDING,
            ]);

        $this->actingAs($admin)->post(route('admin.broadcast.send'), [
            'appointment_ids' => $appointments->modelKeys(),
            'channels' => ['sms'],
            'message' => 'Clinic update for {patient_name}.',
        ])->assertRedirect();

        Bus::assertBatchCount(2);
        Bus::assertBatched(fn ($batch): bool => $batch->jobs->count() === 50);
        Bus::assertBatched(fn ($batch): bool => $batch->jobs->count() === 1);
    }

    public function test_admin_cannot_broadcast_to_another_hospitals_appointment(): void
    {
        Bus::fake();
        $hospital = Hospital::factory()->create([
            'subscription_plan' => 'enterprise',
            'subscription_status' => 'active',
            'is_active' => true,
        ]);
        $otherHospital = Hospital::factory()->create([
            'subscription_plan' => 'enterprise',
            'subscription_status' => 'active',
            'is_active' => true,
        ]);
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        app()->instance('currentHospital', $otherHospital);
        $foreignAppointment = AppointmentRequest::factory()->for($otherHospital)->create([
            'preferred_date' => today()->addDay(),
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        app()->instance('currentHospital', $hospital);

        $this->actingAs($admin)
            ->from(route('admin.broadcast.index'))
            ->post(route('admin.broadcast.send'), [
                'appointment_ids' => [$foreignAppointment->id],
                'channels' => ['whatsapp'],
                'message' => 'A cross-tenant message.',
            ])
            ->assertSessionHasErrors('appointment_ids');

        $this->assertDatabaseCount('announcements', 0);
        Bus::assertNothingBatched();
    }

    public function test_broadcast_page_lists_only_eligible_appointments_in_the_current_hospital(): void
    {
        $hospital = Hospital::factory()->create([
            'subscription_plan' => 'enterprise',
            'subscription_status' => 'active',
            'is_active' => true,
        ]);
        $otherHospital = Hospital::factory()->create([
            'subscription_plan' => 'enterprise',
            'subscription_status' => 'active',
            'is_active' => true,
        ]);
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        AppointmentRequest::factory()->for($hospital)->create([
            'name' => 'Upcoming Patient',
            'preferred_date' => today()->addDays(6),
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        AppointmentRequest::factory()->for($hospital)->create([
            'name' => 'Recent Patient',
            'preferred_date' => today()->subDays(20),
            'status' => AppointmentRequest::STATUS_COMPLETED,
        ]);
        AppointmentRequest::factory()->for($hospital)->create([
            'name' => 'Too Far Patient',
            'preferred_date' => today()->addDays(8),
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        app()->instance('currentHospital', $otherHospital);
        AppointmentRequest::factory()->for($otherHospital)->create([
            'name' => 'Foreign Patient',
            'preferred_date' => today()->addDay(),
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        app()->instance('currentHospital', $hospital);

        $this->actingAs($admin)
            ->get(route('admin.broadcast.index'))
            ->assertOk()
            ->assertSee('Upcoming Patient')
            ->assertSee('Recent Patient')
            ->assertDontSee('Too Far Patient')
            ->assertDontSee('Foreign Patient');
    }
}
