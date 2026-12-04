<?php

namespace App\Jobs;

use App\Models\Hospital;
use App\Services\BookingChatService;
use App\Services\WhatsAppService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class ProcessWhatsAppInboundMessage implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 50;

    public int $uniqueFor = 86400;

    public array $backoff = [1, 5, 10];

    public function __construct(
        public readonly int $hospitalId,
        public readonly string $from,
        public readonly string $message,
        public readonly ?string $providerMessageId,
        public readonly ?string $receivedAt,
        public readonly ?float $webhookReceivedAt = null,
        public readonly ?string $messageType = null,
        public readonly ?float $dispatchStartedAt = null,
    ) {}

    public function uniqueId(): string
    {
        return $this->providerMessageId
            ? $this->hospitalId.':'.$this->providerMessageId
            : hash('sha256', implode(':', [
                $this->hospitalId,
                $this->from,
                $this->message,
                $this->receivedAt ?? '',
            ]));
    }

    public function handle(BookingChatService $booking, WhatsAppService $whatsApp): void
    {
        $jobStartedAt = microtime(true);
        $chatStartedAt = null;
        $chatCompletedAt = null;
        $graphStartedAt = null;
        $graphCompletedAt = null;
        $deliverySucceeded = null;

        $hospital = Hospital::withoutGlobalScopes()->find($this->hospitalId);
        if (! $hospital) {
            throw new RuntimeException('The WhatsApp message hospital no longer exists.');
        }

        $hadCurrentHospital = app()->bound('currentHospital');
        $previousHospital = $hadCurrentHospital ? app('currentHospital') : null;
        app()->instance('currentHospital', $hospital);

        try {
            $chatStartedAt = microtime(true);
            $response = $booking->handle($this->from, $this->message, 'whatsapp');
            $chatCompletedAt = microtime(true);

            if (! $response->confirmationNotificationQueued) {
                $graphStartedAt = microtime(true);
                try {
                    $delivery = match (true) {
                        $response->quickReplies === [] => $whatsApp->sendMessage($this->from, $response->message),
                        $response->interactiveType === 'buttons' => $whatsApp->sendInteractiveButtons(
                            $this->from,
                            $response->message,
                            $response->quickReplies,
                        ),
                        default => $whatsApp->sendInteractiveList(
                            $this->from,
                            $response->message,
                            $response->quickReplies,
                        ),
                    };
                    $deliverySucceeded = (bool) ($delivery['success'] ?? false);

                    if (! $delivery['success']) {
                        Log::warning('WhatsApp chat response was not accepted for delivery.', [
                            'hospital_id' => $this->hospitalId,
                            'provider_message_id' => $this->providerMessageId,
                        ]);
                    }
                } catch (Throwable $exception) {
                    $deliverySucceeded = false;
                    Log::error('Unable to send a WhatsApp chat response.', [
                        'hospital_id' => $this->hospitalId,
                        'provider_message_id' => $this->providerMessageId,
                        'exception_class' => $exception::class,
                    ]);
                } finally {
                    $graphCompletedAt = microtime(true);
                }
            }

            if ($this->providerMessageId !== null) {
                try {
                    $whatsApp->markAsRead($this->providerMessageId, showTypingIndicator: false);
                } catch (Throwable $exception) {
                    Log::warning('Unable to mark the WhatsApp message as read.', [
                        'hospital_id' => $this->hospitalId,
                        'provider_message_id' => $this->providerMessageId,
                        'exception_class' => $exception::class,
                    ]);
                }
            }
        } finally {
            $jobCompletedAt = microtime(true);
            if ($hadCurrentHospital) {
                app()->instance('currentHospital', $previousHospital);
            } else {
                app()->forgetInstance('currentHospital');
            }

            Log::info('WhatsApp round-trip timing.', [
                'hospital_id' => $this->hospitalId,
                'message_type' => $this->messageType ?? 'unknown',
                'provider_message_id' => $this->providerMessageId,
                'queue_wait_ms' => $this->dispatchStartedAt === null
                    ? null
                    : round(($jobStartedAt - $this->dispatchStartedAt) * 1000, 2),
                'webhook_to_job_start_ms' => $this->webhookReceivedAt === null
                    ? null
                    : round(($jobStartedAt - $this->webhookReceivedAt) * 1000, 2),
                'chat_service_ms' => $chatStartedAt === null || $chatCompletedAt === null
                    ? null
                    : round(($chatCompletedAt - $chatStartedAt) * 1000, 2),
                'outbound_graph_ms' => $graphStartedAt === null || $graphCompletedAt === null
                    ? null
                    : round(($graphCompletedAt - $graphStartedAt) * 1000, 2),
                'webhook_to_graph_ms' => $this->webhookReceivedAt === null || $graphCompletedAt === null
                    ? null
                    : round(($graphCompletedAt - $this->webhookReceivedAt) * 1000, 2),
                'job_total_ms' => round(($jobCompletedAt - $jobStartedAt) * 1000, 2),
                'delivery_succeeded' => $deliverySucceeded,
            ]);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('WhatsApp inbound message exhausted its processing retries.', [
            'hospital_id' => $this->hospitalId,
            'provider_message_id' => $this->providerMessageId,
            'exception_class' => $exception::class,
        ]);
    }
}
