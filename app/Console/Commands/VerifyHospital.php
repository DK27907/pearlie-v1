<?php

namespace App\Console\Commands;

use App\Models\Hospital;
use App\Services\IntegrationCredentialAudit;
use App\Services\IntegrationCredentialValidator;
use App\Services\WhatsAppWebhookSignature;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;

#[Signature('hospital:verify {slug}')]
#[Description('Verify tenant readiness for live integrations')]
class VerifyHospital extends Command
{
    public function handle(
        IntegrationCredentialAudit $audit,
        IntegrationCredentialValidator $validator,
        WhatsAppWebhookSignature $signature,
    ): int {
        $hospital = Hospital::withoutGlobalScopes()
            ->where('slug', $this->argument('slug'))
            ->first();
        if (! $hospital) {
            $this->error('Tenant resolution: FAIL (hospital slug not found).');

            return self::FAILURE;
        }

        $checks = [];
        $checks['tenant resolution'] = $hospital->is_active
            && $hospital->subscription_status !== 'suspended'
            && in_array($hospital->subscription_status, ['active', 'trial'], true)
            && ! ($hospital->subscription_status === 'trial' && $hospital->trial_ends_at?->isPast());

        $providerReport = $audit->reportFor($hospital);
        $sourcesAgree = true;
        $credentialsValid = true;
        foreach ($providerReport as $result) {
            $sourcesAgree = $sourcesAgree && $result['sources_agree'] !== false;
            $credentialsValid = $credentialsValid && $result['valid'];
        }
        $checks['credential sources agree'] = $sourcesAgree;
        $checks['credentials well-formed'] = $credentialsValid;

        try {
            $whatsapp = $audit->whatsappCredentials($hospital);
            $phoneNumberId = $whatsapp['phone_number_id'] ?? null;
            $appSecret = $whatsapp['app_secret'] ?? null;
            $accessToken = $whatsapp['access_token'] ?? null;
            $checks['WhatsApp phone_number_id set'] = is_string($phoneNumberId) && $phoneNumberId !== '';
            $checks['WhatsApp phone_number_id unique'] = $checks['WhatsApp phone_number_id set']
                && $audit->phoneNumberIdIsUnique($hospital, (string) $phoneNumberId);
            $checks['WhatsApp app_secret present'] = is_string($appSecret) && trim($appSecret) !== '';
            $checks['WhatsApp access_token well-formed'] = $validator->isWellFormedWhatsAppAccessToken($accessToken);

            $probePayload = '{"hospital_id":'.$hospital->id.',"probe":"signature-check"}';
            $probeSignature = is_string($appSecret) && $appSecret !== ''
                ? $signature->sign($probePayload, $appSecret)
                : '';
            $checks['WhatsApp webhook signature validation'] = is_string($appSecret)
                && $appSecret !== ''
                && $signature->matches($probePayload, $probeSignature, $appSecret);
        } catch (DecryptException) {
            $checks['WhatsApp phone_number_id set'] = false;
            $checks['WhatsApp phone_number_id unique'] = false;
            $checks['WhatsApp app_secret present'] = false;
            $checks['WhatsApp access_token well-formed'] = false;
            $checks['WhatsApp webhook signature validation'] = false;
        }

        foreach ($checks as $name => $passed) {
            $line = $name.': '.($passed ? 'PASS' : 'FAIL');
            if ($passed) {
                $this->line($line);
            } else {
                $this->error($line);
            }
        }

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }
}
