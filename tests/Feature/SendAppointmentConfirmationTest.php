<?php

namespace Tests\Feature;

use App\Jobs\SendAppointmentConfirmation;
use App\Models\AppointmentRequest;
use App\Models\Hospital;
use App\Services\NotificationService;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class SendAppointmentConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmation_falls_back_to_configured_sms_when_whatsapp_fails(): void
    {
        Queue::fake();
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $appointment = AppointmentRequest::factory()->for($hospital)->create([
            'name' => 'Jane Doe',
            'phone' => '254712345678',
            'preferred_date' => today()->addDays(2),
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        $this->assertSame('254712345678', $appointment->fresh()->phone);
        $this->assertSame(AppointmentRequest::STATUS_CONFIRMED, $appointment->fresh()->status);
        $sentMessage = null;
        $sentPhone = null;
        $sentAppointmentId = null;
        $whatsApp = Mockery::mock(WhatsAppService::class);
        $whatsApp->shouldReceive('sendMessage')
            ->once()
            ->andReturnUsing(function (string $phone, string $message, int $appointmentRequestId) use (
                &$sentMessage,
                &$sentPhone,
                &$sentAppointmentId,
            ): array {
                $sentPhone = $phone;
                $sentAppointmentId = $appointmentRequestId;
                $sentMessage = $message;

                return ['success' => false, 'message' => 'WhatsApp rejected delivery.'];
            });
        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('smsIsConfigured')->once()->andReturnTrue();
        $notifications->shouldReceive('sendSms')
            ->once()
            ->with('254712345678', Mockery::type('string'), $appointment->id)
            ->andReturnTrue();

        (new SendAppointmentConfirmation($appointment->id, $hospital->id))
            ->handle($whatsApp, $notifications);

        $this->assertSame('254712345678', $sentPhone);
        $this->assertSame($appointment->id, $sentAppointmentId);
        $this->assertStringContainsString('Jane Doe', $sentMessage);
        $this->assertStringContainsString($appointment->booking_reference, $sentMessage);
    }

    public function test_confirmation_records_sms_as_unavailable_when_sms_is_not_configured(): void
    {
        Queue::fake();
        $hospital = Hospital::factory()->create();
        app()->instance('currentHospital', $hospital);
        $appointment = AppointmentRequest::factory()->for($hospital)->create([
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        $whatsApp = Mockery::mock(WhatsAppService::class);
        $whatsApp->shouldReceive('sendMessage')
            ->once()
            ->andReturn(['success' => false, 'message' => 'WhatsApp rejected delivery.']);
        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('smsIsConfigured')->once()->andReturnFalse();
        $notifications->shouldReceive('recordUnavailableDelivery')
            ->once()
            ->with('sms', 'unconfigured', $appointment->id);

        (new SendAppointmentConfirmation($appointment->id, $hospital->id))
            ->handle($whatsApp, $notifications);
    }
}
