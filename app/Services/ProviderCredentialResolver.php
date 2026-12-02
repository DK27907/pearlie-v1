<?php

namespace App\Services;

use App\Exceptions\MissingProviderCredentialsException;
use App\Models\Hospital;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;

class ProviderCredentialResolver
{
    private readonly IntegrationCredentialValidator $credentialValidator;

    public function __construct(
        private readonly HospitalSettings $hospitalSettings,
        ?IntegrationCredentialValidator $credentialValidator = null,
    ) {
        $this->credentialValidator = $credentialValidator ?? new IntegrationCredentialValidator;
    }

    /**
     * @param  array<string, mixed>  $fallbackConfig
     * @param  array<string, string>  $legacyAttributeMap
     * @param  array<int, string>  $requiredCredentials
     * @return array<string, mixed>
     */
    public function resolve(
        Hospital $hospital,
        string $provider,
        array $fallbackConfig,
        array $legacyAttributeMap,
        array $requiredCredentials,
        bool $allowGlobalFallback = false,
    ): array {
        $isWhatsApp = mb_strtolower(str_replace('-', '', $provider)) === 'whatsapp';

        try {
            $tenantCredentials = $this->hospitalSettings
                ->for($hospital)
                ->credential(mb_strtolower(str_replace('-', '', $provider))) ?? [];

            if ($isWhatsApp) {
                $this->resolveWhatsAppAccessToken($hospital, $tenantCredentials, $legacyAttributeMap);
                $this->resolveWhatsAppPhoneNumberId($hospital, $tenantCredentials, $legacyAttributeMap);
            }

            foreach ($legacyAttributeMap as $key => $attribute) {
                if ($isWhatsApp && $key === 'access_token') {
                    continue;
                }

                if (! filled($tenantCredentials[$key] ?? null)
                    && filled($hospital->getAttribute($attribute))
                ) {
                    $tenantCredentials[$key] = $hospital->getAttribute($attribute);
                }
            }
        } catch (DecryptException $exception) {
            Log::error('Stored provider credentials could not be decrypted.', [
                'provider' => $provider,
                'hospital_slug' => $hospital->slug,
                'exception_type' => $exception::class,
            ]);

            throw MissingProviderCredentialsException::forHospital(
                $hospital,
                $provider,
                $requiredCredentials,
            );
        }

        $missingCredentials = array_values(array_filter(
            $requiredCredentials,
            fn (string $key): bool => blank($tenantCredentials[$key] ?? null),
        ));

        if ($missingCredentials !== []
            && ! $allowGlobalFallback
            && ! config('integrations.allow_global_fallback', false)
        ) {
            throw MissingProviderCredentialsException::forHospital(
                $hospital,
                $provider,
                $missingCredentials,
            );
        }

        $resolvedCredentials = array_replace($fallbackConfig, $tenantCredentials);
        $resolvedAccessToken = $resolvedCredentials['access_token'] ?? null;

        if ($isWhatsApp) {
            if (filled($resolvedAccessToken)
                && ! $this->isWellFormedWhatsAppAccessToken($resolvedAccessToken)
            ) {
                throw MissingProviderCredentialsException::malformedAccessToken(
                    $hospital,
                    $provider,
                    'global configuration',
                );
            }

            if (! filled($resolvedAccessToken)) {
                unset($resolvedCredentials['access_token']);
            }
        }

        return $resolvedCredentials;
    }

    public function isWellFormedWhatsAppAccessToken(mixed $accessToken): bool
    {
        return $this->credentialValidator->isWellFormedWhatsAppAccessToken($accessToken);
    }

    /**
     * @param  array<string, mixed>  $tenantCredentials
     * @param  array<string, string>  $legacyAttributeMap
     */
    private function resolveWhatsAppAccessToken(
        Hospital $hospital,
        array &$tenantCredentials,
        array $legacyAttributeMap,
    ): void {
        $legacyAttribute = $legacyAttributeMap['access_token'] ?? null;
        $legacyToken = $legacyAttribute === null
            ? null
            : $hospital->getAttribute($legacyAttribute);

        $integrationToken = $tenantCredentials['access_token'] ?? null;
        $hasIntegrationToken = filled($integrationToken);
        if ($hasIntegrationToken) {
            if ($this->isWellFormedWhatsAppAccessToken($integrationToken)) {
                return;
            }

            // TEMPORARY: fall back to a well-formed legacy token while Demo's integration value is a placeholder.
            if ($this->isWellFormedWhatsAppAccessToken($legacyToken)) {
                Log::warning('Using the legacy WhatsApp access token because the integration value is malformed.', [
                    'hospital_id' => $hospital->id,
                ]);
                $tenantCredentials['access_token'] = $legacyToken;

                return;
            }

            throw MissingProviderCredentialsException::malformedAccessToken(
                $hospital,
                'WhatsApp',
                'integration credentials',
            );
        }

        unset($tenantCredentials['access_token']);

        $hasLegacyToken = $legacyAttribute !== null && filled($legacyToken);

        if ($this->isWellFormedWhatsAppAccessToken($legacyToken)) {
            $tenantCredentials['access_token'] = $legacyToken;

            return;
        }

        if ($hasLegacyToken) {
            throw MissingProviderCredentialsException::malformedAccessToken(
                $hospital,
                'WhatsApp',
                'legacy hospital column',
            );
        }

        unset($tenantCredentials['access_token']);
    }

    /**
     * @param  array<string, mixed>  $tenantCredentials
     * @param  array<string, string>  $legacyAttributeMap
     */
    private function resolveWhatsAppPhoneNumberId(
        Hospital $hospital,
        array &$tenantCredentials,
        array $legacyAttributeMap,
    ): void {
        $integrationPhoneNumberId = $tenantCredentials['phone_number_id'] ?? null;
        if (is_string($integrationPhoneNumberId)
            && preg_match('/\A\d{5,20}\z/', $integrationPhoneNumberId) === 1
        ) {
            return;
        }

        $legacyAttribute = $legacyAttributeMap['phone_number_id'] ?? null;
        $legacyPhoneNumberId = $legacyAttribute === null
            ? null
            : $hospital->getAttribute($legacyAttribute);
        if (is_string($legacyPhoneNumberId)
            && preg_match('/\A\d{5,20}\z/', $legacyPhoneNumberId) === 1
        ) {
            if (filled($integrationPhoneNumberId)) {
                Log::warning('Using the legacy WhatsApp phone number ID because the integration value is malformed.', [
                    'hospital_id' => $hospital->id,
                ]);
            }

            $tenantCredentials['phone_number_id'] = $legacyPhoneNumberId;

            return;
        }

        unset($tenantCredentials['phone_number_id']);
    }
}
