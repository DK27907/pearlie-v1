<?php

namespace App\Services;

use App\Models\Hospital;
use App\Models\HospitalIntegrationCredential;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;

class IntegrationCredentialAudit
{
    private const PROVIDERS = [
        HospitalIntegrationCredential::PROVIDER_WHATSAPP,
        HospitalIntegrationCredential::PROVIDER_MPESA,
        HospitalIntegrationCredential::PROVIDER_SMS,
        HospitalIntegrationCredential::PROVIDER_EMAIL,
        HospitalIntegrationCredential::PROVIDER_GROQ,
    ];

    /**
     * @var array<string, array<string, string>>
     */
    private const LEGACY_ATTRIBUTES = [
        'whatsapp' => [
            'phone_number_id' => 'whatsapp_phone_number_id',
            'access_token' => 'whatsapp_access_token',
            'verify_token' => 'whatsapp_verify_token',
            'app_secret' => 'whatsapp_app_secret',
        ],
        'mpesa' => [
            'shortcode' => 'mpesa_shortcode',
            'consumer_key' => 'mpesa_consumer_key',
            'consumer_secret' => 'mpesa_consumer_secret',
            'passkey' => 'mpesa_passkey',
        ],
    ];

    public function __construct(
        private readonly IntegrationCredentialValidator $validator,
    ) {}

    /**
     * @return array<string, array{
     *     integration_present: bool,
     *     legacy_present: bool,
     *     sources_agree: ?bool,
     *     valid: bool,
     *     unreadable: bool,
     *     errors: array<int, string>
     * }>
     */
    public function reportFor(Hospital $hospital): array
    {
        $settings = (new HospitalSettings)->for($hospital);
        $report = [];

        foreach (self::PROVIDERS as $provider) {
            $unreadable = false;
            try {
                $integration = $settings->credential($provider) ?? [];
                $legacy = $this->legacyCredentials($hospital, $provider);
            } catch (DecryptException $exception) {
                Log::warning('Integration credentials could not be decrypted during audit.', [
                    'hospital_id' => $hospital->id,
                    'provider' => $provider,
                    'exception_class' => $exception::class,
                ]);
                $integration = [];
                $legacy = [];
                $unreadable = true;
            }

            $integrationPresent = $this->hasPopulatedValue($integration);
            $legacyPresent = $this->hasPopulatedValue($legacy);
            $agreement = $this->sourceAgreement($provider, $integration, $legacy);
            $errors = array_keys($this->validator->errors($provider, $integration));
            $errors = array_merge($errors, array_keys($this->validator->errors($provider, $legacy)));
            if ($agreement === false) {
                $errors[] = 'sources differ';
            }
            if ($provider === HospitalIntegrationCredential::PROVIDER_WHATSAPP) {
                $phoneNumberId = $integration['phone_number_id'] ?? $hospital->whatsapp_phone_number_id;
                if (filled($phoneNumberId)
                    && (! is_string($phoneNumberId)
                        || ! $this->phoneNumberIdIsUnique($hospital, $phoneNumberId))
                ) {
                    $errors[] = 'phone_number_id is not unique';
                }
            }
            if ($unreadable) {
                $errors[] = 'unreadable';
            }

            $report[$provider] = [
                'integration_present' => $integrationPresent,
                'legacy_present' => $legacyPresent,
                'sources_agree' => $agreement,
                'valid' => $errors === [],
                'unreadable' => $unreadable,
                'errors' => array_values(array_unique($errors)),
            ];
        }

        return $report;
    }

    /**
     * @return array<string, mixed>
     */
    public function whatsappCredentials(Hospital $hospital): array
    {
        $legacy = $this->legacyCredentials($hospital, 'whatsapp');
        $integration = (new HospitalSettings)->for($hospital)->credential('whatsapp') ?? [];

        foreach ($integration as $key => $value) {
            if (filled($value)) {
                $legacy[$key] = $value;
            }
        }

        return $legacy;
    }

    public function phoneNumberIdIsUnique(Hospital $hospital, string $phoneNumberId): bool
    {
        $legacyDuplicateExists = Hospital::withoutGlobalScopes()
            ->where('whatsapp_phone_number_id', $phoneNumberId)
            ->whereKeyNot($hospital->getKey())
            ->exists();
        if ($legacyDuplicateExists) {
            return false;
        }

        $credentials = HospitalIntegrationCredential::withoutGlobalScopes()
            ->where('provider', HospitalIntegrationCredential::PROVIDER_WHATSAPP)
            ->where('hospital_id', '!=', $hospital->getKey())
            ->get();

        foreach ($credentials as $credential) {
            try {
                if ((string) data_get($credential->credentials, 'phone_number_id') === $phoneNumberId) {
                    return false;
                }
            } catch (DecryptException $exception) {
                Log::warning('Stored WhatsApp credentials could not be decrypted during phone ID uniqueness check.', [
                    'hospital_id' => $credential->hospital_id,
                    'exception_class' => $exception::class,
                ]);

                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $integration
     * @param  array<string, mixed>  $legacy
     */
    private function sourcesAgree(string $provider, array $integration, array $legacy): bool
    {
        foreach (array_keys(self::LEGACY_ATTRIBUTES[$provider] ?? []) as $key) {
            $integrationValue = $integration[$key] ?? null;
            $legacyValue = $legacy[$key] ?? null;

            if (blank($integrationValue) && blank($legacyValue)) {
                continue;
            }

            if (! is_scalar($integrationValue) || ! is_scalar($legacyValue)) {
                return false;
            }

            if (! hash_equals((string) $integrationValue, (string) $legacyValue)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $integration
     * @param  array<string, mixed>  $legacy
     */
    private function sourceAgreement(string $provider, array $integration, array $legacy): ?bool
    {
        $mappedKeys = array_keys(self::LEGACY_ATTRIBUTES[$provider] ?? []);
        if ($mappedKeys === []) {
            return null;
        }

        $integrationHasMappedValues = $this->hasPopulatedValue(array_intersect_key(
            $integration,
            array_flip($mappedKeys),
        ));
        $legacyHasValues = $this->hasPopulatedValue($legacy);

        if (! $integrationHasMappedValues && ! $legacyHasValues) {
            return null;
        }

        if (! $integrationHasMappedValues || ! $legacyHasValues) {
            return false;
        }

        return $this->sourcesAgree($provider, $integration, $legacy);
    }

    /**
     * @return array<string, mixed>
     */
    private function legacyCredentials(Hospital $hospital, string $provider): array
    {
        $credentials = [];
        foreach (self::LEGACY_ATTRIBUTES[$provider] ?? [] as $key => $attribute) {
            $credentials[$key] = $hospital->getAttribute($attribute);
        }

        return $credentials;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function hasPopulatedValue(array $credentials): bool
    {
        foreach ($credentials as $value) {
            if (filled($value)) {
                return true;
            }
        }

        return false;
    }
}
