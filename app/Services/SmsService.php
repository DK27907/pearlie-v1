<?php

namespace App\Services;

use App\Exceptions\MissingProviderCredentialsException;
use Illuminate\Support\Facades\Log;

class SmsService
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function send(
        string $phone,
        string $message,
        string $provider = 'log',
        ?int $appointmentRequestId = null,
    ): SmsResult {
        if ($provider === 'log' && ! app()->isProduction()) {
            Log::info('SMS reminder or announcement logged for local delivery.', [
                'phone' => $phone,
                'message' => $message,
            ]);

            return new SmsResult(true, 'sent', message: 'Logged locally.');
        }

        $sent = $this->notifications->sendSms($phone, $message, $appointmentRequestId);

        return new SmsResult(
            $sent,
            $sent ? 'sent' : 'failed',
            message: $sent ? 'SMS accepted by the configured provider.' : 'SMS provider is not configured or rejected delivery.',
        );
    }

    public function isConfigured(): bool
    {
        return $this->notifications->smsIsConfigured();
    }

    public function sendOrRecordUnavailable(
        string $phone,
        string $message,
        string $provider = 'configured',
        ?int $appointmentRequestId = null,
    ): SmsResult {
        try {
            return $this->send($phone, $message, $provider, $appointmentRequestId);
        } catch (MissingProviderCredentialsException $exception) {
            $this->notifications->recordUnavailableDelivery(
                'sms',
                mb_strtolower($exception->provider),
                $appointmentRequestId,
            );

            return new SmsResult(
                false,
                'not_configured',
                message: 'SMS provider credentials are not configured.',
            );
        }
    }
}
