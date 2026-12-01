<?php

namespace App\Jobs;

use App\Exceptions\MissingProviderCredentialsException;
use App\Models\AppointmentRequest;
use App\Models\Hospital;
use App\Services\NotificationService;
use App\Services\WhatsAppService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Throwable;

class SendAppointmentPortalLink implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 30];

    public function __construct(
        public readonly int $appointmentId,
        public readonly int $hospitalId,
    ) {}

    public function handle(WhatsAppService $whatsApp, NotificationService $notifications): void
    {
        $previousHospital = app()->bound('currentHospital') ? app('currentHospital') : null;

        try {
            $hospital = Hospital::withoutGlobalScopes()->findOrFail($this->hospitalId);
            app()->instance('currentHospital', $hospital);

            $appointment = AppointmentRequest::query()
                ->where('hospital_id', $this->hospitalId)
                ->with([
                    'doctor' => fn ($query) => $query->where('hospital_id', $this->hospitalId),
                    'service' => fn ($query) => $query->where('hospital_id', $this->hospitalId),
                ])
                ->findOrFail($this->appointmentId);

            if (blank($appointment->phone)) {
                Log::warning('Appointment portal link was not sent because the patient has no phone number.', [
                    'appointment_id' => $appointment->id,
                    'hospital_id' => $this->hospitalId,
                ]);

                return;
            }

            $expiresAt = CarbonImmutable::now()->addDays(7);
            $portalUrl = URL::temporarySignedRoute(
                'patient-portal.show',
                $expiresAt,
                ['appointment' => $appointment->id],
            );
            $messageLines = [];
            if (filled($appointment->name)) {
                $messageLines[] = 'Hi '.$appointment->name.',';
            }

            $messageLines = array_merge($messageLines, [
                $appointment->status === AppointmentRequest::STATUS_CONFIRMED
                    ? 'Your appointment is confirmed.'
                    : 'Your appointment request has been received.',
                'Booking: '.$appointment->booking_reference,
                sprintf(
                    '%s with %s on %s at %s',
                    $appointment->service?->name ?? $appointment->reason,
                    $appointment->doctor?->name ?? 'your doctor',
                    $appointment->preferred_date?->format('D M j') ?? 'the scheduled date',
                    $appointment->slot_start_time
                        ? CarbonImmutable::parse($appointment->slot_start_time)->format('g:i A')
                        : 'the scheduled time',
                ),
                'Manage your appointment: '.$portalUrl,
            ]);
            $message = implode("\n", $messageLines);

            if ($appointment->status === AppointmentRequest::STATUS_CONFIRMED && filled($appointment->intake_token)) {
                $message .= "\n\nBefore your visit, please fill this short form (takes 1 minute):\n"
                    .route('intake.show', ['token' => $appointment->intake_token]);
            }

            $whatsAppAccepted = false;
            try {
                $result = $whatsApp->sendMessage($appointment->phone, $message, $appointment->id);
                $whatsAppAccepted = $result['success'];
                if (! $whatsAppAccepted) {
                    Log::warning('Appointment portal link WhatsApp message was not accepted.', [
                        'appointment_id' => $appointment->id,
                        'hospital_id' => $this->hospitalId,
                        'message' => $result['message'],
                    ]);
                }
            } catch (Throwable $exception) {
                Log::warning('Appointment portal link WhatsApp delivery failed; attempting SMS fallback.', [
                    'appointment_id' => $appointment->id,
                    'hospital_id' => $this->hospitalId,
                    'exception_class' => $exception::class,
                ]);
            }

            if (! $whatsAppAccepted) {
                if (! $notifications->smsIsConfigured()) {
                    $notifications->recordUnavailableDelivery('sms', 'unconfigured', $appointment->id);
                    Log::warning('Appointment portal link SMS fallback is not configured.', [
                        'appointment_id' => $appointment->id,
                        'hospital_id' => $this->hospitalId,
                    ]);
                } else {
                    try {
                        if (! $notifications->sendSms($appointment->phone, $message, $appointment->id)) {
                            Log::warning('Appointment portal link SMS fallback was not accepted.', [
                                'appointment_id' => $appointment->id,
                                'hospital_id' => $this->hospitalId,
                            ]);
                        }
                    } catch (MissingProviderCredentialsException $exception) {
                        $notifications->recordUnavailableDelivery(
                            'sms',
                            mb_strtolower($exception->provider),
                            $appointment->id,
                        );
                        Log::warning('Appointment portal link SMS fallback is not configured.', [
                            'appointment_id' => $appointment->id,
                            'hospital_id' => $this->hospitalId,
                        ]);
                    }
                }
            }
        } catch (Throwable $exception) {
            Log::error('Unable to send an appointment portal link.', [
                'appointment_id' => $this->appointmentId,
                'hospital_id' => $this->hospitalId,
                'exception_class' => $exception::class,
            ]);

            throw $exception;
        } finally {
            if ($previousHospital !== null) {
                app()->instance('currentHospital', $previousHospital);
            } else {
                app()->forgetInstance('currentHospital');
            }
        }
    }
}
