<?php

namespace App\Services;

use App\Jobs\SendBulkNotification;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\AppointmentRequest;
use App\Models\Hospital;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class AnnouncementService
{
    public function __construct(
        private readonly SmsService $sms,
        private readonly WhatsAppService $whatsApp,
    ) {}

    /**
     * @return Collection<int, AppointmentRequest>
     */
    public function buildRecipients(Announcement $announcement): Collection
    {
        $filter = $announcement->audience_filter ?? [];
        $query = AppointmentRequest::withoutGlobalScope('hospital')
            ->with(['doctor:id,name', 'service:id,name', 'hospital:id,name'])
            ->where('hospital_id', $announcement->hospital_id)
            ->whereNotNull('phone')
            ->where('phone', '!=', '');

        if ($announcement->type === 'reminder') {
            if (! $announcement->reminder_appointment_id) {
                return new Collection;
            }

            $query->whereKey($announcement->reminder_appointment_id)
                ->where('status', AppointmentRequest::STATUS_CONFIRMED);
        } elseif (($filter['appointment_date'] ?? null) === 'selected') {
            $appointmentIds = collect($filter['appointment_ids'] ?? [])
                ->filter(static fn (mixed $id): bool => filter_var($id, FILTER_VALIDATE_INT) !== false)
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->values();

            if ($appointmentIds->isEmpty()) {
                return new Collection;
            }

            $today = now()->toDateString();
            $query->whereIn('id', $appointmentIds)
                ->whereBetween('preferred_date', [
                    now()->subDays(30)->toDateString(),
                    now()->addDays(7)->toDateString(),
                ])
                ->where(function ($query) use ($today): void {
                    $query->where(function ($future) use ($today): void {
                        $future->whereDate('preferred_date', '>=', $today)
                            ->whereIn('status', [
                                AppointmentRequest::STATUS_PENDING,
                                AppointmentRequest::STATUS_CONFIRMED,
                            ]);
                    })->orWhere(function ($past) use ($today): void {
                        $past->whereDate('preferred_date', '<', $today)
                            ->whereIn('status', [
                                AppointmentRequest::STATUS_COMPLETED,
                                AppointmentRequest::STATUS_NO_SHOW,
                            ]);
                    });
                });
        }

        if (($filter['appointment_date'] ?? null) !== 'selected') {
            $query->whereIn('status', [
                AppointmentRequest::STATUS_PENDING,
                AppointmentRequest::STATUS_CONFIRMED,
            ]);

            $appointmentDate = $filter['appointment_date'] ?? 'tomorrow';
            if ($appointmentDate === 'tomorrow') {
                $query->whereDate('preferred_date', now()->addDay()->toDateString());
            } elseif ($appointmentDate === 'upcoming') {
                $query->whereDate('preferred_date', '>=', today()->toDateString());
            } elseif (is_string($appointmentDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $appointmentDate) === 1) {
                $query->whereDate('preferred_date', $appointmentDate);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if (filled($filter['doctor_id'] ?? null)) {
            $query->where('doctor_id', (int) $filter['doctor_id']);
        }

        if (filled($filter['service_id'] ?? null)) {
            $query->where('service_id', (int) $filter['service_id']);
        }

        return $query->orderBy('id')->get();
    }

    public function dispatchAnnouncement(Announcement $announcement): int
    {
        $recipientAppointmentIds = DB::transaction(function () use ($announcement): array {
            $lockedAnnouncement = Announcement::query()
                ->where('hospital_id', $announcement->hospital_id)
                ->lockForUpdate()
                ->findOrFail($announcement->id);

            if (! in_array($lockedAnnouncement->status, ['draft', 'scheduled', 'queued', 'sending'], true)) {
                return [];
            }

            if (in_array($lockedAnnouncement->status, ['draft', 'scheduled'], true)) {
                $appointments = $this->buildRecipients($lockedAnnouncement);

                foreach ($appointments as $appointment) {
                    AnnouncementRecipient::query()->firstOrCreate(
                        [
                            'announcement_id' => $lockedAnnouncement->id,
                            'appointment_request_id' => $appointment->id,
                        ],
                        [
                            'recipient_name' => $appointment->name,
                            'recipient_phone' => $appointment->phone,
                            'rendered_message' => $this->renderForAppointment($lockedAnnouncement, $appointment),
                            'delivery_status' => 'queued',
                        ],
                    );
                }

                if ($appointments->isEmpty()) {
                    $lockedAnnouncement->forceFill([
                        'recipients_count' => 0,
                        'sent_at' => now(),
                        'status' => 'failed',
                    ])->save();

                    return [];
                }

                $lockedAnnouncement->forceFill([
                    'recipients_count' => $lockedAnnouncement->recipients()->count(),
                    'sent_at' => null,
                    'status' => 'queued',
                ])->save();
            }

            return AnnouncementRecipient::query()
                ->where('announcement_id', $lockedAnnouncement->id)
                ->where(function ($query): void {
                    $query->where('delivery_status', 'queued')
                        ->orWhere(function ($stale): void {
                            $stale->where('delivery_status', 'sending')
                                ->where('updated_at', '<=', now()->subMinutes(10));
                        });
                })
                ->whereNotNull('appointment_request_id')
                ->orderBy('id')
                ->pluck('appointment_request_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();
        });

        foreach (array_chunk($recipientAppointmentIds, 50) as $appointmentIds) {
            $jobs = array_map(
                fn (int $appointmentRequestId): SendBulkNotification => new SendBulkNotification(
                    (int) $announcement->id,
                    $appointmentRequestId,
                    (int) $announcement->hospital_id,
                ),
                $appointmentIds,
            );

            $connection = config('queue.default');

            Bus::batch($jobs)
                ->name('Announcement '.$announcement->id.' recipients')
                ->onConnection($connection)
                ->onQueue(config('queue.connections.'.$connection.'.queue', 'default'))
                ->allowFailures()
                ->dispatch();
        }

        return count($recipientAppointmentIds);
    }

    /**
     * @return BaseCollection<int, Announcement>
     */
    public function scheduleReminderAnnouncements(Hospital $hospital): BaseCollection
    {
        $now = now()->toImmutable();
        $hoursBefore = min(168, max(1, (int) ($hospital->reminder_hours_before ?? 24)));
        $leadTimes = collect([$hoursBefore, 2])->unique()->sortDesc()->values()->all();
        $dueAnnouncements = new BaseCollection;

        foreach ($leadTimes as $index => $leadTime) {
            $nextLeadTime = $leadTimes[$index + 1] ?? 0;
            $dueAppointments = AppointmentRequest::withoutGlobalScope('hospital')
                ->where('hospital_id', $hospital->id)
                ->where('status', AppointmentRequest::STATUS_CONFIRMED)
                ->whereNotNull('slot_start_time')
                ->when(
                    $leadTime === $hoursBefore,
                    fn ($query) => $query->whereNull('reminder_sent_at'),
                )
                ->whereBetween('preferred_date', [
                    $now->startOfDay()->toDateTimeString(),
                    $now->addHours($leadTime)->endOfDay()->toDateTimeString(),
                ])
                ->orderBy('id')
                ->get()
                ->filter(function (AppointmentRequest $appointment) use ($now, $leadTime, $nextLeadTime): bool {
                    $appointmentAt = CarbonImmutable::parse(
                        $appointment->preferred_date->toDateString().' '.$appointment->slot_start_time,
                        config('app.timezone'),
                    );

                    return $appointmentAt->isAfter($now)
                        && $appointmentAt->subHours($leadTime)->lessThanOrEqualTo($now)
                        && $appointmentAt->subHours($nextLeadTime)->greaterThan($now);
                })
                ->values();

            if ($dueAppointments->isEmpty()) {
                continue;
            }

            $systemUser = $hospital->users()
                ->where(fn ($query) => $query->where('is_admin', true)->orWhere('role', 'hospital_admin'))
                ->orderBy('id')
                ->first();

            if (! $systemUser) {
                throw new RuntimeException('A hospital admin is required to schedule appointment reminders.');
            }

            $stage = $leadTime.'h';
            foreach ($dueAppointments as $appointment) {
                $dueAnnouncements->push(Announcement::query()->firstOrCreate(
                    [
                        'hospital_id' => $hospital->id,
                        'type' => 'reminder',
                        'reminder_appointment_id' => $appointment->id,
                        'reminder_stage' => $stage,
                    ],
                    [
                        'sent_by_user_id' => $systemUser->id,
                        'message' => $hospital->reminder_message_template ?: Hospital::DEFAULT_REMINDER_MESSAGE_TEMPLATE,
                        'audience_filter' => ['appointment_date' => $appointment->preferred_date->toDateString()],
                        'channel' => 'whatsapp',
                        'scheduled_for' => $now,
                        'status' => 'scheduled',
                    ],
                ));
            }
        }

        return $dueAnnouncements
            ->filter(fn (Announcement $announcement): bool => in_array($announcement->status, ['scheduled', 'queued'], true))
            ->values();
    }

    public function sendAnnouncement(Announcement $announcement): void
    {
        Cache::lock('announcement-send-'.$announcement->id, 120)->block(10, function () use ($announcement): void {
            $lockedAnnouncement = DB::transaction(function () use ($announcement): ?Announcement {
                $locked = Announcement::query()->lockForUpdate()->findOrFail($announcement->id);
                if ($locked->status === 'sent'
                    || ($locked->status === 'sending' && $locked->updated_at?->greaterThan(now()->subMinutes(10)))
                ) {
                    return null;
                }

                $locked->forceFill(['status' => 'sending'])->save();

                return $locked;
            });

            if (! $lockedAnnouncement) {
                return;
            }

            $hospital = Hospital::query()->findOrFail($lockedAnnouncement->hospital_id);
            $hadCurrentHospital = app()->bound('currentHospital');
            $previousHospital = $hadCurrentHospital ? app('currentHospital') : null;
            app()->instance('currentHospital', $hospital);
            $hasFailures = false;

            try {
                foreach ($this->buildRecipients($lockedAnnouncement) as $appointment) {
                    $recipient = AnnouncementRecipient::query()->firstOrCreate(
                        [
                            'announcement_id' => $lockedAnnouncement->id,
                            'appointment_request_id' => $appointment->id,
                        ],
                        [
                            'recipient_name' => $appointment->name,
                            'recipient_phone' => $appointment->phone,
                            'rendered_message' => $this->renderForAppointment($lockedAnnouncement, $appointment),
                            'delivery_status' => 'queued',
                        ],
                    );

                    if ($recipient->delivery_status === 'sent') {
                        continue;
                    }

                    try {
                        $delivery = $this->deliver(
                            $lockedAnnouncement,
                            $recipient->recipient_phone,
                            $recipient->rendered_message,
                            $appointment->id,
                        );
                        $recipient->forceFill([
                            'delivery_status' => $delivery->success ? 'sent' : 'failed',
                            'sent_at' => $delivery->success ? now() : null,
                            'provider_message_id' => $delivery->providerMessageId,
                        ])->save();
                        if ($delivery->success) {
                            $this->markPrimaryReminderSent($lockedAnnouncement, $appointment);
                        }
                        $hasFailures = $hasFailures || ! $delivery->success;
                    } catch (Throwable $exception) {
                        $recipient->forceFill(['delivery_status' => 'failed'])->save();
                        $hasFailures = true;
                        Log::error('Announcement recipient delivery failed.', [
                            'announcement_id' => $lockedAnnouncement->id,
                            'hospital_id' => $lockedAnnouncement->hospital_id,
                            'recipient_id' => $recipient->id,
                            'exception' => $exception,
                        ]);
                    }
                }
            } finally {
                if ($hadCurrentHospital) {
                    app()->instance('currentHospital', $previousHospital);
                } else {
                    app()->forgetInstance('currentHospital');
                }
            }

            $recipientCount = $lockedAnnouncement->recipients()->count();
            $lockedAnnouncement->forceFill([
                'recipients_count' => $recipientCount,
                'sent_at' => now(),
                'status' => $hasFailures || $recipientCount === 0 ? 'failed' : 'sent',
            ])->save();
        });
    }

    /**
     * @return array{processed: int, failed: int}
     */
    public function sendDueAnnouncements(): array
    {
        $result = ['processed' => 0, 'failed' => 0];
        Announcement::query()
            ->where(function ($query): void {
                $query->where(function ($scheduled): void {
                    $scheduled->where('status', 'scheduled')
                        ->whereNotNull('scheduled_for')
                        ->where('scheduled_for', '<=', now());
                })->orWhereIn('status', ['queued', 'sending']);
            })
            ->orderBy('id')
            ->chunkById(100, function ($announcements) use (&$result): void {
                foreach ($announcements as $announcement) {
                    $this->dispatchAnnouncement($announcement);
                    $announcement->refresh();
                    $result['processed']++;
                    $result['failed'] += $announcement->status === 'failed' ? 1 : 0;
                }
            });

        return $result;
    }

    public function sendRecipient(int $announcementId, int $appointmentRequestId, int $hospitalId): void
    {
        $hospital = Hospital::withoutGlobalScopes()->findOrFail($hospitalId);
        $hadCurrentHospital = app()->bound('currentHospital');
        $previousHospital = $hadCurrentHospital ? app('currentHospital') : null;
        app()->instance('currentHospital', $hospital);

        try {
            $announcement = Announcement::query()
                ->where('hospital_id', $hospitalId)
                ->findOrFail($announcementId);
            $appointment = AppointmentRequest::withoutGlobalScope('hospital')
                ->where('hospital_id', $hospitalId)
                ->findOrFail($appointmentRequestId);
            $recipient = DB::transaction(function () use (
                $announcementId,
                $appointmentRequestId,
            ): ?AnnouncementRecipient {
                $recipient = AnnouncementRecipient::query()
                    ->where('announcement_id', $announcementId)
                    ->where('appointment_request_id', $appointmentRequestId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($recipient->delivery_status === 'sent'
                    || ($recipient->delivery_status === 'sending'
                        && $recipient->updated_at?->greaterThan(now()->subMinutes(10)))
                ) {
                    return null;
                }

                $recipient->forceFill(['delivery_status' => 'sending'])->save();

                return $recipient;
            });

            if (! $recipient) {
                return;
            }

            if (in_array($appointment->status, [
                AppointmentRequest::STATUS_CANCELLED,
                AppointmentRequest::STATUS_EXPIRED,
            ], true)) {
                $recipient->forceFill(['delivery_status' => 'failed'])->save();
                $this->updateAnnouncementDeliveryStatus($announcement, $hospitalId);

                return;
            }

            try {
                $delivery = $this->deliver(
                    $announcement,
                    $recipient->recipient_phone,
                    $recipient->rendered_message,
                    $appointment->id,
                );
            } catch (Throwable $exception) {
                $recipient->forceFill(['delivery_status' => 'failed'])->save();
                $this->updateAnnouncementDeliveryStatus($announcement, $hospitalId);
                Log::error('Announcement recipient delivery threw an exception.', [
                    'announcement_id' => $announcementId,
                    'hospital_id' => $hospitalId,
                    'recipient_id' => $recipient->id,
                    'exception_class' => $exception::class,
                ]);

                throw $exception;
            }

            $recipient->forceFill([
                'delivery_status' => $delivery->success ? 'sent' : 'failed',
                'sent_at' => $delivery->success ? now() : null,
                'provider_message_id' => $delivery->providerMessageId,
            ])->save();
            if ($delivery->success) {
                $this->markPrimaryReminderSent($announcement, $appointment);
            }
            $this->updateAnnouncementDeliveryStatus($announcement, $hospitalId);
        } finally {
            if ($hadCurrentHospital) {
                app()->instance('currentHospital', $previousHospital);
            } else {
                app()->forgetInstance('currentHospital');
            }
        }
    }

    private function renderForAppointment(Announcement $announcement, AppointmentRequest $appointment): string
    {
        $date = $appointment->preferred_date?->format('d M Y') ?? 'Not provided';
        $time = filled($appointment->slot_start_time)
            ? CarbonImmutable::parse($appointment->slot_start_time)->format('g:i A')
            : 'Not provided';
        $appointmentTime = $announcement->type === 'reminder'
            ? trim($date.' at '.$time)
            : trim($date.' '.$time);

        return $announcement->renderFor(
            $appointment->name,
            $appointment->doctor?->name ?? 'the hospital team',
            $appointmentTime,
            [
                'booking_reference' => $appointment->booking_reference ?: 'Not available',
                'service_name' => $appointment->service?->name ?? $appointment->reason,
                'hospital_name' => $appointment->hospital?->name ?? '',
                'appointment_date' => $date,
            ],
        );
    }

    private function deliver(
        Announcement $announcement,
        string $phone,
        string $message,
        ?int $appointmentRequestId = null,
    ): SmsResult {
        $smsResult = null;
        if (in_array($announcement->channel, ['sms', 'both'], true)) {
            $smsResult = $this->sms->sendOrRecordUnavailable(
                $phone,
                $message,
                app()->isProduction() ? 'configured' : 'log',
                $appointmentRequestId,
            );
        }

        $whatsAppResult = null;
        if (in_array($announcement->channel, ['whatsapp', 'both'], true)) {
            if ($announcement->channel === 'both' && ! $this->whatsApp->isConfigured()) {
                Log::info('WhatsApp not configured; announcement was delivered via SMS only.', [
                    'announcement_id' => $announcement->id,
                    'hospital_id' => $announcement->hospital_id,
                ]);
                $whatsAppResult = ['success' => true];
            } else {
                try {
                    $whatsAppResult = $this->whatsApp->sendMessage($phone, $message);
                } catch (Throwable $exception) {
                    if ($announcement->channel !== 'whatsapp') {
                        throw $exception;
                    }

                    Log::warning('WhatsApp announcement delivery threw an exception; attempting SMS fallback.', [
                        'announcement_id' => $announcement->id,
                        'hospital_id' => $announcement->hospital_id,
                        'exception_class' => $exception::class,
                    ]);
                    $whatsAppResult = ['success' => false];
                }
            }
        }

        if ($announcement->channel === 'whatsapp' && ! ($whatsAppResult['success'] ?? false)) {
            $smsResult = $this->sms->sendOrRecordUnavailable(
                $phone,
                $message,
                app()->isProduction() ? 'configured' : 'log',
                $appointmentRequestId,
            );
            $whatsAppResult = ['success' => $smsResult->success];
        }

        $success = ($smsResult?->success ?? true)
            && ($whatsAppResult['success'] ?? true);

        return new SmsResult(
            $success,
            $success ? 'sent' : 'failed',
            message: $success ? 'Accepted for delivery.' : 'At least one selected channel failed.',
        );
    }

    private function updateAnnouncementDeliveryStatus(Announcement $announcement, int $hospitalId): void
    {
        $recipients = AnnouncementRecipient::query()
            ->where('announcement_id', $announcement->id);
        $recipientCount = (clone $recipients)->count();
        $hasOpenDeliveries = (clone $recipients)
            ->whereIn('delivery_status', ['queued', 'sending'])
            ->exists();
        $hasFailures = (clone $recipients)
            ->where('delivery_status', 'failed')
            ->exists();

        $status = $hasOpenDeliveries
            ? ((clone $recipients)->where('delivery_status', 'sending')->exists() ? 'sending' : 'queued')
            : ($recipientCount === 0 || $hasFailures ? 'failed' : 'sent');

        Announcement::query()
            ->where('hospital_id', $hospitalId)
            ->whereKey($announcement->id)
            ->update([
                'recipients_count' => $recipientCount,
                'sent_at' => $hasOpenDeliveries ? null : now(),
                'status' => $status,
                'updated_at' => now(),
            ]);
    }

    private function markPrimaryReminderSent(
        Announcement $announcement,
        AppointmentRequest $appointment,
    ): void {
        if ($announcement->type !== 'reminder') {
            return;
        }

        $hospital = Hospital::withoutGlobalScopes()->findOrFail($announcement->hospital_id);
        $primaryStage = min(168, max(1, (int) ($hospital->reminder_hours_before ?? 24))).'h';

        if ($announcement->reminder_stage === $primaryStage && $appointment->reminder_sent_at === null) {
            $appointment->forceFill(['reminder_sent_at' => now()])->saveQuietly();
        }
    }
}
