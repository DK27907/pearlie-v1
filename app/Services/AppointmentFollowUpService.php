<?php

namespace App\Services;

use App\Exceptions\MissingProviderCredentialsException;
use App\Models\AnnouncementRecipient;
use App\Models\AppointmentRequest;
use App\Models\Hospital;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

class AppointmentFollowUpService
{
    public function __construct(
        private readonly WhatsAppService $whatsApp,
        private readonly NotificationService $notifications,
    ) {}

    public function sendIfDue(int $appointmentId, int $hospitalId): ?bool
    {
        return Cache::lock("appointment-follow-up:{$hospitalId}:{$appointmentId}", 120)
            ->block(10, function () use ($appointmentId, $hospitalId): ?bool {
                $appointment = DB::transaction(function () use ($appointmentId, $hospitalId): ?AppointmentRequest {
                    return AppointmentRequest::withoutGlobalScopes()
                        ->where('hospital_id', $hospitalId)
                        ->whereKey($appointmentId)
                        ->where('status', AppointmentRequest::STATUS_COMPLETED)
                        ->where('updated_at', '<=', now()->subHours(24))
                        ->whereNull('feedback_requested_at')
                        ->lockForUpdate()
                        ->first();
                });

                if ($appointment === null) {
                    return null;
                }

                $hospital = Hospital::withoutGlobalScopes()
                    ->whereKey($hospitalId)
                    ->firstOrFail();
                $hadCurrentHospital = app()->bound('currentHospital');
                $previousHospital = $hadCurrentHospital ? app('currentHospital') : null;
                app()->instance('currentHospital', $hospital);

                try {
                    $doctorName = User::withoutGlobalScopes()
                        ->where('hospital_id', $hospitalId)
                        ->whereKey($appointment->doctor_id)
                        ->value('name');
                    $doctorLabel = filled($doctorName)
                        ? (preg_match('/^dr\.?\s/i', $doctorName) === 1 ? $doctorName : 'Dr. '.$doctorName)
                        : 'your doctor';
                    $message = sprintf(
                        'Hi %s, thank you for visiting %s. We\'d love to hear about your experience with %s. Please reply with a number from 1 (Poor) to 5 (Excellent).',
                        $appointment->name ?: 'there',
                        $hospital->name,
                        $doctorLabel,
                    );

                    $accepted = $this->whatsApp->isConfigured()
                        && $this->whatsApp->sendMessage(
                            (string) $appointment->phone,
                            $message,
                            $appointment->id,
                        )['success'];

                    if (! $accepted) {
                        $feedbackUrl = $this->feedbackFormUrl($appointment);
                        if ($feedbackUrl === null) {
                            Log::warning('Post-visit feedback was not sent because no valid feedback URL could be generated.', [
                                'appointment_id' => $appointment->id,
                                'hospital_id' => $hospitalId,
                            ]);

                            return false;
                        }

                        $smsMessage = sprintf(
                            'Hi %s, thank you for visiting %s. Please rate your visit securely here: %s',
                            $appointment->name ?: 'there',
                            $hospital->name,
                            $feedbackUrl,
                        );

                        try {
                            $accepted = $this->notifications->sendSms(
                                (string) $appointment->phone,
                                $smsMessage,
                                $appointment->id,
                            );
                        } catch (MissingProviderCredentialsException $exception) {
                            $this->notifications->recordUnavailableDelivery(
                                'sms',
                                mb_strtolower($exception->provider),
                                $appointment->id,
                            );
                            $accepted = false;
                        }
                    }

                    if (! $accepted) {
                        return false;
                    }

                    return DB::transaction(function () use ($appointmentId, $hospitalId): bool {
                        $lockedAppointment = AppointmentRequest::withoutGlobalScopes()
                            ->where('hospital_id', $hospitalId)
                            ->whereKey($appointmentId)
                            ->whereNull('feedback_requested_at')
                            ->lockForUpdate()
                            ->first();

                        if ($lockedAppointment === null) {
                            return false;
                        }

                        $lockedAppointment->forceFill([
                            'feedback_requested_at' => now(),
                        ])->save();

                        return true;
                    });
                } finally {
                    if ($hadCurrentHospital) {
                        app()->instance('currentHospital', $previousHospital);
                    } else {
                        app()->forgetInstance('currentHospital');
                    }
                }
            });
    }

    public function captureReply(
        Hospital $hospital,
        string $channel,
        string $profileIdentity,
        string $message,
    ): ?string {
        $identityHash = $this->identityHash($hospital, $channel, $profileIdentity);
        $reply = trim($message);

        return DB::transaction(function () use ($hospital, $identityHash, $reply): ?string {
            $appointment = AppointmentRequest::withoutGlobalScopes()
                ->where('hospital_id', $hospital->id)
                ->where('feedback_identity_hash', $identityHash)
                ->where('status', AppointmentRequest::STATUS_COMPLETED)
                ->orderByDesc('preferred_date')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($appointment === null || $appointment->feedback_requested_at === null) {
                return null;
            }

            if ($appointment->feedback_score === null) {
                if (preg_match('/^[1-5]$/', $reply) !== 1) {
                    return null;
                }

                $score = (int) $reply;
                $appointment->forceFill(['feedback_score' => $score])->save();

                return $this->feedbackResponse($hospital, $score);
            }

            if ($appointment->feedback_comment !== null || $reply === '' || preg_match('/^[1-5]$/', $reply) === 1) {
                return null;
            }

            $appointment->forceFill(['feedback_comment' => $reply])->save();

            return 'We appreciate your feedback. Have a great day!';
        });
    }

