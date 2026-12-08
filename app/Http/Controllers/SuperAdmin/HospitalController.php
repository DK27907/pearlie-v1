<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Hospital;
use App\Services\HospitalInvitationService;
use App\Services\HospitalManagementService;
use App\Services\HospitalSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class HospitalController extends Controller
{
    public function index(Request $request): View
    {
        // Bypass only the request scope; each relationship retains its hospital_id constraint.
        $hospitals = Hospital::query()
            ->withCount([
                'users' => fn ($query) => $query->withoutGlobalScope('hospital'),
                'appointments' => fn ($query) => $query->withoutGlobalScope('hospital'),
            ])
            ->when($request->filled('search'), function ($query) use ($request): void {
                $search = $request->string('search')->trim()->toString();
                $query->where(fn ($query) => $query
                    ->where('name', 'like', '%'.$search.'%')
                    ->orWhere('slug', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%'));
            })
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return view('superadmin.hospitals.index', compact('hospitals'));
    }

    public function create(): View
    {
        return view('superadmin.hospitals.form', ['hospital' => new Hospital]);
    }

    public function store(Request $request, HospitalManagementService $hospitals): RedirectResponse
    {
        $slug = $request->input('slug');
        if (is_string($slug)) {
            $request->merge(['slug' => Str::slug($slug)]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:80', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::notIn(['admin', 'api', 'login', 'superadmin']), 'unique:hospitals,slug'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'emergency_phone' => ['nullable', 'string', 'max:40'],
            'website' => ['nullable', 'url', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'county' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:2000'],
            'whatsapp_number' => ['nullable', 'string', 'max:40'],
            'whatsapp_phone_number_id' => ['nullable', 'string', 'regex:/\A\d{5,20}\z/', 'unique:hospitals,whatsapp_phone_number_id'],
            'whatsapp_access_token' => ['nullable', 'string', 'max:1000', 'regex:/\AEAA\S{47,}\z/'],
            'whatsapp_app_secret' => ['nullable', 'string', 'min:16', 'max:500', 'not_regex:/\s/'],
            'whatsapp_verify_token' => ['nullable', 'string', 'max:500'],
            'whatsapp_api_version' => ['nullable', 'regex:/^v[0-9]+\\.[0-9]+$/'],
            'mpesa_shortcode' => ['nullable', 'string', 'regex:/\A\d{5,10}\z/'],
            'mpesa_consumer_key' => ['nullable', 'string', 'min:8', 'max:255', 'not_regex:/\s/'],
            'mpesa_consumer_secret' => ['nullable', 'string', 'min:8', 'max:255', 'not_regex:/\s/'],
            'mpesa_passkey' => ['nullable', 'string', 'min:16', 'max:500', 'not_regex:/\s/'],
            'deposit_amount' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'slot_duration_minutes' => ['required', 'integer', 'min:5', 'max:240'],
            'no_show_grace_minutes' => ['required', 'integer', 'min:0', 'max:240'],
            'hours_emergency' => ['required', 'string', 'max:100'],
            'hours_outpatient' => ['required', 'string', 'max:100'],
            'default_language' => ['required', 'in:en,sw'],
            'supported_languages' => ['required', 'array', 'min:1'],
            'supported_languages.*' => ['required', 'in:en,sw'],
            'primary_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'secondary_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'subscription_plan' => ['required', Rule::in(['starter', 'professional', 'enterprise'])],
            'trial_days' => ['nullable', 'integer', 'min:0', 'max:90'],
            'admin_name' => ['required', 'string', 'max:255'],
            'admin_email' => ['required', 'email', 'max:255', 'unique:users,email'],
        ]);

        $this->removeBlankSecrets($data);
        $temporaryPassword = Str::random(32);
        $data['admin_password'] = $temporaryPassword;
        $hospital = $hospitals->createWithAdmin($data);

        return redirect()->route('superadmin.hospitals.show', $hospital)
            ->with(
                'status',
                'Hospital created. Patient chat: '.route('tenant.chat.page', ['slug' => $hospital->slug])
                    .'. Admin can log in at '.route('tenant.login', ['hospital' => $hospital->slug])
                    ." with {$data['admin_email']}. Welcome email queued to {$data['admin_email']}.",
            )
            ->with('hospital_handoff', [
                'hospital_id' => $hospital->id,
                'admin_email' => $data['admin_email'],
                'patient_chat_url' => route('tenant.chat.page', ['slug' => $hospital->slug]),
                'admin_login_url' => route('tenant.login', ['hospital' => $hospital->slug]),
                'temporary_password' => Crypt::encryptString($temporaryPassword),
            ]);
    }

    public function show(Hospital $hospital): Response
    {
        // Bypass only the request scope; each relationship retains its hospital_id constraint.
        $hospital->loadCount([
            'users' => fn ($query) => $query->withoutGlobalScope('hospital'),
            'doctors' => fn ($query) => $query->withoutGlobalScope('hospital'),
            'appointments' => fn ($query) => $query->withoutGlobalScope('hospital'),
            'escalations' => fn ($query) => $query->withoutGlobalScope('hospital'),
        ]);
        $invoices = $hospital->invoices()->latest('created_at')->get();

        $handoff = session()->pull('hospital_handoff');
        if (
            ! is_array($handoff)
            || (int) ($handoff['hospital_id'] ?? 0) !== (int) $hospital->id
            || ! is_string($handoff['admin_email'] ?? null)
            || ! is_string($handoff['patient_chat_url'] ?? null)
            || ! is_string($handoff['admin_login_url'] ?? null)
            || ! is_string($handoff['temporary_password'] ?? null)
        ) {
            $handoff = null;
        } else {
            $handoff['temporary_password'] = Crypt::decryptString($handoff['temporary_password']);
        }

        return response()
            ->view('superadmin.hospitals.show', compact('hospital', 'handoff', 'invoices'))
            ->header('Cache-Control', 'private, no-store, no-cache, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    public function edit(Hospital $hospital): View
    {
        return view('superadmin.hospitals.form', compact('hospital'));
    }

    public function update(Request $request, Hospital $hospital): RedirectResponse
    {
        $slug = $request->input('slug');
        if (is_string($slug)) {
            $request->merge(['slug' => Str::slug($slug)]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:80', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::notIn(['admin', 'api', 'login', 'superadmin']), Rule::unique('hospitals', 'slug')->ignore($hospital->id)],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'emergency_phone' => ['nullable', 'string', 'max:40'],
            'website' => ['nullable', 'url', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'county' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:2000'],
            'whatsapp_number' => ['nullable', 'string', 'max:40'],
            'whatsapp_phone_number_id' => ['nullable', 'string', 'regex:/\A\d{5,20}\z/', Rule::unique('hospitals', 'whatsapp_phone_number_id')->ignore($hospital->id)],
            'whatsapp_access_token' => ['nullable', 'string', 'max:1000', 'regex:/\AEAA\S{47,}\z/'],
            'whatsapp_app_secret' => ['nullable', 'string', 'min:16', 'max:500', 'not_regex:/\s/'],
            'whatsapp_verify_token' => ['nullable', 'string', 'max:500'],
            'whatsapp_api_version' => ['required', 'regex:/^v[0-9]+\\.[0-9]+$/'],
            'mpesa_shortcode' => ['nullable', 'string', 'regex:/\A\d{5,10}\z/'],
            'mpesa_consumer_key' => ['nullable', 'string', 'min:8', 'max:255', 'not_regex:/\s/'],
            'mpesa_consumer_secret' => ['nullable', 'string', 'min:8', 'max:255', 'not_regex:/\s/'],
            'mpesa_passkey' => ['nullable', 'string', 'min:16', 'max:500', 'not_regex:/\s/'],
            'deposit_amount' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'slot_duration_minutes' => ['required', 'integer', 'min:5', 'max:240'],
            'no_show_grace_minutes' => ['required', 'integer', 'min:0', 'max:240'],
            'hours_emergency' => ['required', 'string', 'max:100'],
            'hours_outpatient' => ['required', 'string', 'max:100'],
            'default_language' => ['required', 'in:en,sw'],
            'supported_languages' => ['required', 'array', 'min:1'],
            'supported_languages.*' => ['required', 'in:en,sw'],
            'primary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'secondary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'subscription_plan' => ['required', Rule::in(['starter', 'professional', 'enterprise'])],
            'subscription_status' => ['required', Rule::in(['active', 'trial', 'suspended'])],
            'trial_ends_at' => ['nullable', 'date'],
            'subscription_renews_at' => ['nullable', 'date'],
            'is_active' => ['required', 'boolean'],
        ]);

        $this->removeBlankSecrets($data);
        DB::transaction(function () use ($hospital, $data): void {
            $this->syncProviderCredentials($hospital, $data);
            $hospital->update($data);
        });

        return redirect()->route('superadmin.hospitals.show', $hospital)
            ->with('status', 'Hospital settings updated.');
    }

    public function destroy(Hospital $hospital): RedirectResponse
    {
        $this->suspend($hospital);

        return redirect()->route('superadmin.hospitals.index')
            ->with('status', 'Hospital access suspended. Data was retained.');
    }

    public function suspend(Hospital $hospital): RedirectResponse
    {
        $hospital->forceFill(['is_active' => false, 'subscription_status' => 'suspended'])->save();

        return back()->with('status', 'Hospital access suspended. Data was retained.');
    }

    public function activate(Hospital $hospital): RedirectResponse
    {
        $hospital->forceFill([
            'is_active' => true,
            'subscription_status' => $hospital->trial_ends_at?->isFuture() ? 'trial' : 'active',
        ])->save();

        return back()->with('status', 'Hospital access restored.');
    }

    public function inviteAdmin(Request $request, Hospital $hospital, HospitalInvitationService $invitations): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $invitations->send($hospital, $data['email'], (int) $request->user()->id);

        return back()->with('status', 'Administrator invitation sent.');
    }

    public function impersonate(Hospital $hospital, Request $request): RedirectResponse
    {
        $request->session()->put('impersonating_hospital_id', $hospital->id);
        Log::notice('Platform administrator started hospital impersonation.', [
            'user_id' => $request->user()->id,
            'hospital_id' => $hospital->id,
        ]);

        return redirect()->route('admin.dashboard')->with('status', 'You are viewing this hospital as a platform administrator.');
    }

    public function stopImpersonating(Request $request): RedirectResponse
    {
        Log::notice('Platform administrator ended hospital impersonation.', [
            'user_id' => $request->user()->id,
            'hospital_id' => $request->session()->get('impersonating_hospital_id'),
        ]);
        $request->session()->forget('impersonating_hospital_id');

        return redirect()->route('superadmin.hospitals.index')->with('status', 'Hospital view ended.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function removeBlankSecrets(array &$data): void
    {
        foreach ([
            'mpesa_consumer_key',
            'mpesa_consumer_secret',
            'mpesa_passkey',
            'whatsapp_access_token',
            'whatsapp_app_secret',
            'whatsapp_verify_token',
        ] as $secret) {
            if (blank($data[$secret] ?? null)) {
                unset($data[$secret]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncProviderCredentials(Hospital $hospital, array $data): void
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
                if (array_key_exists($attribute, $data)) {
                    $updates[$key] = $data[$attribute];
                }
            }

            if ($updates === []) {
                continue;
            }

            $stored = $settings->credentialForAdminForm($provider)['credentials'];
            $legacyAttributes = $provider === 'whatsapp'
                ? ['whatsapp_phone_number_id', 'whatsapp_access_token', 'whatsapp_verify_token', 'whatsapp_app_secret']
                : ['mpesa_shortcode', 'mpesa_consumer_key', 'mpesa_consumer_secret', 'mpesa_passkey'];
            $hasLegacyValue = collect($legacyAttributes)->contains(
                fn (string $attribute): bool => filled($hospital->getAttribute($attribute)),
            );

            if ($stored !== [] || $hasLegacyValue || collect($updates)->contains(
                fn (mixed $value): bool => filled($value),
            )) {
                $settings->mergeAndSetCredential($provider, $updates);
            }
        }
    }
}
