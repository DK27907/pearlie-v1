<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $credentials = $this->only('email', 'password');
        // Resolve credentials globally; tenant-login controllers reject users outside their route hospital.
        $user = User::withoutGlobalScopes()
            ->where('email', $credentials['email'])
            ->first();
        $provider = Auth::guard()->getProvider();
        $authenticated = $user !== null
            && $provider->validateCredentials($user, $credentials)
            && (! $user->isDoctor() || $user->doctor_activated_at !== null)
            && (! $this->is('login') || $user->isSuperAdmin());

        if ($authenticated) {
            $provider->rehashPasswordIfRequired($user, $credentials);
            Auth::login($user, $this->boolean('remember'));
        }

        if (! $authenticated) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        $user = Auth::user();
        if (! $user?->is_active) {
            Auth::logout();

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        if ($user->isSuperAdmin()) {
            return;
        }

        if ($user->isDoctor() || $user->isAdmin()) {
            $hospital = $user->hospital;
            $isHospitalAvailable = $hospital
                && $hospital->is_active
                && in_array($hospital->subscription_status, ['active', 'trial'], true)
                && ! ($hospital->subscription_status === 'trial' && $hospital->trial_ends_at?->isPast());

            if (! $isHospitalAvailable) {
                Auth::logout();

                throw ValidationException::withMessages([
                    'email' => trans('auth.failed'),
                ]);
            }
        }
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
