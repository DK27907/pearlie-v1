<?php

namespace App\Services;

use App\Mail\HospitalAdminWelcomeMail;
use App\Models\Hospital;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class HospitalManagementService
{
    private const DEFAULT_SERVICES = [
        [
            'name' => 'General Consultation',
            'description' => 'Consultation with a general practitioner.',
            'price' => 1500,
            'category' => 'General',
            'requires_specialty' => 'General Practitioner',
        ],
        [
            'name' => 'Dental Checkup & Cleaning',
            'description' => 'Dental examination and professional cleaning.',
            'price' => 2500,
            'category' => 'Dental',
            'requires_specialty' => 'Dentist',
        ],
    ];

    public function __construct(private readonly HospitalInvitationService $invitations) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{hospital: Hospital, invitation_sent: bool}
     */
    public function create(array $attributes, int $inviterId): array
    {
        $adminEmail = (string) $attributes['admin_email'];

        [$hospital, $invite] = DB::transaction(function () use ($attributes, $adminEmail, $inviterId): array {
            $trialDays = (int) ($attributes['trial_days'] ?? 14);
            unset($attributes['trial_days'], $attributes['admin_email']);
            $attributes['subscription_plan'] ??= 'professional';

            $hospital = Hospital::query()->create([
                ...$attributes,
                'subscription_status' => 'trial',
                'trial_ends_at' => now()->addDays($trialDays),
                'is_active' => true,
            ]);
            $this->syncProviderCredentials($hospital, $attributes);

            $hadCurrentHospital = app()->bound('currentHospital');
            $previousHospital = $hadCurrentHospital ? hospital() : null;
            app()->instance('currentHospital', $hospital);

            try {
                $invite = $this->invitations->create($hospital, $adminEmail, $inviterId);
            } finally {
                if ($hadCurrentHospital) {
                    app()->instance('currentHospital', $previousHospital);
                } else {
                    app()->forgetInstance('currentHospital');
                }
            }

            return [$hospital, $invite];
        });

        try {
            $this->invitations->deliver($hospital, $invite);
        } catch (TransportExceptionInterface) {
            return ['hospital' => $hospital, 'invitation_sent' => false];
        }

        return ['hospital' => $hospital, 'invitation_sent' => true];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createWithAdmin(array $attributes): Hospital
    {
        return DB::transaction(function () use ($attributes): Hospital {
            $trialDays = (int) ($attributes['trial_days'] ?? 14);
            $adminName = (string) $attributes['admin_name'];
            $adminEmail = (string) $attributes['admin_email'];
            $adminPassword = (string) $attributes['admin_password'];
            unset(
                $attributes['trial_days'],
                $attributes['admin_name'],
                $attributes['admin_email'],
                $attributes['admin_password'],
                $attributes['admin_password_confirmation'],
            );
            $attributes['subscription_plan'] ??= 'professional';

            $hospital = Hospital::query()->create([
                ...$attributes,
                'subscription_status' => 'trial',
                'trial_ends_at' => now()->addDays($trialDays),
                'is_active' => true,
            ]);
            $this->syncProviderCredentials($hospital, $attributes);

            $hadCurrentHospital = app()->bound('currentHospital');
            $previousHospital = $hadCurrentHospital ? hospital() : null;
            app()->instance('currentHospital', $hospital);

            try {
                $admin = User::query()->create([
                    'name' => $adminName,
                    'email' => $adminEmail,
                    'password' => Hash::make($adminPassword),
                    'hospital_id' => $hospital->id,
                    'role' => 'hospital_admin',
                    'is_admin' => true,
                    'is_doctor' => false,
                    'is_super_admin' => false,
                    'is_active' => true,
                    'email_verified_at' => now(),
                    'must_change_password' => true,
                ]);
                $admin->syncRolesFromFlags();

                foreach (self::DEFAULT_SERVICES as $service) {
                    $hospital->services()->create([
                        ...$service,
                        'duration_minutes' => $hospital->slot_duration_minutes,
                        'is_active' => true,
                    ]);
                }

                Mail::to($admin->email)->queue(
                    (new HospitalAdminWelcomeMail($hospital, $admin, $adminPassword))->afterCommit(),
                );
            } finally {
                if ($hadCurrentHospital) {
                    app()->instance('currentHospital', $previousHospital);
                } else {
                    app()->forgetInstance('currentHospital');
                }
            }

            return $hospital;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function syncProviderCredentials(Hospital $hospital, array $attributes): void
    {
        $settings = (new HospitalSettings)->for($hospital);
        $credentialMaps = [
            'whatsapp' => [
                'phone_number_id' => 'whatsapp_phone_number_id',
                'access_token' => 'whatsapp_access_token',
                'verify_token' => 'whatsapp_verify_token',
                'app_secret' => 'whatsapp_app_secret',
                'api_version' => 'whatsapp_api_version',
            ],
            'mpesa' => [
                'shortcode' => 'mpesa_shortcode',
                'consumer_key' => 'mpesa_consumer_key',
                'consumer_secret' => 'mpesa_consumer_secret',
                'passkey' => 'mpesa_passkey',
            ],
        ];

        foreach ($credentialMaps as $provider => $attributeMap) {
            $updates = [];
            foreach ($attributeMap as $key => $attribute) {
                if (array_key_exists($attribute, $attributes)) {
                    $updates[$key] = $attributes[$attribute];
                }
            }

            if (collect($updates)->contains(fn (mixed $value): bool => filled($value))) {
                $settings->mergeAndSetCredential($provider, $updates);
            }
        }
    }
}
