<?php

namespace App\Services;

use App\Models\Hospital;
use App\Models\HospitalIntegrationCredential;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class HospitalSettings
{
    private const COLUMN_MAP = [
        'deposit_amount' => 'deposit_amount',
        'slot_duration' => 'slot_duration_minutes',
        'slot_duration_minutes' => 'slot_duration_minutes',
        'auto_confirm_paid_appointments' => 'auto_confirm_paid_appointments',
        'business_hours' => 'business_hours',
        'notification_preferences' => 'notification_preferences',
    ];

    private const PROVIDERS = [
        HospitalIntegrationCredential::PROVIDER_MPESA,
        HospitalIntegrationCredential::PROVIDER_WHATSAPP,
        HospitalIntegrationCredential::PROVIDER_SMS,
        HospitalIntegrationCredential::PROVIDER_EMAIL,
        HospitalIntegrationCredential::PROVIDER_GROQ,
    ];

    /**
     * @var array<string, array<string, string>>
     */
    private const LEGACY_CREDENTIAL_MAP = [
        HospitalIntegrationCredential::PROVIDER_WHATSAPP => [
            'phone_number_id' => 'whatsapp_phone_number_id',
            'access_token' => 'whatsapp_access_token',
            'verify_token' => 'whatsapp_verify_token',
            'app_secret' => 'whatsapp_app_secret',
            'api_version' => 'whatsapp_api_version',
        ],
        HospitalIntegrationCredential::PROVIDER_MPESA => [
            'shortcode' => 'mpesa_shortcode',
            'consumer_key' => 'mpesa_consumer_key',
            'consumer_secret' => 'mpesa_consumer_secret',
            'passkey' => 'mpesa_passkey',
        ],
    ];

    private ?Hospital $hospital = null;

    private readonly IntegrationCredentialValidator $credentialValidator;

    public function __construct(?IntegrationCredentialValidator $credentialValidator = null)
    {
        $this->credentialValidator = $credentialValidator ?? new IntegrationCredentialValidator;
    }

    public static function current(): static
    {
        $hospital = hospital();
        if (! $hospital) {
            throw new RuntimeException('No hospital bound to the current request.');
        }

        return (new static)->for($hospital);
    }

    public static function currentOrNull(): ?static
    {
        $hospital = hospital();

        return $hospital ? (new static)->for($hospital) : null;
    }

    public function for(Hospital $hospital): static
    {
        $this->hospital = $hospital;

        return $this;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $hospital = $this->freshHospital();

        if ($key === 'auto_confirm_paid_appointments') {
            return $hospital->shouldAutoConfirmPaidAppointments();
        }

        if (isset(self::COLUMN_MAP[$key])) {
            $value = $hospital->getAttribute(self::COLUMN_MAP[$key]);
            if ($value !== null) {
                return $value;
            }
        }

        foreach (['notification_preferences', 'business_hours'] as $jsonColumn) {
            if ($key === $jsonColumn) {
                $value = $hospital->getAttribute($jsonColumn);
            } elseif (str_starts_with($key, $jsonColumn.'.')) {
                $value = data_get($hospital->getAttribute($jsonColumn), substr($key, strlen($jsonColumn) + 1));
            } else {
                continue;
            }

            if ($value !== null) {
                return $value;
            }
        }

        $value = config('pearlie.'.$key);
        if ($value !== null) {
            return $value;
        }

        $value = config('mpesa.'.$key);

        return $value ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->boundHospital();

        if (! isset(self::COLUMN_MAP[$key])) {
            throw new InvalidArgumentException("The [{$key}] setting cannot be stored as a hospital column.");
        }

        $hospital = $this->freshHospital();
        $attributes = [
            self::COLUMN_MAP[$key] => $value,
        ];
        if ($key === 'auto_confirm_paid_appointments') {
            $settings = $hospital->settings ?? [];
            $settings[$key] = $value;
            $attributes['settings'] = $settings;
        }

        $hospital->update($attributes);
    }

    public function has(string $key): bool
    {
        $missing = new \stdClass;

        return $this->get($key, $missing) !== $missing;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function credential(string $provider): ?array
    {
        $credential = $this->credentialRelation()
            ->where('provider', $provider)
            ->first();

        return $credential?->credentials;
    }

    /**
     * @return array{credentials: array<string, mixed>, unreadable: bool}
     */
    public function credentialForAdminForm(string $provider): array
    {
        try {
            return [
                'credentials' => $this->credential($provider) ?? [],
                'unreadable' => false,
            ];
        } catch (DecryptException $exception) {
            Log::warning('Hospital integration credentials could not be decrypted.', [
                'hospital_id' => $this->boundHospital()->id,
                'provider' => $provider,
                'exception' => $exception->getMessage(),
            ]);

            return [
                'credentials' => [],
                'unreadable' => true,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function setCredential(string $provider, array $credentials): void
    {
        $this->boundHospital();

        if (! in_array($provider, self::PROVIDERS, true)) {
            throw new InvalidArgumentException("The [{$provider}] integration provider is not supported.");
        }

        $this->credentialValidator->validate($provider, $credentials);

        if ($provider === HospitalIntegrationCredential::PROVIDER_WHATSAPP
            && filled($credentials['phone_number_id'] ?? null)
            && ! app(IntegrationCredentialAudit::class)->phoneNumberIdIsUnique(
                $this->boundHospital(),
                (string) $credentials['phone_number_id'],
            )
        ) {
            throw ValidationException::withMessages([
                'phone_number_id' => 'This WhatsApp phone number ID is already assigned to another hospital.',
            ]);
        }

        try {
            DB::transaction(function () use ($provider, $credentials): void {
                Model::withoutEvents(function () use ($provider, $credentials): void {
                    $this->credentialRelation()->updateOrCreate(
                        ['provider' => $provider],
                        [
                            'credentials' => $credentials,
                            'is_active' => true,
                        ],
                    );
                });
                $this->syncLegacyCredentials($provider, $credentials);
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($provider !== HospitalIntegrationCredential::PROVIDER_WHATSAPP
                || ! array_key_exists('phone_number_id', $credentials)
            ) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'phone_number_id' => 'This WhatsApp phone number ID is already assigned to another hospital.',
            ]);
        } catch (DecryptException $exception) {
            Log::warning('Replacing unreadable hospital integration credentials.', [
                'hospital_id' => $this->boundHospital()->id,
                'provider' => $provider,
                'exception' => $exception->getMessage(),
            ]);

            DB::transaction(function () use ($provider, $credentials): void {
                $relation = $this->credentialRelation();
                $relation->where('provider', $provider)->delete();

                Model::withoutEvents(function () use ($relation, $provider, $credentials): void {
                    $relation->create([
                        'provider' => $provider,
                        'credentials' => $credentials,
                        'is_active' => true,
                    ]);
                });
                $this->syncLegacyCredentials($provider, $credentials);
            });
        }
    }

    /**
     * Merge legacy-form updates into the canonical integration credential record.
     *
     * @param  array<string, mixed>  $updates
     */
    public function mergeAndSetCredential(string $provider, array $updates): void
    {
        $existing = $this->credentialForAdminForm($provider)['credentials'];
        foreach (self::LEGACY_CREDENTIAL_MAP[$provider] ?? [] as $key => $attribute) {
            $legacyValue = $this->boundHospital()->getAttribute($attribute);
            if (! filled($existing[$key] ?? null) && filled($legacyValue)) {
                $existing[$key] = $legacyValue;
            }
        }

        foreach ($updates as $key => $value) {
            if ($value === null || $value === '') {
                unset($updates[$key]);
            }
        }

        if ($provider === HospitalIntegrationCredential::PROVIDER_WHATSAPP) {
            $legacyToken = $this->boundHospital()->whatsapp_access_token;
            if (! $this->credentialValidator->isWellFormedWhatsAppAccessToken($existing['access_token'] ?? null)
                && $this->credentialValidator->isWellFormedWhatsAppAccessToken($legacyToken)
            ) {
                $existing['access_token'] = $legacyToken;
            }
        }

        $this->setCredential($provider, $updates + $existing);
    }

    public function deleteCredential(string $provider): void
    {
        $this->boundHospital();

        DB::transaction(function () use ($provider): void {
            $this->credentialRelation()
                ->where('provider', $provider)
                ->delete();

            $legacyAttributes = [];
            foreach (self::LEGACY_CREDENTIAL_MAP[$provider] ?? [] as $key => $attribute) {
                if ($provider === HospitalIntegrationCredential::PROVIDER_WHATSAPP && $key === 'api_version') {
                    continue;
                }

                $legacyAttributes[$attribute] = null;
            }
            if ($legacyAttributes !== []) {
                $this->boundHospital()->forceFill($legacyAttributes)->save();
            }
        });
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function syncLegacyCredentials(string $provider, array $credentials): void
    {
        $legacyAttributes = [];
        foreach (self::LEGACY_CREDENTIAL_MAP[$provider] ?? [] as $key => $attribute) {
            if ($provider === HospitalIntegrationCredential::PROVIDER_WHATSAPP
                && $key === 'api_version'
                && ! array_key_exists($key, $credentials)
            ) {
                continue;
            }

            $legacyAttributes[$attribute] = $credentials[$key] ?? null;
        }

        if ($legacyAttributes !== []) {
            $this->boundHospital()->forceFill($legacyAttributes)->save();
        }
    }

    private function credentialRelation(): HasMany
    {
        // This relation is anchored to the Hospital instance already bound by for().
        return $this->boundHospital()
            ->integrationCredentials()
            ->withoutGlobalScope('hospital');
    }

    private function freshHospital(): Hospital
    {
        $hospital = $this->boundHospital();

        return Hospital::query()->findOrFail($hospital->getKey());
    }

    private function boundHospital(): Hospital
    {
        if (! $this->hospital) {
            throw new RuntimeException('No hospital bound. Call for() first.');
        }

        return $this->hospital;
    }
}
