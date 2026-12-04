<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Hospital;
use App\Services\AdminDashboardService;
use App\Services\HospitalSettings;
use App\Services\NoShowService;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly AdminDashboardService $dashboard,
        private readonly NoShowService $noShowService,
        private readonly HospitalSettings $hospitalSettings,
    ) {}

    public function index(): View
    {
        $user = auth()->user();
        $hospital = hospital() ?? Hospital::query()->findOrFail((int) $user->hospital_id);
        $data = $this->dashboard->dashboardData($this->noShowService);

        if (! array_key_exists('language_breakdown', $data)) {
            $data['language_breakdown'] = $this->dashboard->getLanguageBreakdown($hospital);
        }

        $data['facility_onboarding_checklist'] = $user->isAdmin() && ! $user->isSuperAdmin()
            ? $this->facilityOnboardingChecklist($hospital)
            : [];

        return view('admin.dashboard', $data);
    }

    /**
     * @return array<int, array{key: string, title: string, description: string, url: string, complete: bool}>
     */
    private function facilityOnboardingChecklist(Hospital $hospital): array
    {
        return [
            [
                'key' => 'whatsapp',
                'title' => 'Step 1: Add your WhatsApp API Credentials',
                'description' => 'Required for the AI assistant to work.',
                'url' => route('admin.integration-settings.edit', ['tab' => 'whatsapp']),
                'complete' => $this->hasRequiredCredentials(
                    $hospital,
                    'whatsapp',
                    ['phone_number_id', 'access_token'],
                    [
                        'phone_number_id' => 'whatsapp_phone_number_id',
                        'access_token' => 'whatsapp_access_token',
                    ],
                ),
            ],
            [
                'key' => 'mpesa',
                'title' => 'Step 2: Add your M-Pesa Credentials',
                'description' => 'Required to collect payments through M-Pesa.',
                'url' => route('admin.integration-settings.edit', ['tab' => 'mpesa']),
                'complete' => $this->hasRequiredCredentials(
                    $hospital,
                    'mpesa',
                    ['shortcode', 'consumer_key', 'consumer_secret', 'passkey'],
                    [
                        'shortcode' => 'mpesa_shortcode',
                        'consumer_key' => 'mpesa_consumer_key',
                        'consumer_secret' => 'mpesa_consumer_secret',
                        'passkey' => 'mpesa_passkey',
                    ],
                ),
            ],
            [
                'key' => 'services',
                'title' => 'Step 3: Review your Services & Prices',
                'description' => 'Check the service names, prices, and appointment durations.',
                'url' => route('admin.services.index'),
                'complete' => filled(data_get($hospital->settings, 'facility_admin_onboarding.services_reviewed_at')),
            ],
            [
                'key' => 'doctors',
                'title' => 'Step 4: Invite your Doctors',
                'description' => 'Add active doctor accounts so patients can book them.',
                'url' => route('admin.doctors.index'),
                'complete' => $hospital->doctors()->where('is_active', true)->exists(),
            ],
        ];
    }

    /**
     * @param  list<string>  $requiredKeys
     * @param  array<string, string>  $legacyColumns
     */
    private function hasRequiredCredentials(
        Hospital $hospital,
        string $provider,
        array $requiredKeys,
        array $legacyColumns,
    ): bool {
        $stored = $this->hospitalSettings->for($hospital)->credentialForAdminForm($provider);
        if ($stored['unreadable']) {
            return false;
        }

        foreach ($requiredKeys as $key) {
            if (filled($stored['credentials'][$key] ?? null)) {
                continue;
            }

            $legacyColumn = $legacyColumns[$key] ?? null;
            if ($legacyColumn === null || blank($hospital->getRawOriginal($legacyColumn))) {
                return false;
            }
        }

        return true;
    }
}
