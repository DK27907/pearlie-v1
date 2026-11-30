<?php

namespace App\Http\Controllers;

use App\Exceptions\MissingProviderCredentialsException;
use App\Jobs\ProcessWhatsAppInboundMessage;
use App\Models\Hospital;
use App\Models\HospitalIntegrationCredential;
use App\Services\HospitalSettings;
use App\Services\ProviderCredentialResolver;
use App\Services\WhatsAppWebhookSignature;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class WhatsAppWebhookController extends Controller
{
    public function __construct(
        private readonly ProviderCredentialResolver $credentialResolver,
        private readonly WhatsAppWebhookSignature $signature,
    ) {}

    public function verify(Request $request): Response
    {
        $providedToken = $request->query('hub_verify_token');
        $token = is_string($providedToken) ? $providedToken : '';
        $hospital = $this->hospitalForVerifyToken($token);
        if (! $hospital) {
            return response('Hospital not found for this WhatsApp verify token.', 404)
                ->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        app()->instance('currentHospital', $hospital);

        return $this->verificationResponse($request, [$token]);
    }

    public function verifyTenant(Request $request): Response
    {
        try {
            $token = (string) $this->whatsappCredential('whatsapp_verify_token', 'verify_token');
        } catch (MissingProviderCredentialsException $exception) {
            Log::error('WhatsApp webhook verification credentials are missing.', [
                'exception' => $exception,
            ]);

            return response($exception->getMessage(), 503);
        }

        return $this->verificationResponse($request, [$token]);
    }

    /**
     * @param  array<int, string>  $expectedTokens
     */
    private function verificationResponse(Request $request, array $expectedTokens): Response
    {
        $mode = (string) $request->query('hub_mode', '');
        $token = (string) $request->query('hub_verify_token', '');
        $challenge = (string) $request->query('hub_challenge', '');

        $matched = false;
        foreach ($expectedTokens as $expectedToken) {
            if ($expectedToken !== '' && hash_equals($expectedToken, $token)) {
                $matched = true;
                break;
            }
        }

        if ($mode !== 'subscribe' || ! $matched) {
            return response('Forbidden', 403)->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    public function receive(Request $request): Response
    {
        $webhookReceivedAt = microtime(true);
        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload)) {
            return response('Invalid webhook payload.', 400);
        }

        $phoneNumberId = data_get($payload, 'entry.0.changes.0.value.metadata.phone_number_id');
        if (! is_string($phoneNumberId) || $phoneNumberId === '') {
            return response('WhatsApp phone number ID is missing from the webhook payload.', 400);
        }

        $hospital = $this->hospitalForPhoneNumberId($phoneNumberId);
        if (! $hospital) {
            Log::warning('WhatsApp webhook could not resolve a hospital for its phone number ID.', [
                'phone_number_id' => $phoneNumberId,
            ]);

            return response('Hospital not found for this WhatsApp phone number.', 404);
        }

        $expectedHospitalSlug = $request->route('hospitalSlug');
        if (is_string($expectedHospitalSlug) && ! hash_equals($hospital->slug, $expectedHospitalSlug)) {
            Log::warning('WhatsApp webhook tenant path does not match its phone number ID.', [
                'hospital_id' => $hospital->id,
                'route_hospital_slug' => $expectedHospitalSlug,
            ]);

            return response('Hospital not found for this WhatsApp phone number.', 404);
        }

        app()->instance('currentHospital', $hospital);

        try {
            $credentials = $this->hospitalWhatsAppCredentials($hospital);
        } catch (DecryptException $exception) {
            Log::error('WhatsApp webhook credentials could not be decrypted for the resolved hospital.', [
                'hospital_id' => $hospital->id,
                'exception_class' => $exception::class,
            ]);

            return response('WhatsApp App Secret is not configured for this hospital.', 403);
        }

        $appSecret = filled($hospital->whatsapp_app_secret)
            ? (string) $hospital->whatsapp_app_secret
            : (string) ($credentials['app_secret'] ?? '');
        if ($appSecret === '') {
            Log::error('WhatsApp webhook App Secret is missing for the resolved hospital.', [
                'hospital_id' => $hospital->id,
            ]);

            return response('WhatsApp App Secret is not configured for this hospital.', 403);
        }

        $signature = (string) $request->header('X-Hub-Signature-256');
        if (! $this->signature->matches($request->getContent(), $signature, $appSecret)) {
            return response('Invalid signature.', 403);
        }

        if (blank($credentials['access_token'] ?? null)) {
            Log::error('WhatsApp access token is missing for the resolved hospital.', [
                'hospital_id' => $hospital->id,
            ]);

            return response('WhatsApp access token is not configured for this hospital.', 503);
        }

        if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return response('Ignored', 200);
        }

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                foreach ($change['value']['messages'] ?? [] as $message) {
                    if (empty($message['from'])) {
                        continue;
                    }

                    $type = $message['type'] ?? null;
                    $incomingMessage = match ($type) {
                        'text' => data_get($message, 'text.body'),
                        'interactive' => data_get($message, 'interactive.list_reply.id')
                            ?? data_get($message, 'interactive.button_reply.id')
                            ?? data_get($message, 'interactive.button_reply.title'),
                        'button' => data_get($message, 'button.payload')
                            ?? data_get($message, 'button.text'),
                        default => null,
                    };
                    if ($type === 'interactive'
                        && data_get($message, 'interactive.type') === 'button_reply'
                        && is_string($incomingMessage)
                    ) {
                        $incomingMessage = $this->normalizeReminderButtonReply(
                            $incomingMessage,
                            (string) data_get($message, 'interactive.button_reply.title', ''),
                        );
                    }
                    if (! is_string($incomingMessage) || $incomingMessage === '') {
                        continue;
                    }

                    $dispatchStartedAt = microtime(true);
                    ProcessWhatsAppInboundMessage::dispatch(
                        (int) $hospital->id,
                        (string) $message['from'],
                        $incomingMessage,
                        isset($message['id']) ? (string) $message['id'] : null,
                        isset($message['timestamp']) ? (string) $message['timestamp'] : null,
                        $webhookReceivedAt,
                        is_string($type) ? $type : null,
                        $dispatchStartedAt,
                    );
                    Log::info('WhatsApp inbound message dispatched.', [
                        'hospital_id' => $hospital->id,
                        'message_type' => is_string($type) ? $type : 'unknown',
                        'webhook_to_dispatch_ms' => round((microtime(true) - $webhookReceivedAt) * 1000, 2),
                    ]);
                }
            }
        }

        return response('EVENT_RECEIVED', 200);
    }

    private function normalizeReminderButtonReply(string $buttonId, string $buttonTitle): string
    {
        $normalizedId = mb_strtolower(trim(str_replace(['_', '-'], ' ', $buttonId)));
        $normalizedTitle = mb_strtolower(trim($buttonTitle));

        if (in_array($normalizedId, ['2', 'reschedule', 'no', 'hapana', 'decline'], true)
            || preg_match('/\b(reschedule|no|hapana|decline)\b/u', $normalizedId) === 1
            || preg_match('/\b(reschedule|no|hapana|decline)\b/u', $normalizedTitle) === 1
        ) {
            return '2';
        }

        if (in_array($normalizedId, ['1', 'confirm', 'yes'], true)
            || preg_match('/\b(confirm|yes)\b/u', $normalizedId) === 1
            || preg_match('/\b(confirm|yes)\b/u', $normalizedTitle) === 1
        ) {
            return '1';
        }

        return $buttonId !== '' ? $buttonId : $buttonTitle;
    }

    private function hospitalForPhoneNumberId(string $phoneNumberId): ?Hospital
    {
        $hospitalIds = Hospital::withoutGlobalScopes()
            ->where('whatsapp_phone_number_id', $phoneNumberId)
            ->pluck('id')
            ->map(static fn (int|string $id): int => (int) $id)
            ->all();
        $credentials = HospitalIntegrationCredential::withoutGlobalScopes()
            ->where('provider', HospitalIntegrationCredential::PROVIDER_WHATSAPP)
            ->get();
        $hasUnreadableCredentials = false;

        foreach ($credentials as $credential) {
            try {
                $values = $credential->credentials;
            } catch (DecryptException $exception) {
                $hasUnreadableCredentials = true;
                Log::warning('Stored WhatsApp credentials could not be decrypted during tenant resolution.', [
                    'hospital_id' => $credential->hospital_id,
                    'exception_class' => $exception::class,
                ]);

                continue;
            }

            if ((string) data_get($values, 'phone_number_id') === $phoneNumberId) {
                $hospitalIds[] = (int) $credential->hospital_id;
            }
        }

        $hospitalIds = array_values(array_unique($hospitalIds));
        if ($hasUnreadableCredentials) {
            return null;
        }

        if (count($hospitalIds) !== 1) {
            if (count($hospitalIds) > 1) {
                Log::error('WhatsApp credential phone number ID matches multiple hospitals.', [
                    'phone_number_id' => $phoneNumberId,
                ]);
            }

            return null;
        }

        return Hospital::withoutGlobalScopes()->find($hospitalIds[0]);
    }

    private function hospitalForVerifyToken(string $providedToken): ?Hospital
    {
        if ($providedToken === '') {
            return null;
        }

        $matches = [];
        $hasUnreadableCredentials = false;
        foreach (Hospital::withoutGlobalScopes()->get() as $hospital) {
            try {
                $credentials = (new HospitalSettings)->for($hospital)->credential(
                    HospitalIntegrationCredential::PROVIDER_WHATSAPP,
                ) ?? [];
                $candidates = [
                    $credentials['verify_token'] ?? null,
                    $hospital->whatsapp_verify_token,
                ];
            } catch (DecryptException $exception) {
                $hasUnreadableCredentials = true;
                Log::warning('Stored WhatsApp credentials could not be decrypted during verify-token resolution.', [
                    'hospital_id' => $hospital->id,
                    'exception_class' => $exception::class,
                ]);

                continue;
            }

            foreach ($candidates as $candidate) {
                if (is_string($candidate) && $candidate !== '' && hash_equals($candidate, $providedToken)) {
                    $matches[(int) $hospital->id] = $hospital;
                    break;
                }
            }
        }

        if ($hasUnreadableCredentials || count($matches) !== 1) {
            return null;
        }

        return array_values($matches)[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function hospitalWhatsAppCredentials(Hospital $hospital): array
    {
        $credentials = (new HospitalSettings)->for($hospital)->credential(
            HospitalIntegrationCredential::PROVIDER_WHATSAPP,
        ) ?? [];
        $legacyCredentials = [
            'phone_number_id' => $hospital->whatsapp_phone_number_id,
            'access_token' => $hospital->whatsapp_access_token,
            'app_secret' => $hospital->whatsapp_app_secret,
            'verify_token' => $hospital->whatsapp_verify_token,
            'api_version' => $hospital->whatsapp_api_version,
        ];

        foreach ($legacyCredentials as $key => $value) {
            if (blank($credentials[$key] ?? null) && filled($value)) {
                $credentials[$key] = $value;
            }
        }

        return $credentials;
    }

    public function handle(Request $request): Response
    {
        return $this->receive($request);
    }

    private function whatsappCredential(string $tenantAttribute, string $credentialKey): ?string
    {
        $tenant = hospital();
        if (! $tenant) {
            $configuredValue = config('whatsapp.'.$credentialKey);

            return $configuredValue === null ? null : (string) $configuredValue;
        }

        $config = $this->credentialResolver->resolve(
            $tenant,
            'WhatsApp',
            (array) config('whatsapp'),
            [
                'phone_number_id' => 'whatsapp_phone_number_id',
                'access_token' => 'whatsapp_access_token',
                'verify_token' => 'whatsapp_verify_token',
                'app_secret' => 'whatsapp_app_secret',
                'api_version' => 'whatsapp_api_version',
            ],
            [$credentialKey],
        );
        $value = $config[$credentialKey] ?? null;

        return $value === null ? null : (string) $value;
    }
}
