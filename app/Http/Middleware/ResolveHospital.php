<?php

namespace App\Http\Middleware;

use App\Models\AppointmentRequest;
use App\Models\DoctorInvite;
use App\Models\Hospital;
use App\Models\Invoice;
use App\Models\MpesaPayment;
use App\Models\Receipt;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ResolveHospital
{
    public function handle(Request $request, Closure $next): Response
    {
        $isHomeRoute = $request->routeIs('home');

        if ($request->is('api/v1/*')) {
            app()->instance('currentHospital', null);

            return $next($request);
        }

        if ($request->routeIs('legal.*', 'marketing.*')) {
            app()->instance('currentHospital', null);

            return $next($request);
        }

        if ($request->routeIs('patient-portal.*', 'intake.*')) {
            app()->instance('currentHospital', null);

            return $next($request);
        }

        if ($isHomeRoute || $request->routeIs('superadmin.*')) {
            app()->instance('currentHospital', null);

            if ($request->routeIs('superadmin.*')) {
                $this->authenticatedUser($request);
            }

            return $next($request);
        }

        $user = $this->authenticatedUser($request);
        $hospital = null;

        $impersonating = false;
        if ($user?->isSuperAdmin() && $request->hasSession()) {
            $impersonatedId = $request->session()->get('impersonating_hospital_id');
            if ($impersonatedId) {
                $hospital = Hospital::query()->find($impersonatedId);
                abort_unless($hospital, 404);
                $impersonating = true;
            }
        }

        $slug = $impersonating ? null : $this->tenantSlugFromRequest($request);

        if (! $hospital && $user?->isSuperAdmin() && ! $slug) {
            app()->instance('currentHospital', null);

            return $next($request);
        }

        if ($slug) {
            $hospital = Hospital::query()->where('slug', $slug)->first();
            if (! $hospital) {
                return response('This hospital is not available yet. Please contact the platform administrator.', 404);
            }
        }

        if (! $hospital && ! $slug) {
            $hospital = $this->hospitalForCapabilityRoute($request);
        }

        if (! $hospital && $user && ! $user->isSuperAdmin() && $user->hospital_id) {
            $hospital = Hospital::query()->find($user->hospital_id);
        }

        if ($user && ! $user->isSuperAdmin()) {
            if (! $user->hospital_id) {
                abort(403, 'Your account is not assigned to a hospital.');
            }

            if ($hospital && (int) $hospital->id !== (int) $user->hospital_id) {
                abort(404);
            }

            $hospital ??= Hospital::query()->find($user->hospital_id);
        }

        if (! $hospital && $this->mayUseDefaultHospital($request)) {
            $hospital = Hospital::query()
                ->where('slug', config('pearlie.default_hospital_slug', 'pearl'))
                ->first();
        }

        if (! $hospital && $this->requiresAuthentication($request) && ! $user) {
            app()->instance('currentHospital', null);

            return $next($request);
        }

        abort_unless($hospital, 404, 'No hospital is configured.');
        if (
            ! $this->isSignedResourceRoute($request)
            &&
            ! $this->isPaymentCallback($request)
            && (! $hospital->is_active || $hospital->subscription_status === 'suspended')
        ) {
            return response('This hospital is not available yet. Please contact the platform administrator.', 404);
        }

        if (! $this->isAuthenticationRoute($request) && ! $this->isPaymentCallback($request)) {
            abort_unless(
                in_array($hospital->subscription_status, ['active', 'trial'], true),
                403,
                'This hospital account is currently unavailable.',
            );
            abort_if(
                $hospital->subscription_status === 'trial'
                    && $hospital->trial_ends_at?->isPast(),
                403,
                'This hospital trial has expired.',
            );
        }

        app()->instance('currentHospital', $hospital);

        return $next($request);
    }

    private function tenantSlugFromRequest(Request $request): ?string
    {
        $path = $request->path();
        if (preg_match('#^(?:h|chat)/([a-z0-9-]+)(?:/|$)#i', $path, $matches)
            || preg_match('#^api/(?:whatsapp/webhook|mpesa/callback|payments/confirm)/([a-z0-9-]+)(?:/|$)#i', $path, $matches)
            || preg_match('#^hospital/([a-z0-9-]+)/invitation/#i', $path, $matches)) {
            return Str::lower($matches[1]);
        }

        if ($request->query('hospital')) {
            return Str::lower($request->string('hospital')->toString());
        }

        $baseDomain = Str::lower((string) config('tenancy.base_domain'));
        $host = Str::lower($request->getHost());
        if ($baseDomain !== '' && str_ends_with($host, '.'.$baseDomain)) {
            $subdomain = substr($host, 0, -strlen('.'.$baseDomain));

            return str_contains($subdomain, '.') ? null : $subdomain;
        }

        if (count(explode('.', $host)) < 3 || $baseDomain === '' || ! str_ends_with($host, '.'.$baseDomain)) {
            return null;
        }

        return null;
    }

    private function authenticatedUser(Request $request): ?User
    {
        $user = $request->user();
        if ($user instanceof User) {
            return $user;
        }

        if ($user !== null || ! $request->hasSession()) {
            return null;
        }

        $guard = Auth::guard('web');
        $userId = $request->session()->get($guard->getName());
        if (! is_int($userId) && (! is_string($userId) || ! ctype_digit($userId))) {
            return null;
        }

        // Session identity must be restored before host-based tenant context is available.
        $user = User::withoutGlobalScope('hospital')->find($userId);
        if ($user) {
            $guard->setUser($user);
        }

        return $user;
    }

    private function isAuthenticationRoute(Request $request): bool
    {
        return $request->routeIs(
            'login',
            'tenant.login',
            'tenant.login.store',
            'password.request',
            'password.email',
            'tenant.password.request',
            'tenant.password.email',
            'password.reset',
            'password.store',
            'register',
        );
    }

    private function isPaymentCallback(Request $request): bool
    {
        return $request->is('api/mpesa/callback')
            || $request->is('api/mpesa/callback/*')
            || $request->is('api/payments/confirm/*')
            || $request->is('mpesa/callback');
    }

    private function mayUseDefaultHospital(Request $request): bool
    {
        return $request->routeIs('pearlie.*')
            || $request->routeIs(
                'login',
                'register',
                'password.request',
                'password.email',
                'password.reset',
                'password.store',
            )
            || $request->is(
                'login',
                'register',
                'forgot-password',
                'reset-password',
                'reset-password/*',
            );
    }

    private function requiresAuthentication(Request $request): bool
    {
        $middleware = $request->route()?->gatherMiddleware() ?? [];

        return in_array('auth', $middleware, true)
            || collect($middleware)->contains(
                static fn (string $middlewareName): bool => str_starts_with($middlewareName, 'auth:'),
            );
    }

    private function isSignedResourceRoute(Request $request): bool
    {
        return $request->routeIs(
            'receipts.download',
            'receipts.print',
            'billing.invoices.payment',
        );
    }

    private function hospitalForCapabilityRoute(Request $request): ?Hospital
    {
        if ($request->routeIs('mpesa.status')) {
            $checkoutRequestId = $request->route('checkoutRequestId');
            if (! is_string($checkoutRequestId) || $checkoutRequestId === '') {
                return null;
            }

            $hospitalId = MpesaPayment::withoutGlobalScope('hospital')
                ->where('checkout_request_id', $checkoutRequestId)
                ->value('hospital_id')
                ?? AppointmentRequest::withoutGlobalScope('hospital')
                    ->where('mpesa_checkout_request_id', $checkoutRequestId)
                    ->value('hospital_id');

            return $hospitalId === null
                ? null
                : Hospital::withoutGlobalScopes()->find($hospitalId);
        }

        if ($this->isSignedResourceRoute($request)) {
            if ($request->routeIs('billing.invoices.payment')) {
                $invoiceId = $request->route('invoice');
                if (! is_string($invoiceId) && ! is_int($invoiceId)) {
                    return null;
                }

                $hospitalId = Invoice::withoutGlobalScope('hospital')
                    ->whereKey($invoiceId)
                    ->value('hospital_id');

                return $hospitalId === null
                    ? null
                    : Hospital::withoutGlobalScopes()->find($hospitalId);
            }

            $receiptId = $request->route('receipt');
            if (! is_string($receiptId) && ! is_int($receiptId)) {
                return null;
            }

            $hospitalId = Receipt::query()->whereKey($receiptId)->value('hospital_id');

            return $hospitalId === null
                ? null
                : Hospital::withoutGlobalScopes()->find($hospitalId);
        }

        if ($request->routeIs('doctor.setup', 'doctor.setup.store')) {
            $token = $request->route('token');
            if (! is_string($token) || $token === '') {
                return null;
            }

            $invite = DoctorInvite::withoutGlobalScope('hospital')
                ->where('token', hash('sha256', $token))
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->first();
            if (! $invite) {
                return null;
            }

            $doctorExists = User::withoutGlobalScope('hospital')
                ->whereKey($invite->doctor_id)
                ->where('hospital_id', $invite->hospital_id)
                ->where('is_doctor', true)
                ->exists();
            if (! $doctorExists) {
                return null;
            }

            return Hospital::withoutGlobalScopes()->find($invite->hospital_id);
        }

        return null;
    }
}
