<?php

namespace App\Services;

use App\Exceptions\MissingProviderCredentialsException;
use App\Models\Hospital;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class IntegrationHealthCheck
{
    public function __construct(
        private readonly HospitalSettings $hospitalSettings,
        private readonly ProviderCredentialResolver $credentialResolver,
        private readonly IntegrationCredentialValidator $credentialValidator,
    ) {}

    /**
     * @return array<string, array{status: string, detail: string}>
     */
    public function check(Hospital $hospital): array
    {
        return [
            'WhatsApp' => $this->checkWhatsApp($hospital),
            'M-Pesa' => $this->checkMpesa($hospital),
            'SMS' => $this->checkSms($hospital),
            'Groq' => $this->checkGroq($hospital),
            'Email' => $this->checkEmail($hospital),
        ];
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function checkWhatsApp(Hospital $hospital): array
    {
        try {
            $storedCredentials = $this->hospitalSettings->for($hospital)->credential('whatsapp') ?? [];
        } catch (DecryptException) {
            return $this->failed('Stored credentials cannot be decrypted.');
        }

        $hasLegacyCredentials = filled($hospital->whatsapp_phone_number_id)
            || filled($hospital->whatsapp_access_token)
            || filled($hospital->whatsapp_app_secret)
            || filled($hospital->whatsapp_verify_token);
        $hasGlobalCredentials = (bool) config('integrations.allow_global_fallback', false)
            && (filled(config('whatsapp.phone_number_id')) || filled(config('whatsapp.access_token')));
        if ($storedCredentials === [] && ! $hasLegacyCredentials && ! $hasGlobalCredentials) {
            return $this->notConfigured();
        }

        try {
            $config = $this->credentialResolver->resolve(
                $hospital,
                'WhatsApp',
                (array) config('whatsapp'),
                [
                    'phone_number_id' => 'whatsapp_phone_number_id',
                    'access_token' => 'whatsapp_access_token',
                    'verify_token' => 'whatsapp_verify_token',
                    'app_secret' => 'whatsapp_app_secret',
                    'api_version' => 'whatsapp_api_version',
                ],
                ['phone_number_id', 'access_token'],
            );
        } catch (MissingProviderCredentialsException) {
            return $this->failed('Credentials are incomplete or invalid.');
        } catch (DecryptException) {
            return $this->failed('Stored credentials cannot be decrypted.');
        }

        $phoneNumberId = (string) ($config['phone_number_id'] ?? '');
        $url = sprintf(
            '%s/%s/%s',
            rtrim((string) ($config['base_url'] ?? ''), '/'),
            trim((string) ($config['api_version'] ?? ''), '/'),
            $phoneNumberId,
        );
        if (filter_var((string) ($config['base_url'] ?? ''), FILTER_VALIDATE_URL) === false) {
            return $this->failed('Meta Graph API endpoint is invalid.');
        }

        return $this->checkResponse(
            fn (): Response => Http::connectTimeout(3)
                ->timeout(5)
                ->withToken((string) $config['access_token'])
                ->get($url, ['fields' => 'id']),
            fn (Response $response): bool => (string) $response->json('id') === $phoneNumberId,
            'Meta accepted the phone number credentials.',
        );
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function checkMpesa(Hospital $hospital): array
    {
        try {
            $storedCredentials = $this->hospitalSettings->for($hospital)->credential('mpesa') ?? [];
        } catch (DecryptException) {
            return $this->failed('Stored credentials cannot be decrypted.');
        }

        $hasLegacyCredentials = filled($hospital->mpesa_consumer_key)
            || filled($hospital->mpesa_consumer_secret)
            || filled($hospital->mpesa_shortcode)
            || filled($hospital->mpesa_passkey);
        $hasGlobalCredentials = (bool) config('integrations.allow_mpesa_global_fallback', false)
            && (filled(config('mpesa.consumer_key')) || filled(config('mpesa.consumer_secret')));
        if ($storedCredentials === [] && ! $hasLegacyCredentials && ! $hasGlobalCredentials) {
            return $this->notConfigured();
        }

        try {
            $config = $this->credentialResolver->resolve(
                $hospital,
                'M-Pesa',
                (array) config('mpesa'),
                [
                    'consumer_key' => 'mpesa_consumer_key',
                    'consumer_secret' => 'mpesa_consumer_secret',
                    'shortcode' => 'mpesa_shortcode',
                    'passkey' => 'mpesa_passkey',
                ],
                ['consumer_key', 'consumer_secret', 'shortcode', 'passkey'],
                (bool) config('integrations.allow_mpesa_global_fallback', false),
            );
        } catch (MissingProviderCredentialsException) {
            return $this->failed('Credentials are incomplete or invalid.');
        } catch (DecryptException) {
            return $this->failed('Stored credentials cannot be decrypted.');
        }

        $environment = is_string($config['environment'] ?? null)
            ? $config['environment']
            : 'sandbox';
        $endpoints = $config['endpoints'] ?? [];
        $baseUrl = is_array($endpoints) ? ($endpoints[$environment] ?? null) : null;
        if (! is_string($baseUrl) || $baseUrl === '') {
            return $this->failed('M-Pesa environment endpoint is not configured.');
        }
        if (filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            return $this->failed('M-Pesa environment endpoint is invalid.');
        }

        try {
            $response = Http::connectTimeout(3)
                ->timeout(5)
                ->withOptions(MpesaTlsOptions::options())
                ->withBasicAuth((string) $config['consumer_key'], (string) $config['consumer_secret'])
                ->get(rtrim($baseUrl, '/').'/oauth/v1/generate', [
                    'grant_type' => 'client_credentials',
                ]);
        } catch (ConnectionException) {
            return $this->failed('Provider connection failed.');
        } catch (\RuntimeException) {
            return $this->failed('M-Pesa TLS configuration is invalid.');
        }

        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            return $this->failed('Provider rejected credentials (HTTP '.$response->status().').');
        }

        return $this->passed('Safaricom issued an access token.');
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function checkSms(Hospital $hospital): array
    {
        try {
            $credentials = $this->hospitalSettings->for($hospital)->credential('sms') ?? [];
        } catch (DecryptException) {
            return $this->failed('Stored credentials cannot be decrypted.');
        }

        if ($credentials === [] && (bool) config('integrations.allow_global_fallback', false)) {
            $credentials = $this->globalSmsCredentials();
        }

        if ($credentials === []) {
            return $this->notConfigured();
        }

        $provider = (string) ($credentials['provider'] ?? (
            filled($credentials['username'] ?? null) && filled($credentials['api_key'] ?? null)
                ? 'africastalking'
                : 'twilio'
        ));

        if ($provider === 'log') {
            return $this->skipped('The log transport has no remote credentials to verify.');
        }

        if (! in_array($provider, ['africastalking', 'twilio'], true)) {
            return $this->failed('Unsupported SMS provider.');
        }

        $credentialKeys = $provider === 'africastalking'
            ? ['username', 'api_key']
            : ['account_sid', 'auth_token', 'twilio_api_key', 'api_secret', 'from_number'];
        if ($this->credentialValidator->errors(
            'sms',
            array_intersect_key($credentials, array_flip($credentialKeys)),
        ) !== []) {
            return $this->failed('Credential format is invalid.');
        }

        if ($provider === 'africastalking') {
            if (blank($credentials['username'] ?? null) || blank($credentials['api_key'] ?? null)) {
                return $this->failed('Credentials are incomplete.');
            }

            return $this->checkResponse(
                fn (): Response => Http::connectTimeout(3)
                    ->timeout(5)
                    ->withHeaders([
                        'apiKey' => $credentials['api_key'],
                        'Accept' => 'application/json',
                    ])
                    ->get('https://api.africastalking.com/version1/user', [
                        'username' => $credentials['username'],
                    ]),
                null,
                'Africa\'s Talking accepted the API key.',
            );
        }

        if (blank($credentials['account_sid'] ?? null) || blank($credentials['from_number'] ?? null)) {
            return $this->failed('Credentials are incomplete.');
        }

        $request = Http::connectTimeout(3)->timeout(5);
        if (filled($credentials['auth_token'] ?? null)) {
            $request = $request->withBasicAuth(
                (string) $credentials['account_sid'],
                (string) $credentials['auth_token'],
            );
        } elseif (filled($credentials['twilio_api_key'] ?? null) && filled($credentials['api_secret'] ?? null)) {
            $request = $request->withBasicAuth(
                (string) $credentials['twilio_api_key'],
                (string) $credentials['api_secret'],
            );
        } else {
            return $this->failed('Credentials are incomplete.');
        }

        return $this->checkResponse(
            fn (): Response => $request->get(sprintf(
                'https://api.twilio.com/2010-04-01/Accounts/%s.json',
                rawurlencode((string) $credentials['account_sid']),
            )),
            null,
            'Twilio accepted the account credentials.',
        );
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function checkGroq(Hospital $hospital): array
    {
        try {
            $credentials = $this->hospitalSettings->for($hospital)->credential('groq') ?? [];
        } catch (DecryptException) {
            return $this->failed('Stored credentials cannot be decrypted.');
        }

        $apiKey = $credentials['api_key'] ?? config('services.groq.api_key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            return $this->notConfigured();
        }

        $baseUrl = rtrim((string) config('services.groq.base_url', 'https://api.groq.com/openai/v1'), '/');
        if (filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            return $this->failed('Groq API endpoint is invalid.');
        }

        return $this->checkResponse(
            fn (): Response => Http::connectTimeout(3)
                ->timeout(5)
                ->withToken($apiKey)
                ->get($baseUrl.'/models'),
            null,
            'Groq accepted the API key.',
        );
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function checkEmail(Hospital $hospital): array
    {
        try {
            $credentials = $this->hospitalSettings->for($hospital)->credential('email') ?? [];
        } catch (DecryptException) {
            return $this->failed('Stored credentials cannot be decrypted.');
        }

        $mailer = (string) ($credentials['mailer'] ?? config('mail.default', 'log'));
        if ($mailer === 'log') {
            return $this->skipped('The log mailer has no remote credentials to verify.');
        }
        if ($mailer !== 'resend') {
            return $this->skipped('Only Resend has a supported zero-delivery API probe.');
        }

        $apiKey = $credentials['resend_api_key'] ?? config('services.resend.key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            return $this->notConfigured();
        }

        return $this->checkResponse(
            fn (): Response => Http::connectTimeout(3)
                ->timeout(5)
                ->withToken($apiKey)
                ->get('https://api.resend.com/domains'),
            null,
            'Resend accepted the API key.',
        );
    }

    /**
     * @param  callable(): Response  $request
     * @param  (callable(Response): bool)|null  $responseIsValid
     * @return array{status: string, detail: string}
     */
    private function checkResponse(
        callable $request,
        ?callable $responseIsValid,
        string $successDetail,
    ): array {
        try {
            $response = $request();
        } catch (ConnectionException) {
            return $this->failed('Provider connection failed.');
        }

        if (! $response->successful()) {
            return $this->failed('Provider rejected credentials (HTTP '.$response->status().').');
        }

        if ($responseIsValid !== null && ! $responseIsValid($response)) {
            return $this->failed('Provider response did not match the configured account.');
        }

        return $this->passed($successDetail);
    }

    /**
     * @return array<string, mixed>
     */
    private function globalSmsCredentials(): array
    {
        return [
            'provider' => config('services.sms_provider') ?? (
                filled(config('services.africastalking.username'))
                    && filled(config('services.africastalking.api_key'))
                    ? 'africastalking'
                    : 'twilio'
            ),
            'username' => config('services.africastalking.username'),
            'api_key' => config('services.africastalking.api_key'),
            'account_sid' => config('services.twilio.account_sid'),
            'auth_token' => config('services.twilio.auth_token'),
            'twilio_api_key' => config('services.twilio.api_key'),
            'api_secret' => config('services.twilio.api_secret'),
            'from_number' => config('services.twilio.from_number'),
        ];
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function passed(string $detail): array
    {
        return ['status' => 'PASS', 'detail' => $detail];
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function failed(string $detail): array
    {
        return ['status' => 'FAIL', 'detail' => $detail];
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function notConfigured(): array
    {
        return ['status' => 'NOT CONFIGURED', 'detail' => 'No credentials configured.'];
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function skipped(string $detail): array
    {
        return ['status' => 'SKIPPED', 'detail' => $detail];
    }
}
