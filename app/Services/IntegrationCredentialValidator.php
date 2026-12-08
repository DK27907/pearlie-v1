<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class IntegrationCredentialValidator
{
    private const PLACEHOLDERS = [
        'changeme',
        'change-me',
        'xxxx',
        'xxxxxxxx',
        'test',
        'example',
        'test-access-token',
        'your-token-here',
        'your_token_here',
        'your-access-token',
        'your_access_token',
        'your-api-key-here',
        'replace-me',
        'replace-this',
        'placeholder',
        'none',
        'null',
    ];

    /**
     * @param  array<string, mixed>  $credentials
     * @return array<string, string>
     */
    public function errors(string $provider, array $credentials): array
    {
        $errors = [];

        foreach ($credentials as $key => $value) {
            if ($value === null) {
                continue;
            }

            if (! is_string($value)) {
                if ($this->isSecretField($key)) {
                    $errors[$key] = 'Credential values must be strings.';
                }

                continue;
            }

            if (trim($value) === '') {
                $errors[$key] = 'Credential values cannot contain only whitespace.';

                continue;
            }

            if ($this->isSecretField($key)
                && in_array(mb_strtolower(trim($value)), self::PLACEHOLDERS, true)
            ) {
                $errors[$key] = 'Placeholder credentials are not allowed.';
            }
        }

        if ($provider === 'whatsapp') {
            if (array_key_exists('phone_number_id', $credentials)
                && $credentials['phone_number_id'] !== null
                && (! is_string($credentials['phone_number_id'])
                    || preg_match('/\A\d{5,20}\z/', $credentials['phone_number_id']) !== 1)
            ) {
                $errors['phone_number_id'] = 'WhatsApp phone number IDs must contain 5 to 20 digits.';
            }

            if (array_key_exists('access_token', $credentials)
                && $credentials['access_token'] !== null
                && ! $this->isWellFormedWhatsAppAccessToken($credentials['access_token'])
            ) {
                $errors['access_token'] = 'WhatsApp access tokens must be at least 50 characters and start with EAA.';
            }

            if (array_key_exists('app_secret', $credentials)
                && $credentials['app_secret'] !== null
                && (! is_string($credentials['app_secret'])
                    || mb_strlen($credentials['app_secret']) < 16
                    || preg_match('/\s/', $credentials['app_secret']) === 1)
            ) {
                $errors['app_secret'] = 'WhatsApp App Secrets must be at least 16 characters without whitespace.';
            }

            if (array_key_exists('verify_token', $credentials)
                && $credentials['verify_token'] !== null
                && (! is_string($credentials['verify_token'])
                    || preg_match('/\s/', $credentials['verify_token']) === 1)
            ) {
                $errors['verify_token'] = 'WhatsApp verify tokens cannot contain whitespace.';
            }

            if (array_key_exists('api_version', $credentials)
                && $credentials['api_version'] !== null
                && (! is_string($credentials['api_version'])
                    || preg_match('/\Av\d+\.\d+\z/', $credentials['api_version']) !== 1)
            ) {
                $errors['api_version'] = 'WhatsApp API versions must use the vN.N format.';
            }
        }

        if ($provider === 'mpesa') {
            foreach (['consumer_key', 'consumer_secret'] as $key) {
                if (array_key_exists($key, $credentials)
                    && $credentials[$key] !== null
                    && (! is_string($credentials[$key])
                        || mb_strlen($credentials[$key]) < 8
                        || preg_match('/\s/', $credentials[$key]) === 1)
                ) {
                    $errors[$key] = 'M-Pesa consumer credentials must be at least 8 characters without whitespace.';
                }
            }

            if (array_key_exists('passkey', $credentials)
                && $credentials['passkey'] !== null
                && (! is_string($credentials['passkey'])
                    || mb_strlen($credentials['passkey']) < 16
                    || preg_match('/\s/', $credentials['passkey']) === 1)
            ) {
                $errors['passkey'] = 'M-Pesa passkeys must be at least 16 characters without whitespace.';
            }

            if (array_key_exists('shortcode', $credentials)
                && $credentials['shortcode'] !== null
                && (! is_string($credentials['shortcode'])
                    || preg_match('/\A\d{5,10}\z/', $credentials['shortcode']) !== 1)
            ) {
                $errors['shortcode'] = 'M-Pesa shortcodes must contain 5 to 10 digits.';
            }

            if (array_key_exists('callback_url', $credentials)
                && $credentials['callback_url'] !== null
                && (! is_string($credentials['callback_url'])
                    || filter_var($credentials['callback_url'], FILTER_VALIDATE_URL) === false)
            ) {
                $errors['callback_url'] = 'M-Pesa callback URLs must be valid absolute URLs.';
            }

            if (array_key_exists('environment', $credentials)
                && $credentials['environment'] !== null
                && ! in_array($credentials['environment'], ['sandbox', 'production'], true)
            ) {
                $errors['environment'] = 'M-Pesa environment must be sandbox or production.';
            }
        }

        if ($provider === 'sms') {
            if (array_key_exists('username', $credentials)
                && $credentials['username'] !== null
                && (! is_string($credentials['username'])
                    || preg_match('/\s/', $credentials['username']) === 1)
            ) {
                $errors['username'] = 'SMS usernames cannot contain whitespace.';
            }

            if (array_key_exists('account_sid', $credentials)
                && $credentials['account_sid'] !== null
                && (! is_string($credentials['account_sid'])
                    || preg_match('/\AAC[a-f0-9]{32}\z/i', $credentials['account_sid']) !== 1)
            ) {
                $errors['account_sid'] = 'Twilio Account SIDs must contain AC followed by 32 hexadecimal characters.';
            }

            if (array_key_exists('auth_token', $credentials)
                && $credentials['auth_token'] !== null
                && (! is_string($credentials['auth_token'])
                    || mb_strlen($credentials['auth_token']) < 16
                    || preg_match('/\s/', $credentials['auth_token']) === 1)
            ) {
                $errors['auth_token'] = 'SMS authentication tokens must be at least 16 characters without whitespace.';
            }

            if (array_key_exists('from_number', $credentials)
                && $credentials['from_number'] !== null
                && (! is_string($credentials['from_number'])
                    || preg_match('/\A\+[1-9]\d{6,14}\z/', $credentials['from_number']) !== 1)
            ) {
                $errors['from_number'] = 'Twilio sender numbers must use E.164 format.';
            }
        }

        foreach (['api_key', 'resend_api_key'] as $key) {
            if (array_key_exists($key, $credentials)
                && $credentials[$key] !== null
                && (! is_string($credentials[$key])
                    || mb_strlen($credentials[$key]) < 16
                    || preg_match('/\s/', $credentials[$key]) === 1)
            ) {
                $errors[$key] = 'API keys must be at least 16 characters without whitespace.';
            }
        }

        if ($provider === 'email'
            && array_key_exists('resend_api_key', $credentials)
            && $credentials['resend_api_key'] !== null
            && (! is_string($credentials['resend_api_key'])
                || ! str_starts_with($credentials['resend_api_key'], 're_'))
        ) {
            $errors['resend_api_key'] = 'Resend API keys must start with re_.';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function validate(string $provider, array $credentials): void
    {
        $errors = $this->errors($provider, $credentials);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function isWellFormedWhatsAppAccessToken(mixed $accessToken): bool
    {
        return is_string($accessToken)
            && mb_strlen($accessToken) >= 50
            && str_starts_with($accessToken, 'EAA')
            && preg_match('/\s/', $accessToken) !== 1;
    }

    private function isSecretField(string|int $key): bool
    {
        return is_string($key)
            && preg_match('/(?:token|secret|password|passkey|api_key|consumer_key)/i', $key) === 1;
    }
}
