<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\AuthorizesHospitalSettings;
use App\Services\HospitalSettings;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMpesaSettingsRequest extends FormRequest
{
    use AuthorizesHospitalSettings;

    public function authorize(): bool
    {
        return $this->canManageHospitalSettings();
    }

    public function rules(): array
    {
        $stored = app(HospitalSettings::class)->for(hospital())->credentialForAdminForm('mpesa')['credentials'];
        $secretRules = static fn (string $key, array $rules): array => filled($stored[$key] ?? null)
            ? ['sometimes', 'nullable', ...$rules]
            : ['required', ...$rules];

        return [
            'consumer_key' => $secretRules('consumer_key', ['string', 'min:8', 'max:255', 'not_regex:/\s/']),
            'consumer_secret' => $secretRules('consumer_secret', ['string', 'min:8', 'max:255', 'not_regex:/\s/']),
            'shortcode' => ['required', 'string', 'regex:/\A\d{5,10}\z/'],
            'passkey' => $secretRules('passkey', ['string', 'min:16', 'max:255', 'not_regex:/\s/']),
            'environment' => ['required', 'in:sandbox,production'],
            'callback_url' => ['required', 'url', 'max:255'],
        ];
    }
}
