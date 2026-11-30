<?php

namespace App\Services;

class WhatsAppWebhookSignature
{
    public function sign(string $payload, string $appSecret): string
    {
        return 'sha256='.hash_hmac('sha256', $payload, $appSecret);
    }

    public function matches(string $payload, string $signature, string $appSecret): bool
    {
        return $signature !== ''
            && hash_equals($this->sign($payload, $appSecret), $signature);
    }
}
