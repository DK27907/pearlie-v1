<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\AppointmentRequest;
use App\Models\Hospital;
use App\Models\Service;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\HospitalSettings;
use App\Services\WhatsAppService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AnnouncementWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_announcement_renders_patient_and_appointment_placeholders_and_records_delivery(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-22 08:00:00'));
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $doctor = User::factory()->for($hospital, 'hospital')->create([
            'name' => 'Dr. Amina Njeri',
            'is_doctor' => true,
            'role' => 'doctor',
        ]);
        $service = Service::query()->create([
            'hospital_id' => $hospital->id,
            'name' => 'Dental Checkup',
            'price' => 1,
            'duration_minutes' => 30,
            'is_active' => true,
        ]);
        $appointment = AppointmentRequest::factory()->create([
            'hospital_id' => $hospital->id,
            'doctor_id' => $doctor->id,
            'service_id' => $service->id,
            'name' => 'Test Patient',
            'phone' => '254748249882',
            'preferred_date' => today()->addDay(),
            'slot_start_time' => '10:30:00',
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        $announcement = Announcement::query()->create([
            'hospital_id' => $hospital->id,
            'sent_by_user_id' => User::factory()->for($hospital, 'hospital')->create([
                'is_admin' => true,
                'role' => 'hospital_admin',
            ])->id,
            'type' => 'announcement',
            'message' => 'Hello {patient_name}, your {doctor_name} appointment is {appointment_time}.',
            'audience_filter' => ['appointment_date' => now()->addDay()->toDateString()],
            'channel' => 'sms',
            'status' => 'draft',
        ]);

        $recipients = app(AnnouncementService::class)->buildRecipients($announcement);

        $this->assertCount(1, $recipients);
        $this->assertSame(
            'Hello Test Patient, your Dr. Amina Njeri appointment is '.today()->addDay()->format('d M Y').' 10:30 AM.',
            $announcement->renderFor('Test Patient', 'Dr. Amina Njeri', today()->addDay()->format('d M Y').' 10:30 AM'),
        );
        $this->assertSame((int) $appointment->id, (int) $recipients->first()->id);

        app(AnnouncementService::class)->sendAnnouncement($announcement);
        $announcement->refresh();

        $this->assertSame('sent', $announcement->status);
        $this->assertSame(1, $announcement->recipients_count);
        $this->assertDatabaseHas('announcement_recipients', [
            'announcement_id' => $announcement->id,
            'appointment_request_id' => $appointment->id,
            'delivery_status' => 'sent',
        ]);
    }

    public function test_announcement_build_recipients_never_includes_another_hospital(): void
    {
        $hospital = Hospital::factory()->create();
        $otherHospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        AppointmentRequest::factory()->create([
            'hospital_id' => $hospital->id,
            'preferred_date' => today()->addDay(),
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        app()->instance('currentHospital', $otherHospital);
        AppointmentRequest::factory()->create([
            'hospital_id' => $otherHospital->id,
            'preferred_date' => today()->addDay(),
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        app()->instance('currentHospital', $hospital);
        $announcement = Announcement::query()->create([
            'hospital_id' => $hospital->id,
            'sent_by_user_id' => $admin->id,
            'type' => 'announcement',
            'message' => 'Reminder for {patient_name}',
            'audience_filter' => ['appointment_date' => 'tomorrow'],
            'channel' => 'sms',
            'status' => 'draft',
        ]);

        $recipients = app(AnnouncementService::class)->buildRecipients($announcement);

        $this->assertCount(1, $recipients);
        $this->assertSame((int) $hospital->id, (int) $recipients->first()->hospital_id);
    }

    public function test_announcement_details_are_scoped_to_the_current_hospital(): void
    {
        $hospital = Hospital::factory()->create();
        $otherHospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        app()->instance('currentHospital', $otherHospital);
        $otherAdmin = User::factory()->for($otherHospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $announcement = Announcement::query()->create([
            'hospital_id' => $otherHospital->id,
            'sent_by_user_id' => $otherAdmin->id,
            'type' => 'announcement',
            'message' => 'Private hospital announcement',
            'audience_filter' => ['appointment_date' => 'tomorrow'],
            'channel' => 'sms',
            'status' => 'sent',
        ]);
        app()->instance('currentHospital', $hospital);

        $this->actingAs($admin)
            ->get(route('admin.announcements.show', $announcement->id))
            ->assertNotFound();
    }

    public function test_hospital_admin_can_send_an_announcement_to_tomorrows_patients(): void
    {
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $appointment = AppointmentRequest::factory()->create([
            'hospital_id' => $hospital->id,
            'preferred_date' => today()->addDay(),
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.announcements.store'), [
            'message' => 'Hello {patient_name}, your appointment is tomorrow.',
            'audience' => 'tomorrow',
            'channel' => 'sms',
            'send_option' => 'now',
        ]);
        $announcement = Announcement::query()->firstOrFail();

        $response->assertRedirect(route('admin.announcements.show', $announcement->id));
        $this->assertSame('sent', $announcement->fresh()->status);
        $this->assertDatabaseHas('announcement_recipients', [
            'announcement_id' => $announcement->id,
            'appointment_request_id' => $appointment->id,
            'delivery_status' => 'sent',
        ]);
    }

    public function test_due_scheduled_announcements_send_without_sending_future_announcements(): void
    {
        Bus::fake();
        $this->travelTo(CarbonImmutable::parse('2026-10-22 08:00:00'));
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        AppointmentRequest::factory()->create([
            'hospital_id' => $hospital->id,
            'preferred_date' => today()->addDay(),
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        $dueAnnouncement = Announcement::query()->create([
            'hospital_id' => $hospital->id,
            'sent_by_user_id' => $admin->id,
            'type' => 'announcement',
            'message' => 'Hello {patient_name}',
            'audience_filter' => ['appointment_date' => now()->addDay()->toDateString()],
            'channel' => 'sms',
            'scheduled_for' => now()->subMinute(),
            'status' => 'scheduled',
        ]);
        $futureAnnouncement = Announcement::query()->create([
            'hospital_id' => $hospital->id,
            'sent_by_user_id' => $admin->id,
            'type' => 'announcement',
            'message' => 'Hello {patient_name}',
            'audience_filter' => ['appointment_date' => now()->addDay()->toDateString()],
            'channel' => 'sms',
            'scheduled_for' => now()->addHour(),
            'status' => 'scheduled',
        ]);

        $result = app(AnnouncementService::class)->sendDueAnnouncements();

        $this->assertSame(['processed' => 1, 'failed' => 0], $result);
        $this->assertSame('queued', $dueAnnouncement->fresh()->status);
        Bus::assertBatchCount(1);
        $this->assertSame('scheduled', $futureAnnouncement->fresh()->status);
    }

    public function test_reminder_command_only_processes_hospitals_with_reminders_enabled(): void
    {
        Bus::fake();
        $this->travelTo(CarbonImmutable::parse('2026-10-22 08:00:00'));
        $enabledHospital = Hospital::factory()->create([
            'reminder_enabled' => true,
        ]);
        $disabledHospital = Hospital::factory()->create([
            'reminder_enabled' => false,
        ]);
        app()->instance('currentHospital', $enabledHospital);
        User::factory()->for($enabledHospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        User::factory()->for($enabledHospital, 'hospital')->create([
            'is_doctor' => true,
            'role' => 'doctor',
        ]);

        AppointmentRequest::factory()->create([
            'hospital_id' => $enabledHospital->id,
            'preferred_date' => today()->addDay(),
            'slot_start_time' => '08:00:00',
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        AppointmentRequest::factory()->create([
            'hospital_id' => $enabledHospital->id,
            'preferred_date' => today()->addDay(),
            'slot_start_time' => '08:03:00',
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);

        app()->instance('currentHospital', $disabledHospital);
        User::factory()->for($disabledHospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        User::factory()->for($disabledHospital, 'hospital')->create([
            'is_doctor' => true,
            'role' => 'doctor',
        ]);
        AppointmentRequest::factory()->create([
            'hospital_id' => $disabledHospital->id,
            'preferred_date' => today()->addDay(),
            'slot_start_time' => '08:00:00',
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);

        Artisan::call('appointments:send-reminders');
        $this->assertDatabaseCount('announcements', 1);
        $this->travelTo(CarbonImmutable::parse('2026-10-22 08:05:00'));
        Artisan::call('appointments:send-reminders');

        $this->assertDatabaseHas('announcements', [
            'hospital_id' => $enabledHospital->id,
            'type' => 'reminder',
            'reminder_appointment_id' => AppointmentRequest::withoutGlobalScope('hospital')
                ->where('hospital_id', $enabledHospital->id)
                ->where('slot_start_time', '08:00:00')
                ->value('id'),
        ]);
        $reminderAppointment = AppointmentRequest::withoutGlobalScope('hospital')
            ->where('hospital_id', $enabledHospital->id)
            ->where('slot_start_time', '08:00:00')
            ->firstOrFail();
        $recipient = AnnouncementRecipient::query()
            ->where('appointment_request_id', $reminderAppointment->id)
            ->firstOrFail();
        $this->assertStringContainsString($reminderAppointment->name, $recipient->rendered_message);
        $this->assertStringContainsString('Reply 1 to confirm, 2 to reschedule.', $recipient->rendered_message);
        $this->assertDatabaseCount('announcements', 2);
        $this->assertDatabaseMissing('announcements', [
            'hospital_id' => $disabledHospital->id,
            'type' => 'reminder',
        ]);
    }

    public function test_reminders_are_scheduled_at_the_configured_lead_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-22 08:00:00'));
        $hospital = Hospital::factory()->create([
            'reminder_enabled' => true,
            'reminder_hours_before' => 36,
        ]);
        app()->instance('currentHospital', $hospital);
        User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        AppointmentRequest::factory()->for($hospital)->create([
            'preferred_date' => '2026-10-23',
            'slot_start_time' => '19:59:00',
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        AppointmentRequest::factory()->for($hospital)->create([
            'preferred_date' => '2026-10-23',
            'slot_start_time' => '20:01:00',
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);

        $announcements = app(AnnouncementService::class)->scheduleReminderAnnouncements($hospital);

        $this->assertCount(1, $announcements);
        $this->assertSame('reminder', $announcements->first()->type);
    }

    public function test_appointment_23_hours_away_sends_a_dynamic_whatsapp_reminder(): void
    {
        Bus::fake();
        $this->travelTo(CarbonImmutable::parse('2026-10-22 08:00:00'));
        $hospital = Hospital::factory()->create(['reminder_enabled' => true]);
        app()->instance('currentHospital', $hospital);
        $doctor = User::factory()->for($hospital, 'hospital')->create([
            'name' => 'Dr. Amina Njeri',
            'is_doctor' => true,
            'role' => 'doctor',
        ]);
        $service = Service::query()->create([
            'hospital_id' => $hospital->id,
            'name' => 'General Consultation',
            'price' => 1500,
            'duration_minutes' => 30,
            'is_active' => true,
        ]);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $appointment = AppointmentRequest::factory()->for($hospital)->create([
            'doctor_id' => $doctor->id,
            'service_id' => $service->id,
            'name' => 'Jane Doe',
            'phone' => '254712345678',
            'preferred_date' => '2026-10-23',
            'slot_start_time' => '07:00:00',
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        $whatsApp = \Mockery::mock(WhatsAppService::class);
        $whatsApp->shouldReceive('sendMessage')
            ->twice()
            ->with(
                '254712345678',
                'Hi Jane Doe, this is a reminder of your General Consultation appointment with Dr. Amina Njeri on 23 Oct 2026 at 7:00 AM. Reply 1 to confirm, 2 to reschedule.',
            )
            ->andReturn(['success' => true, 'message' => 'accepted']);
        $this->app->instance(WhatsAppService::class, $whatsApp);

        $exitCode = Artisan::call('appointments:send-reminders');

        $this->assertSame(0, $exitCode, Artisan::output());
        $this->assertDatabaseHas('announcements', [
            'hospital_id' => $hospital->id,
            'reminder_appointment_id' => $appointment->id,
            'reminder_stage' => '24h',
            'channel' => 'whatsapp',
            'status' => 'queued',
        ]);
        $primaryReminder = Announcement::query()
            ->where('hospital_id', $hospital->id)
            ->where('reminder_appointment_id', $appointment->id)
            ->where('reminder_stage', '24h')
            ->firstOrFail();
        app(AnnouncementService::class)->sendRecipient(
            $primaryReminder->id,
            $appointment->id,
            $hospital->id,
        );
        $this->assertSame('sent', $primaryReminder->fresh()->status);
        $this->assertNotNull($appointment->fresh()->reminder_sent_at);

        $this->travelTo(CarbonImmutable::parse('2026-10-23 05:00:00'));
        $exitCode = Artisan::call('appointments:send-reminders');

        $this->assertSame(0, $exitCode, Artisan::output());
        $this->assertDatabaseHas('announcements', [
            'hospital_id' => $hospital->id,
            'reminder_appointment_id' => $appointment->id,
            'reminder_stage' => '2h',
            'channel' => 'whatsapp',
            'status' => 'queued',
        ]);
        $twoHourReminder = Announcement::query()
            ->where('hospital_id', $hospital->id)
            ->where('reminder_appointment_id', $appointment->id)
            ->where('reminder_stage', '2h')
            ->firstOrFail();
        app(AnnouncementService::class)->sendRecipient(
            $twoHourReminder->id,
            $appointment->id,
            $hospital->id,
        );
        $this->assertSame('sent', $twoHourReminder->fresh()->status);
        $this->assertNotNull($appointment->fresh()->reminder_sent_at);
        Bus::assertBatchCount(2);
    }

    public function test_production_log_sms_reminder_records_delivery_for_its_appointment_without_http(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-22 08:00:00'));
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $doctor = User::factory()->for($hospital, 'hospital')->create([
            'name' => 'Dr. Amina Njeri',
            'is_doctor' => true,
            'role' => 'doctor',
        ]);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $service = Service::query()->create([
            'hospital_id' => $hospital->id,
            'name' => 'General Consultation',
            'price' => 1500,
            'duration_minutes' => 30,
            'is_active' => true,
        ]);
        $appointment = AppointmentRequest::factory()->for($hospital)->create([
            'doctor_id' => $doctor->id,
            'service_id' => $service->id,
            'name' => 'Reminder Test Patient',
            'phone' => '254700000099',
            'preferred_date' => '2026-10-23',
            'slot_start_time' => '09:00:00',
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        (new HospitalSettings)->for($hospital)->setCredential('sms', [
            'provider' => 'log',
            'from' => 'TEST',
        ]);
        $announcement = Announcement::query()->create([
            'hospital_id' => $hospital->id,
            'sent_by_user_id' => $admin->id,
            'reminder_appointment_id' => $appointment->id,
            'reminder_stage' => '24h',
            'type' => 'reminder',
            'message' => Hospital::DEFAULT_REMINDER_MESSAGE_TEMPLATE,
            'audience_filter' => ['appointment_date' => '2026-10-23'],
            'channel' => 'sms',
            'scheduled_for' => now(),
            'status' => 'scheduled',
        ]);
        app()->detectEnvironment(static fn (...$arguments): string => 'production');
        Http::preventStrayRequests();

        app(AnnouncementService::class)->sendAnnouncement($announcement);

        $this->assertDatabaseHas('announcements', [
            'id' => $announcement->id,
            'status' => 'sent',
            'recipients_count' => 1,
        ]);
        $this->assertDatabaseHas('notification_logs', [
            'hospital_id' => $hospital->id,
            'appointment_request_id' => $appointment->id,
            'channel' => 'sms',
            'provider' => 'log',
            'status' => 'logged',
        ]);
        $this->assertDatabaseHas('announcement_recipients', [
            'announcement_id' => $announcement->id,
            'appointment_request_id' => $appointment->id,
            'recipient_name' => 'Reminder Test Patient',
            'recipient_phone' => '254700000099',
            'rendered_message' => 'Hi Reminder Test Patient, this is a reminder of your General Consultation appointment with Dr. Amina Njeri on 23 Oct 2026 at 9:00 AM. Reply 1 to confirm, 2 to reschedule.',
            'delivery_status' => 'sent',
        ]);
        Http::assertSentCount(0);
    }

    public function test_reminders_use_defaults_when_legacy_settings_and_reference_are_null(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-22 08:00:00'));
        $hospital = Hospital::factory()->create(['reminder_enabled' => true]);
        $legacyTemplate = 'Hello {patient_name}, this is a reminder of your appointment with {doctor_name} tomorrow at {appointment_time}. Reply STOP to opt out.';
        $hospital->forceFill([
            'reminder_hours_before' => null,
            'reminder_message_template' => $legacyTemplate,
        ])->save();
        app()->instance('currentHospital', $hospital);
        User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $appointment = AppointmentRequest::factory()->for($hospital)->create([
            'preferred_date' => '2026-10-23',
            'slot_start_time' => '08:00:00',
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        $appointment->forceFill(['booking_reference' => null])->save();

        $announcements = app(AnnouncementService::class)->scheduleReminderAnnouncements($hospital->fresh());

        $this->assertCount(1, $announcements);
        $this->assertSame($legacyTemplate, $announcements->first()->message);
        $this->assertNull($hospital->fresh()->reminder_hours_before);
        $this->assertSame($legacyTemplate, $hospital->fresh()->reminder_message_template);
        $this->assertNull($appointment->fresh()->booking_reference);
    }

    public function test_combined_announcement_falls_back_to_sms_when_whatsapp_is_not_configured(): void
    {
        config(['integrations.allow_global_fallback' => false]);
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $admin = User::factory()->for($hospital, 'hospital')->create([
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $appointment = AppointmentRequest::factory()->for($hospital)->create([
            'preferred_date' => today()->addDay(),
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        $announcement = Announcement::query()->create([
            'hospital_id' => $hospital->id,
            'sent_by_user_id' => $admin->id,
            'type' => 'announcement',
            'message' => 'Hello {patient_name}.',
            'audience_filter' => ['appointment_date' => 'tomorrow'],
            'channel' => 'both',
            'status' => 'draft',
        ]);
        Log::spy();

        app(AnnouncementService::class)->sendAnnouncement($announcement);

        $this->assertDatabaseHas('announcements', [
            'id' => $announcement->id,
            'status' => 'sent',
            'recipients_count' => 1,
        ]);
        $this->assertDatabaseHas('announcement_recipients', [
            'announcement_id' => $announcement->id,
            'appointment_request_id' => $appointment->id,
            'delivery_status' => 'sent',
        ]);
        Log::shouldHaveReceived('info')
            ->with('WhatsApp not configured; announcement was delivered via SMS only.', \Mockery::on(
                fn (array $context): bool => $context['announcement_id'] === $announcement->id,
            ))
            ->once();
    }

    public function test_migration_repairs_missing_indexes_on_existing_announcement_tables(): void
    {
        Schema::table('announcement_recipients', function (Blueprint $table): void {
            $table->dropUnique('ann_recipient_appointment_unique');
            $table->dropIndex('ann_recipient_delivery_status_idx');
        });

        $migration = require database_path('migrations/2026_10_22_211329_create_announcements_tables.php');
        $migration->up();

        $this->assertTrue(Schema::hasIndex(
            'announcement_recipients',
            ['announcement_id', 'appointment_request_id'],
            'unique',
        ));
        $this->assertTrue(Schema::hasIndex(
            'announcement_recipients',
            ['announcement_id', 'delivery_status'],
        ));
        $this->assertContains(
            'ann_recipient_appointment_unique',
            Schema::getIndexListing('announcement_recipients'),
        );
        $this->assertContains(
            'ann_recipient_delivery_status_idx',
            Schema::getIndexListing('announcement_recipients'),
        );
    }

    public function test_migration_adds_service_placeholder_to_unchanged_default_reminder_templates(): void
    {
        $currentDefault = 'Hi {patient_name}, this is a reminder of your appointment with {doctor_name} on {appointment_time}. Reply 1 to confirm, 2 to reschedule.';
        $legacyDefault = 'Hello {patient_name}, this is a reminder of your appointment with {doctor_name} tomorrow at {appointment_time}. Reply STOP to opt out.';
        $currentHospital = Hospital::factory()->create([
            'reminder_message_template' => $currentDefault,
        ]);
        $legacyHospital = Hospital::factory()->create([
            'reminder_message_template' => $legacyDefault,
        ]);
        $customHospital = Hospital::factory()->create([
            'reminder_message_template' => 'Custom template for {patient_name}.',
        ]);
        $migration = require database_path('migrations/2026_11_19_202803_update_default_appointment_reminder_templates.php');

        $migration->up();

        $this->assertSame(Hospital::DEFAULT_REMINDER_MESSAGE_TEMPLATE, $currentHospital->fresh()->reminder_message_template);
        $this->assertSame(
            'Hello {patient_name}, this is a reminder of your {service_name} appointment with {doctor_name} tomorrow at {appointment_time}. Reply STOP to opt out.',
            $legacyHospital->fresh()->reminder_message_template,
        );
        $this->assertSame('Custom template for {patient_name}.', $customHospital->fresh()->reminder_message_template);

        $migration->down();

        $this->assertSame($currentDefault, $currentHospital->fresh()->reminder_message_template);
        $this->assertSame($legacyDefault, $legacyHospital->fresh()->reminder_message_template);
        $this->assertSame('Custom template for {patient_name}.', $customHospital->fresh()->reminder_message_template);
    }
}
