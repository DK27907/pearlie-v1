<?php

namespace App\Console\Commands;

use App\Models\Hospital;
use App\Models\HospitalIntegrationCredential;
use App\Services\HospitalSettings;
use App\Services\ProviderCredentialResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\StreamableInputInterface;

#[Signature('whatsapp:sync-demo-token')]
#[Description('Synchronize the Demo Hospital WhatsApp token from a one-shot environment variable or stdin')]
class SyncDemoWhatsAppToken extends Command
{
    private const ACCESS_TOKEN_ENV = 'WHATSAPP_DEMO_ACCESS_TOKEN_ONESHOT';

    public function handle(
        HospitalSettings $hospitalSettings,
        ProviderCredentialResolver $credentialResolver,
    ): int {
        $accessToken = getenv(self::ACCESS_TOKEN_ENV);

        try {
            if ($accessToken === false) {
                $accessToken = $this->readAccessTokenFromStdin();
            }

            if (! $credentialResolver->isWellFormedWhatsAppAccessToken($accessToken)) {
                $this->error('The supplied WhatsApp access token is malformed; no credentials were changed.');

                return self::FAILURE;
            }

            $hospital = Hospital::withoutGlobalScopes()
                ->where('slug', 'demo')
                ->first();

            if (! $hospital) {
                $this->error('Demo Hospital was not found; no credentials were changed.');

                return self::FAILURE;
            }

            $settings = $hospitalSettings->for($hospital);
            $credentials = $settings->credential(HospitalIntegrationCredential::PROVIDER_WHATSAPP) ?? [];
            $credentials['access_token'] = $accessToken;
            $settings->setCredential(HospitalIntegrationCredential::PROVIDER_WHATSAPP, $credentials);

            $this->info('Demo Hospital WhatsApp credentials were synchronized.');

            return self::SUCCESS;
        } finally {
            putenv(self::ACCESS_TOKEN_ENV);
            unset($_ENV[self::ACCESS_TOKEN_ENV], $_SERVER[self::ACCESS_TOKEN_ENV]);
        }
    }

    private function readAccessTokenFromStdin(): ?string
    {
        $stream = $this->input instanceof StreamableInputInterface
            ? $this->input->getStream()
            : null;
        $shouldCloseStream = ! is_resource($stream);

        if ($shouldCloseStream) {
            $stream = fopen('php://stdin', 'r');
            if ($stream === false) {
                return null;
            }
        }

        try {
            $accessToken = fgets($stream);

            return $accessToken === false ? null : rtrim($accessToken);
        } finally {
            if ($shouldCloseStream) {
                fclose($stream);
            }
        }
    }
}