    public function identityHash(Hospital $hospital, string $channel, string $profileIdentity): string
    {
        $identity = $channel === 'whatsapp'
            ? $this->normalizePhone($profileIdentity)
            : $profileIdentity;

        return hash('sha256', implode(':', [
            $hospital->id,
            $channel,
            $identity,
        ]));
    }

    public function captureScore(Hospital $hospital, int $appointmentId, int $score): ?string
    {
        if ($score < 1 || $score > 5) {
            return null;
        }

        return DB::transaction(function () use ($hospital, $appointmentId, $score): ?string {
            $appointment = AppointmentRequest::withoutGlobalScopes()
                ->where('hospital_id', $hospital->id)
                ->whereKey($appointmentId)
                ->where('status', AppointmentRequest::STATUS_COMPLETED)
                ->whereNotNull('feedback_requested_at')
                ->lockForUpdate()
                ->first();

            if ($appointment === null) {
                return null;
            }

            if ($appointment->feedback_score === null) {
                $appointment->forceFill(['feedback_score' => $score])->save();
            }

            return $this->feedbackResponse($hospital, (int) $appointment->feedback_score);
        });
    }

    public function findRecentReminderAppointment(
        Hospital $hospital,
        string $channel,
        string $profileIdentity,
    ): ?AppointmentRequest {
        if ($channel !== 'whatsapp') {
            return null;
        }

        $normalizedIdentity = $this->normalizePhone($profileIdentity);
        if ($normalizedIdentity === '') {
            return null;
        }

        $recipients = AnnouncementRecipient::query()
            ->where('delivery_status', 'sent')
            ->whereNotNull('sent_at')
            ->where('sent_at', '>=', now()->subDays(7))
            ->whereHas('announcement', static function ($query) use ($hospital): void {
                $query->where('hospital_id', $hospital->id)
                    ->where('type', 'reminder')
                    ->where('channel', 'whatsapp')
                    ->where('status', 'sent');
            })
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        foreach ($recipients as $recipient) {
            if ($this->normalizePhone($recipient->recipient_phone) !== $normalizedIdentity) {
                continue;
            }

            $appointment = AppointmentRequest::query()
                ->where('hospital_id', $hospital->id)
                ->whereKey($recipient->appointment_request_id)
                ->where('status', AppointmentRequest::STATUS_CONFIRMED)
                ->whereDate('preferred_date', '>=', today())
                ->first();

            if ($appointment === null) {
                return null;
            }

            return $this->isUpcoming($appointment)
                && $this->normalizePhone((string) $appointment->phone) === $normalizedIdentity
                ? $appointment
                : null;
        }

        return null;
    }

    public function matchesWhatsAppPhone(string $storedPhone, string $profileIdentity): bool
    {
        $normalizedStoredPhone = $this->normalizePhone($storedPhone);

        return $normalizedStoredPhone !== ''
            && $normalizedStoredPhone === $this->normalizePhone($profileIdentity);
    }

    public function confirmPatientAttendance(AppointmentRequest $appointment): bool
    {
        return DB::transaction(function () use ($appointment): bool {
            $lockedAppointment = AppointmentRequest::withoutGlobalScopes()
                ->where('hospital_id', $appointment->hospital_id)
                ->whereKey($appointment->id)
                ->lockForUpdate()
                ->first();

            if ($lockedAppointment === null
                || $lockedAppointment->status !== AppointmentRequest::STATUS_CONFIRMED
                || ! $this->isUpcoming($lockedAppointment)
            ) {
                return false;
            }

            if ($lockedAppointment->patient_confirmed_at === null) {
                $lockedAppointment->forceFill(['patient_confirmed_at' => now()])->save();
            }

            return true;
        });
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '0')) {
            return '254'.substr($digits, 1);
        }

        if (str_starts_with($digits, '7') && strlen($digits) === 9) {
            return '254'.$digits;
        }

        return $digits;
    }

    private function feedbackResponse(Hospital $hospital, int $score): string
    {
        $response = 'Thank you for your feedback! If you have any comments, just type them here.';
        $reviewUrl = data_get($hospital->settings, 'google_review_url');

        if (
            $score >= 4
            && is_string($reviewUrl)
            && filter_var($reviewUrl, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($reviewUrl, PHP_URL_SCHEME)), ['http', 'https'], true)
        ) {
            $response .= ' If you had a great experience, please leave us a review on Google: '.$reviewUrl;
        }

        return $response;
    }

    private function feedbackFormUrl(AppointmentRequest $appointment): ?string
    {
        $applicationUrl = config('app.url');
        $scheme = is_string($applicationUrl)
            ? strtolower((string) parse_url($applicationUrl, PHP_URL_SCHEME))
            : '';
        $host = is_string($applicationUrl)
            ? parse_url($applicationUrl, PHP_URL_HOST)
            : null;

        if (
            ! is_string($applicationUrl)
            || filter_var($applicationUrl, FILTER_VALIDATE_URL) === false
            || ! in_array($scheme, ['http', 'https'], true)
            || ! is_string($host)
            || $host === ''
        ) {
            return null;
        }

        return URL::temporarySignedRoute(
            'patient-portal.feedback',
            now()->addDays(7),
            ['appointment' => $appointment->id],
        );
    }

    private function isUpcoming(AppointmentRequest $appointment): bool
    {
        if ($appointment->preferred_date === null || blank($appointment->slot_start_time)) {
            return false;
        }

        return CarbonImmutable::parse(
            $appointment->preferred_date->toDateString().' '.$appointment->slot_start_time,
            config('app.timezone'),
        )->isAfter(now());
    }
}
