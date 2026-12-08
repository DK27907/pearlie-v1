<?php

namespace App\Services;

use App\Exceptions\AppointmentLifecycleException;
use App\Exceptions\MissingProviderCredentialsException;
use App\Models\AppointmentRequest;
use App\Models\Conversation;
use App\Models\Hospital;
use App\Models\Patient;
use App\Models\Receipt;
use App\Models\Service;
use App\Models\SlotHold;
use App\Models\User;
use App\Services\Chat\ChatResponse;
use App\Support\CacheLockRunner;
use App\Support\DateParser;
use App\Support\FuzzyMatcher;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class BookingChatService
{
    private const STATE_IDLE = 'IDLE';

    private const STATE_IDENTIFYING = 'IDENTIFYING';

    private const STATE_COLLECTING = 'COLLECTING';

    private const STATE_CONFIRMING = 'CONFIRMING';

    private const STATE_PAYMENT_CHOICE = 'PAYMENT_CHOICE';

    private const STATE_PAYMENT_PENDING = 'PAYMENT_PENDING';

    private const STATE_COMPLETED = 'COMPLETED';

    private const STATE_CANCELLED = 'CANCELLED';

    private const STATE_LIFECYCLE_SELECT = 'LIFECYCLE_SELECT';

    private const STATE_LIFECYCLE_CANCEL_CONFIRM = 'LIFECYCLE_CANCEL_CONFIRM';

    private const STATE_LIFECYCLE_RESCHEDULE_DATE = 'LIFECYCLE_RESCHEDULE_DATE';

    private const STATE_LIFECYCLE_RESCHEDULE_TIME = 'LIFECYCLE_RESCHEDULE_TIME';

    private const STATE_LIFECYCLE_RESCHEDULE_CONFIRM = 'LIFECYCLE_RESCHEDULE_CONFIRM';

    /**
     * @var array<string, string>
     */
    private const FIELD_PROMPTS = [
        'service_id' => 'What service do you need?',
        'date' => 'Choose an available date from the list below.',
        'patient_name' => 'What is your full name?',
        'patient_phone' => 'What Kenyan mobile number should we use?',
        'doctor_id' => 'Which doctor would you prefer?',
        'time' => 'Choose an available time from the list below.',
    ];

    private const SWAHILI_FIELD_PROMPTS = [
        'service_id' => 'Unahitaji huduma gani?',
        'date' => 'Tafadhali chagua tarehe inayopatikana kwenye orodha iliyo hapa chini.',
        'patient_name' => 'Jina lako kamili ni nani?',
        'patient_phone' => 'Tutumie nambari gani ya simu ya Kenya?',
        'doctor_id' => 'Ungependa kumwona daktari gani?',
        'time' => 'Tafadhali chagua muda unaopatikana kwenye orodha iliyo hapa chini.',
    ];

    private const LANGUAGE_ENGLISH = 'en';

    private const LANGUAGE_SWAHILI = 'sw';

    private const SESSION_TIMEOUT_MINUTES = 1;

    public function __construct(
        private readonly DoctorAvailabilityService $availability,
        private readonly MpesaService $mpesa,
        private readonly PearlieServiceV2 $assistant,
        private readonly KnowledgeBaseService $knowledgeBase,
        private readonly AppointmentPolicyService $appointmentPolicy,
        private readonly AppointmentLifecycleService $appointmentLifecycle,
        private readonly ChatLanguageDetector $languageDetector,
        private readonly AppointmentFollowUpService $appointmentFollowUps,
        private readonly SmsService $sms,
    ) {}

    /**
     * @param  array{service_id: int, doctor_id: int, date: string, time: string, patient_name: string, phone: string, payment_override?: ?string, session_id?: string}  $data
     */
    public function createBookingFromData(Hospital $hospital, array $data): AppointmentRequest
    {
        $currentHospital = hospital();
        if (! $currentHospital instanceof Hospital || (int) $currentHospital->id !== (int) $hospital->id) {
            throw new RuntimeException('The active hospital context does not match this walk-in booking.');
        }

        $service = Service::withoutGlobalScope('hospital')
            ->where('hospital_id', $hospital->id)
            ->whereKey($data['service_id'])
            ->where('is_active', true)
            ->firstOrFail();
        $eligibleDoctor = $this->availability
            ->getInHospitalDoctorsForService($hospital, (int) $service->id)
            ->firstWhere('id', (int) $data['doctor_id']);

        if (! $eligibleDoctor) {
            throw ValidationException::withMessages([
                'doctor_id' => 'Select an in-hospital doctor who offers this service.',
            ]);
        }

        $paymentMode = $data['payment_override'] ?? $hospital->bookingPaymentMode();
        if (! in_array($paymentMode, Hospital::BOOKING_PAYMENT_MODES, true)) {
            throw ValidationException::withMessages([
                'payment_override' => 'Select a valid payment option.',
            ]);
        }
        if ((float) $service->price <= 0) {
            $paymentMode = Hospital::BOOKING_PAYMENT_MODE_NONE;
        }
        if ($paymentMode === Hospital::BOOKING_PAYMENT_MODE_MPESA && ! $hospital->hasFeature('mpesa')) {
            throw ValidationException::withMessages([
                'payment_override' => 'M-Pesa is not enabled for this hospital plan. Choose cash or no payment.',
            ]);
        }

        $appointment = DB::transaction(function () use ($data, $hospital, $service, $paymentMode): AppointmentRequest {
            $appointment = $this->availability->bookAppointment(
                $data['date'],
                $data['time'],
                [
                    'name' => $data['patient_name'],
                    'phone' => $data['phone'],
                    'email' => null,
                    'reason' => $service->name,
                    'raw_message' => 'Walk-in booking created by hospital staff.',
                    'session_id' => $data['session_id'] ?? 'walk-in:'.Str::uuid(),
                    'booking_source' => 'walk-in',
                ],
                (int) $data['doctor_id'],
                $service,
            );

            if (! $appointment) {
                throw ValidationException::withMessages([
                    'time' => 'This slot is no longer available. Choose another free slot.',
                ]);
            }

            $amount = (float) ($appointment->payment_amount ?? $service->price);
            $appointment->forceFill([
                'status' => AppointmentRequest::STATUS_CONFIRMED,
                'status_updated_at' => now(),
                'payment_status' => $paymentMode === Hospital::BOOKING_PAYMENT_MODE_NONE ? 'not_required' : 'pending',
                'payment_method' => $paymentMode === Hospital::BOOKING_PAYMENT_MODE_NONE ? null : $paymentMode,
                'payment_due_at' => $paymentMode === Hospital::BOOKING_PAYMENT_MODE_NONE ? null : 'at_hospital',
                'payment_amount' => $paymentMode === Hospital::BOOKING_PAYMENT_MODE_NONE ? 0 : $amount,
                'feedback_identity_hash' => $this->appointmentFollowUps->identityHash(
                    $hospital,
                    'whatsapp',
                    (string) $data['phone'],
                ),
            ])->save();

            if ($paymentMode !== Hospital::BOOKING_PAYMENT_MODE_MPESA) {
                SlotHold::query()
                    ->where('hospital_id', $appointment->hospital_id)
                    ->where('appointment_request_id', $appointment->id)
                    ->delete();
            }

            return $appointment;
        });

        if ($paymentMode === Hospital::BOOKING_PAYMENT_MODE_MPESA) {
            $this->mpesa->initiateStkPush($appointment);
        }

        return $appointment->fresh();
    }

    public function handle(
        string $channelId,
        string $message,
        string $channel = 'web',
        ?string $profileIdentity = null,
    ): ChatResponse {
        $hospital = hospital();
        if (! $hospital instanceof Hospital) {
            throw new RuntimeException('A hospital context is required to process a booking conversation.');
        }

        $sessionId = $this->sessionId($channelId, $channel);

        return CacheLockRunner::run(
            Cache::lock($this->sessionLockKey($hospital, $channel, $sessionId), 120),
            10,
            fn (): ChatResponse => $this->handleWithinSessionLock(
                $channelId,
                $sessionId,
                $message,
                $channel,
                $hospital,
                $profileIdentity ?? $channelId,
            ),
        );
    }

    public function appendReceiptLink(AppointmentRequest $appointment, Receipt $receipt): void
    {
        if (! is_string($appointment->session_id) || $appointment->session_id === '') {
            return;
        }

        $conversationExists = Conversation::withoutGlobalScopes()
            ->where('hospital_id', $appointment->hospital_id)
            ->where('session_id', $appointment->session_id)
            ->where('channel', 'web')
            ->exists();
        if (! $conversationExists) {
            return;
        }

        $receiptMessage = Conversation::withoutGlobalScopes()
            ->where('hospital_id', $appointment->hospital_id)
            ->where('session_id', $appointment->session_id)
            ->where('channel', 'web')
            ->where('chat_state->system_event', 'payment_receipt')
            ->where('chat_state->appointment_id', $appointment->id)
            ->latest('id')
            ->first();
        $downloadLink = '[Download Receipt (PDF)]('.$receipt->signedDownloadUrl().')';

        if ($receiptMessage) {
            $response = (string) $receiptMessage->ai_response;
            if (! str_contains($response, $downloadLink)) {
                $receiptMessage->forceFill([
                    'ai_response' => rtrim($response)."\n".$downloadLink,
                ])->save();
            }

            return;
        }

        Conversation::withoutGlobalScopes()->forceCreate([
            'hospital_id' => $appointment->hospital_id,
            'session_id' => $appointment->session_id,
            'user_message' => '',
            'ai_response' => 'Your receipt is ready: '.$downloadLink,
            'confidence_score' => 1.0,
            'channel' => 'web',
            'chat_state' => [
                'system_event' => 'receipt_ready',
                'appointment_id' => $appointment->id,
            ],
            'chat_state_updated_at' => now(),
        ]);
    }

    private function handleWithinSessionLock(
        string $channelId,
        string $sessionId,
        string $message,
        string $channel,
        Hospital $hospital,
        string $profileIdentity,
    ): ChatResponse {
        $latestConversation = $this->latestStateConversation($sessionId, $channel);
        $previousState = $latestConversation && is_array($latestConversation->chat_state)
            ? $this->validatedState($latestConversation->chat_state, $channelId, $channel)
            : $this->emptyState();

        $message = $this->normalizeInteractiveSelection($message, $previousState);
        $isRebookingReply = $previousState['state'] === self::STATE_IDLE
            && filled($previousState['offered_service_id'] ?? null)
            && in_array($message, ['yes', 'no'], true);
        $sessionExpired = ! $isRebookingReply && $this->conversationHasExpired($latestConversation);
        $state = $sessionExpired
            ? $this->emptyState(
                language: $previousState['language'],
                stateVersion: $previousState['state_version'],
            )
            : $this->reconcilePaymentState($previousState);
        $patient = $this->rememberPatient($profileIdentity, $channel, $message, $state);
        $patientWasReturning = $patient->exists && $patient->last_interaction_at !== null;
        $patientName = $this->extractIntroducedName($message);
        if ($patientName !== null && blank($patient->name)) {
            $patient->name = $patientName;
        }
        $state['language'] = $this->resolveReplyLanguage($message, $state);
        if ($patientWasReturning && ! $this->languageDetector->hasConfidentLanguageSignal($message)) {
            $state['language'] = $patient->preferred_language;
        }
        $patient->forceFill([
            'preferred_language' => $state['language'],
            'last_interaction_at' => now(),
        ])->save();

        $feedbackResponse = $this->appointmentFollowUps->captureReply(
            $hospital,
            $channel,
            $profileIdentity,
            $message,
        );
        if ($feedbackResponse !== null) {
            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $feedbackResponse,
                $state,
                source: 'appointment_feedback',
            );
        }

        if ($sessionExpired || in_array($state['state'], [
            self::STATE_IDLE,
            self::STATE_COMPLETED,
            self::STATE_CANCELLED,
        ], true)) {
            $reminderResponse = $this->handleReminderReply(
                $sessionId,
                $channel,
                $message,
                $hospital,
                $profileIdentity,
                $state,
            );
            if ($reminderResponse !== null) {
                return $reminderResponse;
            }
        }

        if ($sessionExpired) {
            $state = $this->emptyState(
                language: $state['language'],
                stateVersion: $previousState['state_version'],
            );
            $greeting = $this->patientGreeting(
                $sessionId,
                $hospital,
                $state['language'],
                $patient,
                $patientWasReturning,
                $state,
            );

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $greeting['message'],
                $state,
                source: 'session_timeout',
                quickReplies: $greeting['quickReplies'],
            );
        }

        if (preg_match('/^__service_page:(\d{1,4})__$/', $message, $matches) === 1
            && $state['state'] === self::STATE_COLLECTING
            && ! filled($state['service_id'] ?? null)
        ) {
            $offset = min(1000, (int) $matches[1]);
            $quickReplies = $this->serviceQuickReplies($hospital, $state['language'], $offset);
            $message = $state['language'] === self::LANGUAGE_SWAHILI ? 'Huduma zaidi' : 'More services';

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $this->servicePrompt($hospital, $state['language']),
                $state,
                quickReplies: $quickReplies,
            );
        }

        if (preg_match('/^__service:(\d{1,10})__$/', $message, $matches) === 1
            && $state['state'] === self::STATE_COLLECTING
            && ! filled($state['service_id'] ?? null)
        ) {
            $service = $hospital->services()
                ->where('hospital_id', $hospital->id)
                ->active()
                ->whereKey((int) $matches[1])
                ->first();
            if ($service === null) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $state['language'] === self::LANGUAGE_SWAHILI ? 'Huduma iliyochaguliwa' : 'Selected service',
                    $this->servicePrompt($hospital, $state['language']),
                    $state,
                    source: 'quick_reply_invalid',
                    quickReplies: $this->serviceQuickReplies($hospital, $state['language']),
                );
            }

            $message = $service->name;
        }

        if (preg_match('/^__doctor:(\d{1,10})__$/', $message, $matches) === 1
            && $state['state'] === self::STATE_COLLECTING
            && filled($state['service_id'] ?? null)
            && ! filled($state['doctor_id'] ?? null)
        ) {
            $doctor = $this->eligibleDoctors(
                $hospital,
                $this->serviceById((int) $state['service_id'], $hospital),
            )->firstWhere('id', (int) $matches[1]);
            if ($doctor === null) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $state['language'] === self::LANGUAGE_SWAHILI ? 'Daktari aliyechaguliwa' : 'Selected doctor',
                    $this->doctorPrompt($state, $hospital),
                    $state,
                    source: 'quick_reply_invalid',
                    quickReplies: $this->doctorQuickReplies($state, $hospital),
                );
            }

            $message = $doctor->name;
        }

        if (($previousState['state'] ?? self::STATE_IDLE) === self::STATE_PAYMENT_PENDING
            && in_array($state['state'], [self::STATE_COMPLETED, self::STATE_CANCELLED], true)
        ) {
            $callbackResponse = $state['state'] === self::STATE_COMPLETED
                ? ($state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Malipo yamepokelewa. Miadi yako imesasishwa.'
                    : 'Payment received. Your appointment has been updated.')
                : ($state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Malipo hayakukamilika na miadi imeghairiwa.'
                    : 'The payment was not completed and the booking has been cancelled.');

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $callbackResponse,
                $state,
                $state['appointment_id'],
            );
        }

        if (in_array($state['state'], [self::STATE_COMPLETED, self::STATE_CANCELLED], true)) {
            $state = $this->emptyState(
                language: $state['language'],
                stateVersion: $state['state_version'],
            );
        }

        if (trim($message) === '') {
            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Tafadhali andika ujumbe ili niweze kukusaidia.'
                    : 'Please type a message so I can help.',
                $state,
            );
        }

        if (preg_match('/[\pL\pN]/u', $message) !== 1) {
            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Tafadhali tuma swali kwa maneno ili niweze kukusaidia.'
                    : 'Please send a question using words so I can help.',
                $state,
                source: 'clarification',
            );
        }

        if ($this->knowledgeBase->isEmergencyQuery($message)) {
            $emergencyPhone = $hospital->emergency_phone ?: '999';
            $emergencyResponse = $state['language'] === self::LANGUAGE_SWAHILI
                ? sprintf(
                    'Hii inaonekana kuwa dharura. Tafadhali piga simu %s au nenda kwenye chumba cha dharura kilicho karibu mara moja. Ninaitaarifu timu yetu ya matibabu.',
                    $emergencyPhone,
                )
                : sprintf(
                    'This sounds like an emergency. Please call %s or go to the nearest emergency room immediately. I am also alerting our medical team.',
                    $emergencyPhone,
                );

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $emergencyResponse,
                $state,
                source: 'emergency',
                escalated: true,
                beforePersist: fn () => app(EscalationService::class)->createEscalation(
                    $sessionId,
                    $message,
                    $emergencyResponse,
                    isUrgent: true,
                ),
            );
        }

        if ($this->isInsuranceQuestion($message)) {
            $provider = $this->extractInsuranceProvider($message);
            if ($provider === null) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Tafadhali niambie jina la bima unayoulizia.'
                        : 'Which insurance provider are you asking about?',
                    $state,
                    source: 'insurance_clarification',
                );
            }

            if ($this->knowledgeBase->acceptsInsurance($hospital, $provider)) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    sprintf(
                        '%s is listed in %s insurance information as accepted. Please confirm your current coverage and eligibility with the billing team.',
                        $provider,
                        $hospital->name,
                    ),
                    $state,
                    source: 'insurance_information',
                );
            }

            $insuranceResponse = sprintf(
                'I am not sure if %s accepts %s. I have alerted the billing team to confirm and get back to you.',
                $hospital->name,
                $provider,
            );

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $insuranceResponse,
                $state,
                source: 'insurance_escalation',
                escalated: true,
                beforePersist: fn () => app(EscalationService::class)->createEscalation(
                    $sessionId,
                    sprintf('Billing verification request for %s: %s', $provider, $message),
                    $insuranceResponse,
                ),
            );
        }

        $intent = $this->extractIntent($message, (string) $state['state']);
        if ($intent === 'other'
            && $this->isServiceInquiry($message)
            && $this->extractService($message, $hospital) !== null
        ) {
            $intent = 'services';
        }

        if (filled($state['offered_service_id'] ?? null)
            && ! in_array($intent, ['yes', 'no'], true)
        ) {
            $state['offered_service_id'] = null;
        }

        if ($this->isCorrectionMessage($message)) {
            $state = $this->emptyState(
                language: $state['language'],
                stateVersion: $state['state_version'],
            );

            return $this->delegateToAssistant($sessionId, $channel, $message, $state, $patient);
        }

        if ($state['state'] === self::STATE_IDLE && $this->isSelfIntroduction($message)) {
            $this->assistant->clearPendingEscalation($sessionId);
            $state = $this->emptyState(
                language: $state['language'],
                stateVersion: $state['state_version'],
            );
            $greeting = $this->patientGreeting(
                $sessionId,
                $hospital,
                $state['language'],
                $patient,
                $patientWasReturning,
                $state,
            );

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $greeting['message'],
                $state,
                source: 'hospital_greeting',
                quickReplies: $greeting['quickReplies'],
                interactiveType: $greeting['quickReplies'] === [] ? null : 'buttons',
            );
        }

        if ($this->isAwaitingBookingDateOrTime($state)
            && $this->isBookingCancellationMessage($message, $intent)
        ) {
            $this->assistant->clearPendingEscalation($sessionId);
            $state = $this->emptyState(
                language: $state['language'],
                stateVersion: $state['state_version'],
            );

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                "No problem! I've cancelled that. What else can I help you with?",
                $state,
                source: 'booking_cancelled',
            );
        }

        if ($this->isFaqTopicChangeDuringCollection($message, $intent, $state)) {
            $activeServiceId = filled($state['service_id'] ?? null)
                ? (int) $state['service_id']
                : null;
            $requestedService = $intent === 'services'
                ? $this->serviceForInquiry($message, $hospital)
                : null;
            $matchingServices = $intent === 'services' && $requestedService === null
                ? $this->servicesForInquiry($message, $hospital)
                : new Collection;
            $serviceId = $requestedService?->id
                ?? ($matchingServices->isNotEmpty() ? null : $activeServiceId);
            $serviceName = $serviceId !== null
                ? $hospital->services()->whereKey($serviceId)->value('name')
                : null;
            if ($intent === 'services') {
                if ($requestedService !== null) {
                    $faqResponse = $this->serviceInquiryResponse(
                        $requestedService,
                        $hospital,
                        $state['language'],
                        $this->knowledgeBase->search($message),
                    );
                } elseif ($matchingServices->isNotEmpty()) {
                    $faqResponse = $this->serviceOptionsInquiryResponse(
                        $matchingServices,
                        $hospital,
                        $state['language'],
                    );
                } elseif ($this->isGeneralServiceCatalogQuestion($message, $hospital)) {
                    $faqResponse = $this->serviceCatalogResponse($hospital, $state['language']);
                } else {
                    $faqResponse = $this->knowledgeBase->search($message)
                        ?? $this->serviceClarificationResponse($message, $hospital, $state['language']);
                }
            } else {
                $faqResponse = $intent === 'doctors' && $this->isDoctorScheduleQuestion($message)
                    ? $this->doctorWeeklyScheduleResponse(
                        $hospital,
                        $this->doctorsMatchingIntent($hospital, $message),
                        $state['language'],
                    )
                    : $this->knowledgeBase->search($message);
            }
            if ($faqResponse === null && $intent === 'location' && filled($hospital->address)) {
                $faqResponse = $state['language'] === self::LANGUAGE_SWAHILI
                    ? $hospital->name.' iko katika '.$hospital->address.'.'
                    : $hospital->name.' is located at '.$hospital->address.'.';
            }

            $faqResponse ??= $state['language'] === self::LANGUAGE_SWAHILI
                ? 'Samahani, sina taarifa hiyo iliyothibitishwa kwa sasa. Tafadhali eleza zaidi au wasiliana na hospitali.'
                : 'Sorry, I do not have that information available right now. Please tell me more or contact the hospital.';

            $state = $this->emptyState(
                language: $state['language'],
                stateVersion: $state['state_version'],
            );
            $state['offered_service_id'] = $serviceId;
            if ($intent === 'services'
                && ($requestedService !== null || $matchingServices->isNotEmpty())
            ) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $faqResponse,
                    $state,
                    source: 'topic_change',
                    quickReplies: $this->yesNoQuickReplies($state['language']),
                    interactiveType: 'buttons',
                );
            }

            $nudge = $state['language'] === self::LANGUAGE_SWAHILI
                ? 'Kwa njia, bado ungependa kuweka miadi ya '.($serviceName ?: 'huduma yako').', au nikusaidie na swali hili jipya?'
                : 'By the way, would you still like to book '.($serviceName ?: 'your appointment').', or can I help with your new question?';

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                trim($faqResponse.' '.$nudge),
                $state,
                source: 'topic_change',
                quickReplies: $intent === 'services'
                    && $this->isGeneralServiceCatalogQuestion($message, $hospital)
                    ? $this->serviceQuickReplies($hospital, $state['language'])
                    : $this->yesNoQuickReplies($state['language']),
                interactiveType: $intent === 'services'
                    && $this->isGeneralServiceCatalogQuestion($message, $hospital)
                    ? null
                    : 'buttons',
            );
        }

        if ($this->isAwaitingBookingDateOrTime($state)
            && DateParser::parse($message) === null
            && $this->isQuestionLikeMessage($message)
        ) {
            $serviceId = filled($state['service_id'] ?? null)
                ? (int) $state['service_id']
                : null;
            $serviceName = $serviceId !== null
                ? $hospital->services()->whereKey($serviceId)->value('name')
                : null;
            $state = $this->emptyState(
                language: $state['language'],
                stateVersion: $state['state_version'],
            );
            $state['offered_service_id'] = $serviceId;

            if (! in_array($intent, ['greeting', 'social', 'thanks', 'out_of_scope'], true)) {
                $followUpMessage = $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Kwa njia, bado ungependa kuendelea na miadi ya '.($serviceName ?: 'huduma hiyo').'?'
                    : 'By the way, would you still like to continue booking '.($serviceName ?: 'that service').'?';

                return $this->delegateToAssistant(
                    $sessionId,
                    $channel,
                    $message,
                    $state,
                    $patient,
                    $followUpMessage,
                );
            }
        }

        if ($this->isServiceInquiry($message)
            && ! $this->containsBookingKeyword($message)
            && ! in_array($intent, ['doctors', 'services'], true)
        ) {
            $service = $this->extractService($message, $hospital);

            if ($service !== null) {
                $state['offered_service_id'] = $service->id;

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $this->serviceInquiryResponse($service, $hospital, $state['language']),
                    $state,
                    source: 'hospital_services',
                    quickReplies: $this->yesNoQuickReplies($state['language']),
                    interactiveType: 'buttons',
                );
            }

            $knowledgeAnswer = $this->knowledgeBase->search($message);
            if ($knowledgeAnswer !== null) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $knowledgeAnswer,
                    $state,
                    source: 'knowledge_base',
                );
            }

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $this->serviceClarificationResponse($message, $hospital, $state['language']),
                $state,
                source: 'clarification',
            );
        }

        if ($state['state'] === self::STATE_IDLE && $this->isVagueServiceRequest($message)) {
            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $this->serviceClarificationResponse($message, $hospital, $state['language']),
                $state,
                source: 'clarification',
            );
        }

        if (in_array($state['state'], [
            self::STATE_LIFECYCLE_SELECT,
            self::STATE_LIFECYCLE_CANCEL_CONFIRM,
            self::STATE_LIFECYCLE_RESCHEDULE_DATE,
            self::STATE_LIFECYCLE_RESCHEDULE_TIME,
            self::STATE_LIFECYCLE_RESCHEDULE_CONFIRM,
        ], true)) {
            return $this->handleAppointmentLifecycleState(
                $channelId,
                $sessionId,
                $channel,
                $message,
                $hospital,
                $state,
            );
        }

        if (in_array($intent, ['cancel_appointment', 'reschedule_appointment'], true)) {
            return $this->beginAppointmentLifecycle(
                $channelId,
                $sessionId,
                $channel,
                $message,
                $hospital,
                $state,
                $intent === 'cancel_appointment' ? 'cancel' : 'reschedule',
            );
        }

        if ($state['state'] === self::STATE_PAYMENT_PENDING) {
            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Ombi lako la miadi linasubiri uthibitisho wa malipo ya M-Pesa.'
                    : 'Your booking is waiting for the M-Pesa payment callback.',
                $state,
                $state['appointment_id'],
                true,
            );
        }

        if ($state['state'] === self::STATE_PAYMENT_CHOICE) {
            if ($hospital->bookingPaymentMode() !== Hospital::BOOKING_PAYMENT_MODE_MPESA) {
                return $this->confirmBooking($sessionId, $channel, $message, $hospital, $state, profileIdentity: $profileIdentity);
            }

            $lowerMessage = mb_strtolower($message);
            $paymentMethod = preg_match('/\b(cash|at the hospital|at hospital|pay later|later|hospitalini|lipa hospitalini)\b/u', $lowerMessage) === 1
                ? 'cash'
                : (preg_match('/\b(mpesa|m-pesa|pay now|online|lipa sasa)\b/u', $lowerMessage) === 1
                    ? 'mpesa'
                    : null);

            if ($paymentMethod === null) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    'Please choose “Pay now via M-Pesa” or “Pay at the hospital”.',
                    $state,
                );
            }

            return $this->confirmBooking(
                $sessionId,
                $channel,
                $message,
                $hospital,
                $state,
                $paymentMethod,
                $profileIdentity,
            );
        }

        if ($intent === 'reset') {
            $state = $this->emptyState(
                language: $state['language'],
                stateVersion: $state['state_version'],
            );

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Taarifa za miadi zimefutwa. Ungependa nikusaidie nini?'
                    : 'Your booking details have been cleared. What would you like help with?',
                $state,
                source: 'booking_reset',
            );
        }

        if ($intent === 'cancel') {
            $state = $this->emptyState(
                self::STATE_CANCELLED,
                $state['language'],
                $state['state_version'],
            );

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Miadi yako imeghairiwa.'
                    : 'Your booking has been cancelled.',
                $state,
            );
        }

        if (in_array($state['state'], [self::STATE_COLLECTING, self::STATE_CONFIRMING], true)
            && (
                ($intent === 'book'
                    && $this->isPlainBookingIntent($message)
                    && (
                        $state['state'] === self::STATE_CONFIRMING
                        || filled($state['service_id'])
                        || filled($state['date'])
                    ))
                || preg_match('/^\s*miadi\s*[?!.]*\s*$/iu', $message) === 1
            )
        ) {
            $this->assistant->clearPendingEscalation($sessionId);
            $state = $this->emptyState(
                language: $state['language'],
                stateVersion: $state['state_version'],
            );
            $isSwahili = $state['language'] === self::LANGUAGE_SWAHILI;

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $isSwahili
                    ? 'Tuanze upya. Unahitaji huduma gani?'
                    : "Let's start over. What service do you need?",
                $state,
                source: 'booking_reset',
            );
        }

        if ($intent === 'book') {
            $state['escalation_pending'] = false;
            $state['pending_escalation_message'] = null;
            $state['unrecognized_message_count'] = 0;
        }

        if (in_array($state['state'], [
            self::STATE_IDENTIFYING,
            self::STATE_COLLECTING,
            self::STATE_CONFIRMING,
        ], true)) {
            $this->assistant->clearPendingEscalation($sessionId);
        }

        if (($state['escalation_pending'] ?? false) && $this->extractPhone($message) !== null) {
            $escalationPhone = $this->extractPhone($message);
            $pendingMessage = (string) ($state['pending_escalation_message'] ?? $message);
            $escalationResponse = $state['language'] === self::LANGUAGE_SWAHILI
                ? sprintf('Asante. Ombi lako limetumwa kwa timu ya %s. Ninakuunganisha na mhudumu wa afya; mtu atawasiliana nawe hivi karibuni.', $hospital->name)
                : sprintf(
                    "Thank you. Your request has been passed to the %s team. I'm connecting you to a health worker now; someone will reach out shortly.",
                    $hospital->name,
                );
            $state['patient_phone'] ??= $escalationPhone;
            $state['escalation_pending'] = false;
            $state['pending_escalation_message'] = null;
            $state['unrecognized_message_count'] = 0;

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $escalationResponse,
                $state,
                source: 'human_escalation',
                escalated: true,
                beforePersist: fn () => app(EscalationService::class)->createEscalation(
                    $sessionId,
                    $pendingMessage,
                    $escalationResponse,
                    $escalationPhone,
                ),
            );
        }

        if ($intent === 'escalation') {
            return $this->handleExplicitHumanRequest($sessionId, $channel, $message, $state, $hospital);
        }

        if ($intent === 'continue_booking' && ! empty($state['state']) && $state['state'] !== self::STATE_IDLE) {
            $state['escalation_pending'] = false;
            $state['pending_escalation_message'] = null;
            $state['unrecognized_message_count'] = 0;

            $dateWasRequested = $state['state'] === self::STATE_COLLECTING
                && $this->nextMissingField($state) === 'date';

            return $this->advanceState(
                $sessionId,
                $channel,
                $message,
                $hospital,
                $state,
                $dateWasRequested,
                $intent,
            );
        }

        // Handle yes/no clarification before delegating to assistant
        // This prevents "yes" or "no" in IDLE state from triggering escalation
        // But skip this check if in CONFIRMING state (handled specially below)
        if (in_array($intent, ['yes', 'no'], true) && $state['state'] !== self::STATE_CONFIRMING) {
            if ($state['state'] === self::STATE_IDLE && $intent === 'yes') {
                $offeredService = filled($state['offered_service_id'] ?? null)
                    ? $hospital->services()
                        ->active()
                        ->whereKey((int) $state['offered_service_id'])
                        ->first()
                    : null;

                if ($offeredService !== null) {
                    $bookingState = $this->emptyState(
                        language: $state['language'],
                        stateVersion: $state['state_version'],
                    );
                    $bookingState['state'] = self::STATE_IDENTIFYING;
                    $bookingState['service_id'] = $offeredService->id;
                    if ($channel === 'whatsapp') {
                        $bookingState['patient_phone'] = substr($sessionId, strlen('whatsapp:'));
                    }

                    return $this->advanceState(
                        $sessionId,
                        $channel,
                        $message,
                        $hospital,
                        $bookingState,
                        intent: $intent,
                    );
                }

                $state = $this->emptyState(
                    language: $state['language'],
                    stateVersion: $state['state_version'],
                );
                $state['state'] = self::STATE_COLLECTING;

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Sawa! Ungependa kuweka miadi ya huduma gani?'
                        : 'Great! What service would you like to book?',
                    $state,
                );
            }

            if ($state['state'] === self::STATE_IDLE && $intent === 'no') {
                $state = $this->emptyState(
                    language: $state['language'],
                    stateVersion: $state['state_version'],
                );
            }

            $response = $state['state'] === self::STATE_COLLECTING
                ? $this->promptForNextField($state, $hospital, $message, $sessionId, $channel)
                : ($state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Sawa, hakuna tatizo. Naweza kukusaidia nini kingine?'
                    : 'No problem. What else can I help you with?');

            return $this->respond($sessionId, $channel, $message, $response, $state, source: 'clarification');
        }

        if ($state['state'] === self::STATE_IDLE
            && $intent === 'other'
            && $this->isLowSignalInput($message)
        ) {
            $state['unrecognized_message_count'] = min(
                3,
                (int) ($state['unrecognized_message_count'] ?? 0) + 1,
            );

            if ($state['unrecognized_message_count'] >= 3) {
                $language = $state['language'];
                $state = $this->emptyState(
                    language: $language,
                    stateVersion: $state['state_version'],
                );

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $this->recoveryMenuPrompt($state),
                    $state,
                    source: 'booking_recovery',
                );
            }

            $response = $state['language'] === self::LANGUAGE_SWAHILI
                ? ($state['unrecognized_message_count'] === 1
                    ? 'Samahani, sikuelewa vizuri. Ungependa kuweka miadi, au una swali kuhusu huduma zetu?'
                    : 'Bado sijakuelewa vizuri. Unaweza kusema "weka miadi" au kuniuliza kuhusu huduma, daktari, au eneo la hospitali.')
                : ($state['unrecognized_message_count'] === 1
                    ? "I didn't quite catch that. Are you looking to book an appointment, or do you have a question about our services?"
                    : "I'm still not sure I understood. You can say 'book an appointment' or ask me about a hospital service, doctor, or location.");

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $response,
                $state,
                source: 'clarification',
            );
        }

        if ($intent === 'other'
            && $state['state'] === self::STATE_IDLE
            && $this->assistant->shouldEscalateMessage($message, $sessionId)
            && ! $this->containsBookingKeyword($message)
            && ! $this->containsEscalationPhrase($message)
            && $this->extractService($message, $hospital) === null
        ) {
            return $this->delegateToAssistant($sessionId, $channel, $message, $state, $patient);
        }

        if ($intent === 'pricing') {
            $response = $state['language'] === self::LANGUAGE_SWAHILI
                ? sprintf(
                    'Kwa bei za sasa, wasiliana na %s kwa %s. Pia naweza kukusaidia kuweka miadi.',
                    $hospital->name,
                    $hospital->phone ?: 'namba ya mawasiliano ya hospitali',
                )
                : sprintf(
                    'For current service prices, please contact %s%s. I can also help you book an appointment.',
                    $hospital->name,
                    $hospital->phone ? ' at '.$hospital->phone : '',
                );

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $response,
                $state,
            );
        }

        $isNameForActiveBooking = $state['state'] === self::STATE_COLLECTING
            && $this->extractName($message) !== null;

        if ($intent === 'greeting' && ! $isNameForActiveBooking) {
            if ($this->recentAssistantGreeting($latestConversation) && ! $patientWasReturning) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Niko hapa kukusaidia. Ungependa kuuliza nini?'
                        : "I'm here to help. What would you like to know?",
                    $state,
                    source: 'greeting_acknowledgement',
                );
            }

            if ($state['state'] === self::STATE_COLLECTING) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $this->promptForNextField($state, $hospital, $message, $sessionId, $channel),
                    $state,
                    source: 'clarification',
                );
            }

            $greeting = $this->patientGreeting(
                $sessionId,
                $hospital,
                $state['language'],
                $patient,
                $patientWasReturning,
                $state,
            );

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $greeting['message'],
                $state,
                source: 'hospital_greeting',
                quickReplies: $greeting['quickReplies'],
                interactiveType: $greeting['quickReplies'] === [] ? null : 'buttons',
            );
        }

        if ($intent === 'social') {
            $isHowAreYou = preg_match('/\bhow\s+are\s+you\b/iu', $message) === 1;
            $response = $state['language'] === self::LANGUAGE_SWAHILI
                ? ($isHowAreYou
                    ? 'Niko vizuri, asante! Unajisikiaje leo?'
                    : 'Niko vizuri, asante! Niko hapa kukusaidia. Ungependa nikusaidie nini?')
                : ($isHowAreYou
                    ? "I'm doing well, Asante! How are you feeling today?"
                    : "I'm doing great, Asante! Ready to assist you. What can I do for you today?");

            return $this->respond($sessionId, $channel, $message, $response, $state, source: 'social');
        }

        if ($intent === 'thanks') {
            $response = $state['language'] === self::LANGUAGE_SWAHILI
                ? 'Karibu! Naweza kukusaidia na huduma au miadi.'
                : "You're welcome! I can help with hospital information or an appointment.";

            return $this->respond($sessionId, $channel, $message, $response, $state, source: 'acknowledgement');
        }

        if ($intent === 'services') {
            $requestedService = $this->serviceForInquiry($message, $hospital);

            if ($requestedService !== null) {
                $state['offered_service_id'] = $requestedService->id;
                $response = $this->serviceInquiryResponse(
                    $requestedService,
                    $hospital,
                    $state['language'],
                    $this->knowledgeBase->search($message),
                );

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $response,
                    $state,
                    source: 'hospital_services',
                    quickReplies: $this->yesNoQuickReplies($state['language']),
                    interactiveType: 'buttons',
                );
            }

            if (! $this->isGeneralServiceCatalogQuestion($message, $hospital)) {
                $knowledgeAnswer = $this->knowledgeBase->search($message);
                if ($knowledgeAnswer !== null) {
                    return $this->respond(
                        $sessionId,
                        $channel,
                        $message,
                        $knowledgeAnswer.' '.($state['language'] === self::LANGUAGE_SWAHILI
                            ? 'Je, ungependa kuweka miadi ya huduma hii?'
                            : 'Would you like help booking this service?'),
                        $state,
                        source: 'hospital_services',
                        quickReplies: $this->yesNoQuickReplies($state['language']),
                        interactiveType: 'buttons',
                    );
                }

                $matchingServices = $this->servicesForInquiry($message, $hospital);
                if ($matchingServices->isNotEmpty()) {
                    return $this->respond(
                        $sessionId,
                        $channel,
                        $message,
                        $this->serviceOptionsInquiryResponse($matchingServices, $hospital, $state['language']),
                        $state,
                        source: 'hospital_services',
                        quickReplies: $this->yesNoQuickReplies($state['language']),
                        interactiveType: 'buttons',
                    );
                }

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Sina taarifa zilizothibitishwa kuhusu huduma hiyo kwa sasa. Ungependa kuuliza kuhusu huduma maalum au kuweka miadi?'
                        : "I don't have confirmed details about that service right now. Would you like to ask about another specific service or book an appointment?",
                    $state,
                    source: 'service_clarification',
                );
            }

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $this->serviceCatalogResponse($hospital, $state['language']),
                $state,
                source: 'hospital_services',
                quickReplies: $this->serviceQuickReplies($hospital, $state['language']),
            );
        }

        if ($intent === 'doctors') {
            $asksAvailability = preg_match(
                '/\b(?:who|which)\s+(?:is\s+)?available\s+(?:today|tomorrow|on\s+[\pL\d-]+)/iu',
                $message,
            ) === 1;

            if ($asksAvailability && ($requestedDate = DateParser::parse($message)) !== null) {
                $availableDoctors = collect($this->availability->getAllDoctorsWithSlots(
                    $hospital,
                    $requestedDate->toDateString(),
                ))
                    ->filter(fn (array $doctorAvailability): bool => collect($doctorAvailability['slots'])->contains(true))
                    ->values();

                $response = $availableDoctors->isEmpty()
                    ? sprintf(
                        'I do not see any appointment slots listed as available at %s on %s. Please contact the hospital to confirm current availability.',
                        $hospital->name,
                        $requestedDate->format('l, j F Y'),
                    )
                    : sprintf(
                        'Doctors with appointment slots at %s on %s: %s.',
                        $hospital->name,
                        $requestedDate->format('l, j F Y'),
                        $availableDoctors
                            ->map(fn (array $doctorAvailability): string => $doctorAvailability['doctor']->name
                                .' ('.collect($doctorAvailability['slots'])->filter()->keys()->implode(', ').')')
                            ->implode(', '),
                    );

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $response,
                    $state,
                    source: 'hospital_doctor_availability',
                );
            }

            $listedDoctors = $hospital->doctors()
                ->where('is_active', true)
                ->orderBy('name')
                ->get();
            $doctors = $this->doctorsMatchingIntent($hospital, $message);
            $specialtyTerms = $this->specialtyTermsForMessage($message);

            if ($this->isDoctorScheduleQuestion($message)) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $this->doctorWeeklyScheduleResponse($hospital, $doctors, $state['language']),
                    $state,
                    source: 'hospital_doctor_availability',
                );
            }

            if ($doctors->isEmpty() && $specialtyTerms !== []) {
                if ($listedDoctors->isNotEmpty()) {
                    $doctorNames = $listedDoctors
                        ->map(fn (User $doctor): string => $doctor->name.(
                            filled($doctor->specialization) ? ' ('.$doctor->specialization.')' : ''
                        ))
                        ->implode(', ');
                    $response = $state['language'] === self::LANGUAGE_SWAHILI
                    ? sprintf(
                        'Sioni daktari wa taaluma hii aliyeorodheshwa mahususi katika %s. Madaktari walioorodheshwa sasa ni: %s. Tafadhali wasiliana na hospitali kuthibitisha huduma hii.',
                        $hospital->name,
                        $doctorNames,
                    )
                    : sprintf(
                        'I cannot confirm a doctor in this specialty from %s’s active staff listing. Currently listed doctors are: %s. Please contact the hospital to confirm this service.',
                        $hospital->name,
                        $doctorNames,
                    );

                    return $this->respond($sessionId, $channel, $message, $response, $state, source: 'hospital_doctors');
                }
            }

            $response = $doctors->isEmpty()
                ? sprintf(
                    $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Sikupata %s anayepatikana katika %s. Tafadhali wasiliana na hospitali kuthibitisha upatikanaji wa kliniki.'
                    : 'I could not find an active %s listed at %s. Please contact the hospital to confirm current clinic availability.',
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? ($specialtyTerms !== [] ? 'daktari wa taaluma hiyo' : 'daktari')
                        : ($specialtyTerms !== [] ? 'doctor in that specialty' : 'doctor'),
                    $hospital->name,
                )
                : sprintf(
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Madaktari walioorodheshwa%s: %s. Nijulishe ikiwa ungependa nikague muda wa miadi.'
                        : 'Doctors currently listed%s: %s. Tell me if you would like me to check appointment times.',
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? ($specialtyTerms !== [] ? ' wa taaluma hii' : ' katika '.$hospital->name)
                        : ($specialtyTerms !== [] ? ' for this specialty' : ' at '.$hospital->name),
                    $doctors->map(fn (User $doctor): string => $doctor->name.(
                        filled($doctor->specialization) ? ' ('.$doctor->specialization.')' : ''
                    ))->implode(', '),
                );

            return $this->respond($sessionId, $channel, $message, $response, $state, source: 'hospital_doctors');
        }

        if (in_array($intent, ['hours', 'location'], true)) {
            $knowledgeBaseAnswer = $this->knowledgeBase->search($message);
            if ($knowledgeBaseAnswer !== null) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $knowledgeBaseAnswer,
                    $state,
                    source: 'knowledge_base',
                );
            }
        }

        if (in_array($intent, ['hours', 'location', 'contact'], true)) {
            if ($intent === 'hours') {
                $businessHours = collect($hospital->business_hours ?? [])
                    ->map(function (mixed $hours, string $day) use ($state): ?string {
                        if (! is_array($hours)) {
                            return null;
                        }

                        if ($hours['closed'] ?? false) {
                            return ucfirst($day).': '.(
                                $state['language'] === self::LANGUAGE_SWAHILI ? 'imefungwa' : 'closed'
                            );
                        }

                        if (! filled($hours['open'] ?? null) || ! filled($hours['close'] ?? null)) {
                            return null;
                        }

                        return ucfirst($day).': '.$hours['open'].'-'.$hours['close'];
                    })
                    ->filter()
                    ->implode('; ');
                $outpatientHours = $businessHours !== ''
                    ? $businessHours
                    : ($hospital->hours_outpatient ?: (
                        $state['language'] === self::LANGUAGE_SWAHILI
                            ? 'Wasiliana na hospitali kuthibitisha'
                            : 'Please contact the hospital to confirm'
                    ));

                $response = sprintf(
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Saa za huduma za wagonjwa wa nje katika %s: %s. Saa za dharura: %s.'
                        : '%s outpatient hours: %s. Emergency hours: %s.',
                    $hospital->name,
                    $outpatientHours,
                    $hospital->hours_emergency ?: (
                        $state['language'] === self::LANGUAGE_SWAHILI
                            ? 'Wasiliana na hospitali kuthibitisha'
                            : 'Please contact the hospital to confirm'
                    ),
                );
            } elseif ($intent === 'location') {
                $response = $hospital->address
                    ? sprintf(
                        $state['language'] === self::LANGUAGE_SWAHILI
                            ? '%s iko katika %s.'
                            : '%s is located at %s.',
                        $hospital->name,
                        $hospital->address,
                    )
                    : sprintf(
                        $state['language'] === self::LANGUAGE_SWAHILI
                            ? 'Tafadhali wasiliana na %s kwa taarifa za eneo ilipo.'
                            : 'Please contact %s for its current location.',
                        $hospital->name,
                    );
            } else {
                $contacts = collect([
                    $hospital->phone ? ($state['language'] === self::LANGUAGE_SWAHILI ? 'Simu: ' : 'Phone: ').$hospital->phone : null,
                    $hospital->email ? ($state['language'] === self::LANGUAGE_SWAHILI ? 'Barua pepe: ' : 'Email: ').$hospital->email : null,
                    $hospital->website ? ($state['language'] === self::LANGUAGE_SWAHILI ? 'Tovuti: ' : 'Website: ').$hospital->website : null,
                ])->filter();
                $response = $contacts->isNotEmpty()
                    ? $contacts->implode('. ')
                    : sprintf(
                        $state['language'] === self::LANGUAGE_SWAHILI
                            ? 'Tafadhali wasiliana na %s kupitia njia zake za kawaida.'
                            : 'Please contact %s through its usual channels.',
                        $hospital->name,
                    );
            }

            return $this->respond($sessionId, $channel, $message, $response, $state, source: 'hospital_information');
        }

        if ($intent === 'out_of_scope') {
            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Sina uhakika kuhusu hilo, lakini naweza kukusaidia kuhusu huduma za hospitali, ratiba za madaktari au maelekezo. Ungependa kujua nini?'
                    : sprintf(
                        "I'm not sure about that, but I can help with %s services, appointments, and hospital information, including doctor schedules and directions. What would you like to know?",
                        $hospital->name,
                    ),
                $state,
            );
        }

        if ($intent === 'status') {
            $appointment = AppointmentRequest::query()
                ->where('session_id', $sessionId)
                ->latest('id')
                ->first();
            $response = $appointment
                ? sprintf(
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Ombi lako la mwisho la miadi lina hali ya %s. Hali ya malipo: %s.'
                        : 'Your latest appointment request is %s. Payment status: %s.',
                    str_replace('_', ' ', (string) $appointment->status),
                    str_replace('_', ' ', (string) $appointment->payment_status),
                )
                : ($state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Sikupata ombi la miadi kwenye mazungumzo haya bado. Naweza kukusaidia kuweka miadi.'
                    : 'I could not find an appointment request in this chat yet. I can help you book one.');

            return $this->respond($sessionId, $channel, $message, $response, $state, source: 'appointment_status');
        }

        if ($intent === 'help') {
            return $this->respond(
                $sessionId,
                $channel,
                $message,
                sprintf(
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Naweza kukusaidia kuhusu huduma za %s, taarifa za hospitali na kuweka miadi. Ili kuweka miadi, niambie huduma unayohitaji.'
                        : 'I can help with %s services, hospital information, and appointment bookings. To book, tell me the service you need.',
                    $hospital->name,
                ),
                $state,
            );
        }

        if (! $hospital->hasFeature('booking')
            && ($intent === 'book' || $state['state'] !== self::STATE_IDLE)
        ) {
            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Kuweka miadi mtandaoni hakujajumuishwa kwenye mpango wa hospitali hii. Tafadhali wasiliana na hospitali moja kwa moja kwa msaada.'
                    : 'Online appointment booking is not included in this hospital plan yet. Please contact the hospital directly for assistance.',
                $this->emptyState(
                    language: $state['language'],
                    stateVersion: $state['state_version'],
                ),
                source: 'subscription_feature_unavailable',
            );
        }

        if ($state['state'] === self::STATE_CONFIRMING) {
            if ($intent === 'yes') {
                return $this->confirmBooking($sessionId, $channel, $message, $hospital, $state, profileIdentity: $profileIdentity);
            }

            if ($intent === 'no') {
                $state = $this->emptyState(
                    language: $state['language'],
                    stateVersion: $state['state_version'],
                );

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Sawa, nimeghairi ombi hili la miadi.'
                        : "OK, I've cancelled this booking request.",
                    $state,
                );
            }

            $state = $this->mergeFields($state, $message, $hospital);

            return $this->advanceState($sessionId, $channel, $message, $hospital, $state, intent: $intent);
        }

        if ($state['state'] === self::STATE_IDLE
            && ! in_array($intent, ['book'], true)
            && $this->extractService($message, $hospital) === null
            && ! $this->containsBookingKeyword($message)
        ) {
            return $this->delegateToAssistant($sessionId, $channel, $message, $state, $patient);
        }

        $this->assistant->clearPendingEscalation($sessionId);
        $previousState = $state;
        $wasCollecting = $state['state'] === self::STATE_COLLECTING;
        $dateWasRequested = $wasCollecting
            && filled($previousState['doctor_id'] ?? null)
            && $this->nextMissingField($previousState) === 'date';
        $state['state'] = self::STATE_IDENTIFYING;
        if ($channel === 'whatsapp' && ! filled($state['patient_phone'])) {
            $state['patient_phone'] = substr($sessionId, strlen('whatsapp:'));
        }
        $state = $this->mergeFields($state, $message, $hospital);

        if ($wasCollecting && $intent === 'other') {
            $bookingFields = [
                'service_id',
                'doctor_id',
                'date',
                'time',
                'patient_name',
                'patient_phone',
                'patient_email',
            ];
            $fieldWasCollected = false;

            foreach ($bookingFields as $field) {
                if (($previousState[$field] ?? null) !== ($state[$field] ?? null)) {
                    $fieldWasCollected = true;
                    break;
                }
            }

            $state['unrecognized_message_count'] = $fieldWasCollected
                ? 0
                : min(3, (int) ($previousState['unrecognized_message_count'] ?? 0) + 1);

            if (! $fieldWasCollected && $state['unrecognized_message_count'] >= 3) {
                $language = $state['language'];
                $state = $this->emptyState(
                    language: $language,
                    stateVersion: $state['state_version'],
                );

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $this->recoveryMenuPrompt($state),
                    $state,
                    source: 'booking_recovery',
                );
            }

            if (! $fieldWasCollected && $state['unrecognized_message_count'] >= 2) {
                $state['state'] = self::STATE_COLLECTING;

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $this->bookingRecoveryPrompt(
                        $state,
                        $hospital,
                        $message,
                        $sessionId,
                        $channel,
                    ),
                    $state,
                    source: 'booking_recovery',
                );
            }
        } else {
            $state['unrecognized_message_count'] = 0;
        }

        return $this->advanceState(
            $sessionId,
            $channel,
            $message,
            $hospital,
            $state,
            $dateWasRequested,
            $intent,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getState(string $channelId, string $channel = 'web'): array
    {
        $conversation = $this->latestStateConversation($this->sessionId($channelId, $channel), $channel);
        if (! $conversation || ! is_array($conversation->chat_state)) {
            return $this->emptyState();
        }

        if ($this->conversationHasExpired($conversation)) {
            return $this->emptyState();
        }

        return $this->reconcilePaymentState(
            $this->validatedState($conversation->chat_state, $channelId, $channel),
        );
    }

    public function hasSessionExpired(string $channelId, string $channel = 'web'): bool
    {
        return $this->conversationHasExpired(
            $this->latestStateConversation($this->sessionId($channelId, $channel), $channel),
        );
    }

    public function reset(string $channelId, string $channel = 'web'): bool
    {
        $hospital = hospital();
        if (! $hospital instanceof Hospital) {
            throw new RuntimeException('A hospital context is required to reset a booking conversation.');
        }

        $sessionId = $this->sessionId($channelId, $channel);

        return CacheLockRunner::run(
            Cache::lock($this->sessionLockKey($hospital, $channel, $sessionId), 120),
            10,
            function () use ($channelId, $channel, $sessionId): bool {
                $previousState = $this->persistedState($channelId, $channel);
                $state = $this->emptyState(
                    language: $previousState['language'],
                    stateVersion: $previousState['state_version'],
                );

                return $this->persistState(
                    $sessionId,
                    $channel,
                    '[booking reset]',
                    '',
                    $state,
                );
            },
        );
    }

    private function advanceState(
        string $sessionId,
        string $channel,
        string $message,
        Hospital $hospital,
        array $state,
        bool $dateWasRequested = false,
        string $intent = 'other',
    ): ChatResponse {
        $state['state'] = self::STATE_COLLECTING;

        if (! $state['service_id']) {
            $isContinueBookingRequest = preg_match('/\b(continue booking|resume booking)\b/u', $message) === 1;
            $hasAdditionalBookingContent = $this->hasAdditionalBookingContent($message);
            $servicePrompt = $this->containsBookingKeyword($message)
                && ! $this->isPlainBookingIntent($message)
                && ! $this->hasExplicitHumanPhrase($message)
                && ! $isContinueBookingRequest
                && $hasAdditionalBookingContent
                && ! $this->hasAmbiguousServiceMatch($message, $hospital)
                ? $this->serviceUnavailablePrompt($hospital, $state['language'], $message)
                : $this->servicePrompt($hospital, $state['language']);

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $servicePrompt,
                $state,
            );
        }

        $automaticallySelectedDoctor = null;
        $service = $this->serviceById((int) $state['service_id'], $hospital);

        if (! $state['doctor_id']) {
            $doctors = $this->eligibleDoctors($hospital, $service);
            $requiredSpecialty = $this->requiredSpecialty($service);
            $hasMatchingSpecialty = $requiredSpecialty !== null
                && $this->specialtyDoctors($hospital, $requiredSpecialty)->isNotEmpty();
            $mentionedDoctor = $this->extractDoctor($message, $hospital);

            if ($mentionedDoctor !== null
                && ($requiredSpecialty === null || ! $hasMatchingSpecialty)
                && $doctors->contains('id', $mentionedDoctor->id)
            ) {
                $state['doctor_id'] = $mentionedDoctor->id;
            }

            if ($mentionedDoctor !== null
                && $requiredSpecialty !== null
                && $hasMatchingSpecialty
                && ! $doctors->contains('id', $mentionedDoctor->id)
            ) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    sprintf(
                        '%s does not offer %s. Would you like %s instead?',
                        $mentionedDoctor->name,
                        $service->name,
                        $doctors->pluck('name')->implode(' or '),
                    ),
                    $state,
                );
            }

            if ($requiredSpecialty !== null
                && $hasMatchingSpecialty
                && $doctors->count() > 1
                && $mentionedDoctor === null
            ) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $this->doctorPrompt($state, $hospital),
                    $state,
                    quickReplies: $this->doctorQuickReplies($state, $hospital),
                );
            }

            if ($requiredSpecialty !== null
                && ! $hasMatchingSpecialty
                && $doctors->count() > 1
                && $doctors->isNotEmpty()
                && ! filled($state['doctor_id'] ?? null)
            ) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? sprintf(
                            'Hakuna daktari bingwa wa %s anayepatikana kwa sasa, lakini madaktari hawa wanaweza kusaidia: %s. Ungependa kumwona nani?',
                            $requiredSpecialty,
                            $doctors->pluck('name')->implode(', '),
                        )
                        : sprintf(
                            'No doctors with the %s specialty are currently available, but these doctors can help: %s. Which doctor would you prefer?',
                            $requiredSpecialty,
                            $doctors->pluck('name')->implode(', '),
                        ),
                    $state,
                    quickReplies: $this->doctorQuickReplies($state, $hospital),
                );
            }

            if ($requiredSpecialty === null && $doctors->count() > 1 && $mentionedDoctor === null) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $this->doctorPrompt($state, $hospital),
                    $state,
                    quickReplies: $this->doctorQuickReplies($state, $hospital),
                );
            }

            if ($doctors->count() === 1) {
                $state['doctor_id'] = $doctors->first()->id;
                $automaticallySelectedDoctor = $doctors->first();
            } elseif ($doctors->isEmpty()) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Hakuna madaktari wanaopatikana kwa huduma hii. Tafadhali wasiliana na hospitali kwa msaada.'
                        : 'There are no available doctors for this service. Please contact the hospital for assistance.',
                    $state,
                );
            }
        }

        $state['state'] = self::STATE_COLLECTING;

        if ($this->nextMissingField($state) === 'date') {
            $requestedDate = DateParser::parse($message);
            $invalidDateError = null;
            if ($requestedDate === null && $dateWasRequested && ! $this->containsBookingKeyword($message)) {
                $invalidDateError = $this->invalidDateInputError($message)
                    ?? ($intent === 'other' ? 'unrecognized' : null);
            }
            $dateError = match (true) {
                $invalidDateError !== null => $invalidDateError,
                $requestedDate !== null && $requestedDate->lessThan(CarbonImmutable::today()) => 'past',
                $requestedDate !== null && $requestedDate->greaterThan(CarbonImmutable::today()->addYear()) => 'too_far',
                default => null,
            };

            if ($dateError !== null) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $this->datePrompt($message, $sessionId, $channel, $dateError, language: $state['language']),
                    $state,
                );
            }
        }

        if ($dateWasRequested
            && filled($state['doctor_id'] ?? null)
            && filled($state['date'] ?? null)
        ) {
            $requestedDate = CarbonImmutable::parse((string) $state['date']);
            $availableTimeReplies = $this->timeQuickReplies($state);

            if ($availableTimeReplies === []) {
                return $this->offerBookingAlternatives(
                    $sessionId,
                    $channel,
                    $message,
                    $hospital,
                    $state,
                );
            }

            $doctor = $hospital->users()->findOrFail((int) $state['doctor_id']);
            $availableTimes = implode(', ', array_column($availableTimeReplies, 'label'));
            $response = $state['language'] === self::LANGUAGE_SWAHILI
                ? sprintf(
                    'Hizi ndizo saa zinazopatikana kwa %s tarehe %s: %s. Ni muda gani unaokufaa?',
                    $doctor->name,
                    $requestedDate->format('l, d/m/Y'),
                    $availableTimes,
                )
                : sprintf(
                    'Here are the available times for %s on %s: %s. Which one works for you?',
                    $doctor->name,
                    $requestedDate->format('l, M j'),
                    $availableTimes,
                );

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $response,
                $state,
                quickReplies: $availableTimeReplies,
            );
        }

        if (filled($state['doctor_id'] ?? null)
            && filled($state['date'] ?? null)
            && filled($state['time'] ?? null)
            && $this->isTimeOutsideHospitalHours((string) $state['time'])
        ) {
            $requestedTime = (string) $state['time'];
            $doctor = $hospital->users()->find((int) $state['doctor_id']);
            $doctorName = $doctor?->name ?? 'the doctor';
            $requestedDate = CarbonImmutable::parse((string) $state['date']);
            $availableTimes = array_slice(
                $this->availableTimesForDate((int) $doctor->id, $requestedDate->toDateString()),
                0,
                5,
            );

            $state['state'] = self::STATE_COLLECTING;
            $state['time'] = null;

            $response = $state['language'] === self::LANGUAGE_SWAHILI
                ? ($availableTimes !== []
                    ? sprintf(
                        '%s hapatikani saa %s. Saa zake za kazi ni 8:00 AM hadi 5:00 PM. Nafasi zinazofuata kwa %s tarehe %s ni: %s. Ni muda gani unaokufaa?',
                        $doctorName,
                        $this->formatTimeForResponse($requestedTime),
                        $doctorName,
                        $requestedDate->format('d/m/Y'),
                        implode(', ', $availableTimes),
                    )
                    : sprintf(
                        '%s hapatikani saa %s. Saa zake za kazi ni 8:00 AM hadi 5:00 PM. Ni muda gani unaokufaa?',
                        $doctorName,
                        $this->formatTimeForResponse($requestedTime),
                    ))
                : ($availableTimes !== []
                    ? sprintf(
                        "%s doesn't have availability at %s.\nShe's available from 8:00 AM to 5:00 PM. The next available times with %s on %s are: %s. What time works?",
                        $doctorName,
                        $this->formatTimeForResponse($requestedTime),
                        $doctorName,
                        $requestedDate->format('F j'),
                        implode(', ', $availableTimes),
                    )
                    : sprintf(
                        "%s doesn't have availability at %s.\nShe's available from 8:00 AM to 5:00 PM. What time works?",
                        $doctorName,
                        $this->formatTimeForResponse($requestedTime),
                    ));

            return $this->respond($sessionId, $channel, $message, $response, $state);
        }

        foreach (self::FIELD_PROMPTS as $field => $prompt) {
            if ($field === 'doctor_id' && $state[$field]) {
                continue;
            }

            if (! filled($state[$field] ?? null)) {
                $promptMessage = $field === 'service_id'
                ? $this->servicePrompt($hospital, $state['language'])
                : $this->fieldPrompt($field, $state);

                if ($field === 'doctor_id') {
                    $promptMessage = $this->doctorPrompt($state, $hospital);
                } elseif ($field === 'date' && $automaticallySelectedDoctor !== null) {
                    $promptMessage = $this->datePrompt(
                        $message,
                        $sessionId,
                        $channel,
                        doctorName: $automaticallySelectedDoctor->name,
                        language: $state['language'],
                        serviceName: $service->name,
                    );
                } elseif ($field === 'date' && filled($state['doctor_id'] ?? null)) {
                    $selectedDoctor = $hospital->users()->find((int) $state['doctor_id']);
                    if ($selectedDoctor !== null) {
                        $promptMessage = $this->datePrompt(
                            $message,
                            $sessionId,
                            $channel,
                            doctorName: $selectedDoctor->name,
                            language: $state['language'],
                            serviceName: $service->name,
                        );
                    } else {
                        $promptMessage = $this->datePrompt(
                            $message,
                            $sessionId,
                            $channel,
                            language: $state['language'],
                            serviceName: $service->name,
                        );
                    }
                } elseif ($field === 'date') {
                    $promptMessage = $this->datePrompt(
                        $message,
                        $sessionId,
                        $channel,
                        language: $state['language'],
                        serviceName: $service->name,
                    );
                }

                if ($field === 'time') {
                    $timeQuickReplies = $this->timeQuickReplies($state);
                    if ($timeQuickReplies === []) {
                        return $this->offerBookingAlternatives(
                            $sessionId,
                            $channel,
                            $message,
                            $hospital,
                            $state,
                        );
                    }

                    $promptMessage = $state['language'] === self::LANGUAGE_SWAHILI
                        ? ($this->looksLikeTimeAttempt($message)
                            ? 'Muda huo haupo kwenye nafasi zinazopatikana. Tafadhali chagua muda kwenye orodha.'
                            : 'Tafadhali chagua moja ya nafasi za muda zilizo hapa chini.')
                        : ($this->looksLikeTimeAttempt($message)
                            ? "That time isn't in the available slots. Please choose a time from the list."
                            : 'Please choose one of the available times below.');

                    return $this->respond(
                        $sessionId,
                        $channel,
                        $message,
                        $promptMessage,
                        $state,
                        quickReplies: $timeQuickReplies,
                    );
                }

                return $this->respond($sessionId, $channel, $message, $promptMessage, $state);
            }
        }

        if (! $this->availability->isSlotAvailable(
            (int) $state['doctor_id'],
            (string) $state['date'],
            (string) $state['time'],
        )) {
            return $this->offerBookingAlternatives($sessionId, $channel, $message, $hospital, $state);
        }

        $state['state'] = self::STATE_CONFIRMING;
        $state['summary'] = $this->bookingSummary($state, $hospital);
        $confirmationPrompt = $state['language'] === self::LANGUAGE_SWAHILI
            ? ' Jibu NDIYO kuthibitisha au HAPANA kughairi.'
            : ' Reply YES to confirm or NO to cancel.';

        return $this->respond(
            $sessionId,
            $channel,
            $message,
            $state['summary'].$confirmationPrompt,
            $state,
            quickReplies: $this->yesNoQuickReplies($state['language']),
            interactiveType: 'buttons',
        );
    }

    private function confirmBooking(
        string $sessionId,
        string $channel,
        string $message,
        Hospital $hospital,
        array $state,
        ?string $paymentMethod = null,
        ?string $profileIdentity = null,
    ): ChatResponse {
        $paymentMode = $hospital->bookingPaymentMode();
        if (! $hospital->requiresPayment()) {
            $paymentMethod = 'none';
        } elseif ($paymentMode === Hospital::BOOKING_PAYMENT_MODE_CASH) {
            $paymentMethod = 'cash';
        }

        if ($paymentMethod === null) {
            $service = $this->serviceById((int) $state['service_id'], $hospital);
            $amount = (float) $service->price;
            if ($amount <= 0) {
                $paymentMethod = 'none';
            } else {
                $state['state'] = self::STATE_PAYMENT_CHOICE;

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    'Would you like to pay now via M-Pesa, or pay at the hospital on your appointment date?',
                    $state,
                    quickReplies: $this->paymentQuickReplies($state['language']),
                    interactiveType: 'buttons',
                );
            }
        }

        if ($paymentMethod === 'mpesa' && ! $hospital->hasFeature('mpesa')) {
            return $this->respond(
                $sessionId,
                $channel,
                $message,
                'M-Pesa is not enabled for this hospital. Please choose payment at the hospital.',
                $state,
            );
        }

        $service = $this->serviceById((int) $state['service_id'], $hospital);
        $appointment = $this->availability->bookAppointment(
            (string) $state['date'],
            (string) $state['time'],
            [
                'name' => (string) $state['patient_name'],
                'phone' => (string) $state['patient_phone'],
                'email' => $state['patient_email'],
                'reason' => $service->name,
                'raw_message' => $message,
                'session_id' => $sessionId,
                'booking_source' => 'chat',
            ],
            (int) $state['doctor_id'],
            $service,
        );

        if (! $appointment) {
            return $this->offerBookingAlternatives($sessionId, $channel, $message, $hospital, $state);
        }

        if ($profileIdentity !== null) {
            $appointment->forceFill([
                'feedback_identity_hash' => $this->appointmentFollowUps->identityHash(
                    $hospital,
                    $channel,
                    $profileIdentity,
                ),
            ])->save();
        }

        $amount = (float) ($appointment->payment_amount ?? $service->price);
        if (
            ! $hospital->requiresPayment()
            || ($paymentMode === Hospital::BOOKING_PAYMENT_MODE_CASH && $amount <= 0)
        ) {
            $appointment->forceFill([
                'status' => AppointmentRequest::STATUS_CONFIRMED,
                'status_updated_at' => now(),
                'payment_status' => 'not_required',
                'payment_method' => 'none',
                'payment_due_at' => null,
                'payment_amount' => 0,
            ])->save();
            SlotHold::query()
                ->where('hospital_id', $appointment->hospital_id)
                ->where('appointment_request_id', $appointment->id)
                ->delete();
            $state['state'] = self::STATE_COMPLETED;
            $state['appointment_id'] = $appointment->id;

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $this->appointmentConfirmationMessage($appointment, $hospital, $state['language']),
                $state,
                $appointment->id,
                confirmationNotificationQueued: true,
            );
        }

        if ($paymentMethod === 'cash') {
            $appointment->forceFill([
                'status' => AppointmentRequest::STATUS_CONFIRMED,
                'status_updated_at' => now(),
                'payment_status' => 'pending',
                'payment_method' => 'cash',
                'payment_due_at' => 'at_hospital',
            ])->save();
            SlotHold::query()
                ->where('hospital_id', $appointment->hospital_id)
                ->where('appointment_request_id', $appointment->id)
                ->delete();
            $state['state'] = self::STATE_COMPLETED;
            $state['appointment_id'] = $appointment->id;

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $this->appointmentConfirmationMessage($appointment, $hospital, $state['language'])
                    ."\n".sprintf(
                        $state['language'] === self::LANGUAGE_SWAHILI
                            ? 'Malipo ya KSh %s yatafanywa hospitalini siku ya miadi.'
                            : 'Payment of KES %s is due at the hospital on your appointment date.',
                        number_format($amount, 2),
                    ),
                $state,
                $appointment->id,
                confirmationNotificationQueued: true,
            );
        }

        if (! $hospital->hasFeature('mpesa') || $amount <= 0) {
            $state['state'] = self::STATE_COMPLETED;
            $state['appointment_id'] = $appointment->id;

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                ($state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Ombi lako la miadi limetumwa. Hospitali itawasiliana nawe kuthibitisha maelezo.'
                    : 'Your appointment request has been submitted. The hospital will contact you to confirm the details.')
                    ."\n".$this->appointmentPortalLinks($appointment),
                $state,
                $appointment->id,
            );
        }

        $appointment->forceFill([
            'payment_method' => 'mpesa',
            'payment_due_at' => 'online',
        ])->save();
        $state['state'] = self::STATE_PAYMENT_PENDING;
        $state['appointment_id'] = $appointment->id;
        if (! $this->persistState(
            $sessionId,
            $channel,
            $message,
            $state['language'] === self::LANGUAGE_SWAHILI
                ? 'Tunaanzisha ombi la malipo ya M-Pesa.'
                : 'Starting the M-Pesa payment request.',
            $state,
            $appointment->id,
        )) {
            return $this->retryResponse($sessionId, $channel, $state['language']);
        }
        $state['state_version']++;

        try {
            $payment = $this->mpesa->initiateStkPush($appointment);
        } catch (Throwable $exception) {
            Log::error('Unable to start the booking chat payment request.', [
                'appointment_id' => $appointment->id,
                'channel' => $channel,
                'exception' => $exception,
            ]);
            $state['state'] = self::STATE_CANCELLED;
            if ($exception instanceof MissingProviderCredentialsException) {
                $response = $state['language'] === self::LANGUAGE_SWAHILI
                    ? "M-Pesa haijasanidiwa kwa hospitali [{$exception->hospitalSlug}]. Msimamizi anahitaji kuweka taarifa za malipo kwenye mipangilio ya hospitali."
                    : $exception->getMessage();
            } else {
                $response = $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Ombi lako la miadi limehifadhiwa, lakini ombi la M-Pesa halikutumwa. Tafadhali wasiliana na hospitali kwa msaada.'
                    : 'Your appointment request was saved, but the M-Pesa prompt could not be sent. Please contact the hospital for help.';
            }

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $response,
                $state,
                $appointment->id,
            );
        }

        return $this->respond(
            $sessionId,
            $channel,
            $message,
            sprintf(
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Tumetuma ombi la M-Pesa kwa %s kwa rejea ya miadi %s. Hali ya miadi itasasishwa baada ya malipo kuthibitishwa.'
                    : 'We sent an M-Pesa prompt to %s for booking reference %s. Your appointment will be updated when payment is verified.',
                $this->mpesa->formatPhone((string) $state['patient_phone']),
                $appointment->booking_reference,
            ),
            $state,
            $appointment->id,
            true,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function mergeFields(array $state, string $message, Hospital $hospital): array
    {
        $wasWaitingForName = $this->nextMissingField($state) === 'patient_name';
        $state['service_id'] ??= $this->extractService($message, $hospital)?->id;
        $service = $state['service_id']
            ? $this->serviceById((int) $state['service_id'], $hospital)
            : null;
        $state['doctor_id'] ??= $this->extractDoctor($message, $hospital, $service)?->id;
        $state['date'] ??= $this->extractDate($message)?->toDateString();
        $state['time'] ??= $this->extractTime($message);
        $state['patient_phone'] ??= $this->extractPhone($message);
        $state['patient_email'] ??= $this->extractEmail($message);
        $state['patient_name'] ??= $this->extractName($message);

        if (! $state['patient_name'] && $wasWaitingForName) {
            $plainName = trim($message);
            if (preg_match('/^[\pL][\pL\pN\' -]{1,79}$/u', $plainName)
                && ! preg_match('/\b(book|appointment|doctor|tomorrow|today|yes|no)\b/iu', $plainName)
            ) {
                $state['patient_name'] = $plainName;
            }
        }

        return $state;
    }

    private function containsBookingKeyword(string $message): bool
    {
        if (preg_match(
            '/\b(book|booking|appointment|appt|schedule|reserve|see\s+(?:a\s+)?doctor|i want to book|need\s+(?:an?\s+)?appointment|need\s+to\s+book|i\s+need\s+(?:to\s+see\s+)?(?:a\s+)?doctor)\b|'
                .'\b(?:(?:ni)?nataka|naomba)\s+(?:kuweka|kupata|kuomba)\s+miadi\b|\bweka\s+miadi\b/iu',
            $message,
        ) === 1) {
            return true;
        }

        $bookingKeywords = ['book', 'booking', 'appointment', 'schedule', 'reserve'];

        return collect(preg_split('/[^\pL\pN]+/u', $this->normalize($message), -1, PREG_SPLIT_NO_EMPTY) ?: [])
            ->contains(function (string $token) use ($bookingKeywords): bool {
                foreach ($bookingKeywords as $keyword) {
                    if (FuzzyMatcher::similarityPercentage($token, $keyword) > 80) {
                        return true;
                    }
                }

                return false;
            });
    }

    private function looksLikeSpecificServiceRequest(string $message): bool
    {
        return preg_match('/\b(dental|consultation|scan|xray|x-ray|physio|dialysis|renal|antenatal|prenatal|oncology|cancer|optical|eye|checkup|clinic|general)\b/iu', $message) === 1;
    }

    private function isPlainBookingIntent(string $message): bool
    {
        $trimmed = trim($this->normalizeIntentKeywords($message), " \t\n\r\0\x0B?.!");

        return preg_match(
            '/^(?:i\s+want(?:\s+to)?\s+book(?:\s+(?:an?\s+)?(?:appointment|appt|service))?|i\s+need\s+(?:an?\s+appointment|a\s+booking|(?:to\s+see\s+)?(?:a\s+)?doctor)|can\s+i\s+book(?:\s+(?:an?\s+)?(?:appointment|appt|service))?|book(?:ing)?(?:\s+(?:an?\s+)?(?:appointment|appt|service))?|appointment|appt|schedule(?:\s+an\s+appointment)?|reserve(?:\s+an\s+appointment)?|(?:(?:ni)?nataka|naomba)\s+(?:kuweka|kupata|kuomba)\s+miadi|weka\s+miadi)$/iu',
            $trimmed,
        ) === 1;
    }

    private function hasExplicitHumanPhrase(string $message): bool
    {
        return preg_match(
            '/\b(talk\s+to\s+a\s+human|speak\s+to\s+someone|i\s+need\s+a\s+human|i\s+need\s+someone|call\s+me|need\s+someone\s+to\s+call|real\s+person|health\s+worker|talk\s+to\s+someone|human\s+please|need\s+a\s+human|need\s+someone|speak\s+to\s+a\s+person|(?:nataka|naomba)\s+(?:kuongea|kuzungumza)\s+na\s+(?:mtu|mhudumu|daktari)|niunganishe\s+na\s+(?:mhudumu|daktari)|mhudumu\s+wa\s+afya)\b/iu',
            $message,
        ) === 1;
    }

    private function hasAdditionalBookingContent(string $message): bool
    {
        $message = preg_replace('/\b(book|booking|appointment|schedule|reserve|see\s+(?:a\s+)?doctor|i want to book|need\s+(?:an?\s+)?appointment|need\s+to\s+book|bookings?)\b/iu', ' ', $message);
        $message = preg_replace('/\b(talk\s+to\s+a\s+human|speak\s+to\s+someone|i\s+need\s+a\s+human|i\s+need\s+someone|call\s+me|need\s+someone\s+to\s+call|real\s+person|health\s+worker|talk\s+to\s+someone|human\s+please|need\s+a\s+human|need\s+someone|speak\s+to\s+a\s+person)\b/iu', ' ', $message);

        return trim((string) $message) !== '';
    }

    private function containsEscalationPhrase(string $message): bool
    {
        if ($this->containsBookingKeyword($message)) {
            return false;
        }

        return $this->hasExplicitHumanPhrase($message);
    }

    /**
     * @return array<string, string>
     */
    private function serviceAliases(): array
    {
        return [
            'ct' => 'CT Scan (Head/Chest/Abdomen)',
            'ct scan' => 'CT Scan (Head/Chest/Abdomen)',
            'cat scan' => 'CT Scan (Head/Chest/Abdomen)',
            'dental cleaning' => 'Dental Checkup & Cleaning',
            'dental checkup' => 'Dental Checkup & Cleaning',
            'dental' => 'Dental Checkup & Cleaning',
            'checkup' => 'Dental Checkup & Cleaning',
            'general consultation' => 'General Consultation',
            'general' => 'General Consultation',
            'consultation' => 'General Consultation',
            'scan' => 'Ultrasound Scan (Obstetric)',
            'ultrasound' => 'Ultrasound Scan (Obstetric)',
            'ultrasound scan' => 'Ultrasound Scan (Obstetric)',
            'xray' => 'Digital X-Ray',
            'x-ray' => 'Digital X-Ray',
            'radiograph' => 'Digital X-Ray',
            'physio' => 'Physiotherapy Session',
            'physiotherapy' => 'Physiotherapy Session',
            'dialysis' => 'Renal Dialysis Session',
            'renal' => 'Renal Dialysis Session',
            'antenatal' => 'Antenatal Clinic Visit',
            'prenatal' => 'Antenatal Clinic Visit',
            'ultra sound' => 'Ultrasound Scan (Obstetric)',
            'oncology' => 'Oncology Consultation',
            'cancer' => 'Oncology Consultation',
            'optical' => 'Optical Eye Checkup',
            'eye checkup' => 'Optical Eye Checkup',
            'vision' => 'Optical Eye Checkup',
        ];
    }

    private function extractService(string $message, Hospital $hospital): ?Service
    {
        $normalizedMessage = $this->normalize($message);
        $services = $hospital->services()->active()->orderBy('id')->get();
        $exactMatches = $services->filter(function (Service $service) use ($normalizedMessage): bool {
            $normalizedName = $this->normalize($service->name);

            return $normalizedName !== ''
                && preg_match('/(?<![\pL\pN])'.preg_quote($normalizedName, '/').'(?![\pL\pN])/u', $normalizedMessage) === 1;
        });
        if ($exactMatches->count() === 1) {
            return $exactMatches->first();
        }
        if ($exactMatches->count() > 1) {
            $longestName = $exactMatches->sortByDesc(
                fn (Service $service): int => mb_strlen($this->normalize($service->name)),
            )->values();

            return mb_strlen($this->normalize($longestName[0]->name))
                > mb_strlen($this->normalize($longestName[1]->name))
                ? $longestName[0]
                : null;
        }

        $matchedAliases = [];
        foreach ($this->serviceAliases() as $alias => $serviceName) {
            $normalizedAlias = $this->normalize($alias);
            if ($normalizedAlias === 'scan'
                && count($this->meaningfulTokens($this->requestedServicePhrase($message) ?? $message)) > 1
            ) {
                continue;
            }

            if ($normalizedAlias !== ''
                && preg_match('/(?<![\pL\pN])'.preg_quote($normalizedAlias, '/').'(?![\pL\pN])/u', $normalizedMessage)
            ) {
                $matchedAliases[$normalizedAlias] = $this->normalize($serviceName);
            }
        }

        foreach ($matchedAliases as $alias => $target) {
            foreach ($matchedAliases as $otherAlias => $unusedTarget) {
                if ($alias !== $otherAlias
                    && mb_strlen($otherAlias) > mb_strlen($alias)
                    && str_contains(' '.$otherAlias.' ', ' '.$alias.' ')
                ) {
                    unset($matchedAliases[$alias]);
                    break;
                }
            }
        }

        $aliasMatches = [];
        foreach ($matchedAliases as $alias => $target) {
            $exactTargetMatches = $services->filter(
                fn (Service $service): bool => $this->normalize($service->name) === $target,
            );
            if ($exactTargetMatches->isNotEmpty()) {
                foreach ($exactTargetMatches as $service) {
                    $aliasMatches[$service->id] = $service;
                }

                continue;
            }

            $aliasTokens = $this->meaningfulTokens($alias);
            $aliasTokenMatches = $services->filter(function (Service $service) use ($aliasTokens): bool {
                $serviceTokens = $this->meaningfulTokens($service->name);

                return $aliasTokens !== []
                    && count(array_intersect($aliasTokens, $serviceTokens)) === count($aliasTokens);
            });
            if (count($aliasTokens) === 1 && $aliasTokenMatches->count() > 1) {
                foreach ($aliasTokenMatches as $service) {
                    $aliasMatches[$service->id] = $service;
                }

                continue;
            }
            if ($aliasTokenMatches->isNotEmpty()) {
                foreach ($aliasTokenMatches as $service) {
                    $aliasMatches[$service->id] = $service;
                }

                continue;
            }

            $targetTokens = $this->meaningfulTokens($target);
            $rankedMatches = $services->map(fn (Service $service): array => [
                'service' => $service,
                'score' => count(array_intersect($targetTokens, $this->meaningfulTokens($service->name))),
            ]);
            $bestScore = (int) $rankedMatches->max('score');
            if ($bestScore > 0) {
                foreach ($rankedMatches->where('score', $bestScore)->pluck('service') as $service) {
                    $aliasMatches[$service->id] = $service;
                }
            }
        }

        if (count($aliasMatches) === 1) {
            return array_values($aliasMatches)[0];
        }

        if (count($aliasMatches) > 1) {
            return null;
        }

        $messageTokens = explode(' ', $normalizedMessage);
        $matches = [];
        $tokenFrequency = $services->flatMap(
            fn (Service $candidate): array => $this->meaningfulTokens($candidate->name),
        )->countBy();
        foreach ($services as $service) {
            $serviceTokens = $this->meaningfulTokens($service->name);
            if ($serviceTokens === []) {
                continue;
            }

            $matchedCount = 0;
            $matchedTokens = [];
            foreach ($serviceTokens as $serviceToken) {
                foreach ($messageTokens as $messageToken) {
                    if ($serviceToken === $messageToken
                        || (mb_strlen($messageToken) >= 4
                            && FuzzyMatcher::similarityPercentage($serviceToken, $messageToken) > 70)
                    ) {
                        $matchedCount++;
                        $matchedTokens[] = $serviceToken;
                        break;
                    }
                }
            }

            $coverage = $matchedCount / count($serviceTokens);
            $isUniqueSingleTokenMatch = $matchedCount === 1
                && count($serviceTokens) > 1
                && ($tokenFrequency[$matchedTokens[0]] ?? 0) === 1;
            if ($coverage >= 0.6 || $isUniqueSingleTokenMatch) {
                $matches[] = ['service' => $service, 'coverage' => $coverage, 'matched' => $matchedCount];
            }
        }

        usort($matches, fn (array $left, array $right): int => [
            $right['coverage'],
            $right['matched'],
        ] <=> [
            $left['coverage'],
            $left['matched'],
        ]);

        if ($matches === []
            || (isset($matches[1])
                && $matches[0]['coverage'] === $matches[1]['coverage']
                && $matches[0]['matched'] === $matches[1]['matched'])
        ) {
            return null;
        }

        return $matches[0]['service'];
    }

    private function extractDoctor(string $message, Hospital $hospital, ?Service $service = null): ?User
    {
        if (preg_match('/\b(?:dr|doctor)\.?\s+([\pL][\pL\'-]*(?:\s+[\pL][\pL\'-]*)?)/iu', $message, $matches)) {
            $searchText = $matches[1];
        } else {
            foreach ([
                $this->extractName($message),
                $this->extractPhone($message),
                $this->extractEmail($message),
            ] as $personalField) {
                if ($personalField !== null) {
                    $message = preg_replace('/'.preg_quote($personalField, '/').'/i', ' ', $message) ?? $message;
                }
            }

            $searchText = $message;
        }

        $doctors = $this->eligibleDoctors($hospital, $service);
        $tokens = collect($this->meaningfulTokens($searchText));
        $matches = $doctors->filter(function (User $doctor) use ($tokens): bool {
            $nameTokens = collect(explode(
                ' ',
                $this->normalize(preg_replace('/^(?:dr|doctor)\s+/i', '', $doctor->name) ?? $doctor->name),
            ));
            $distinctMatches = $nameTokens->intersect($tokens)->unique();

            if ($distinctMatches->isNotEmpty()) {
                return true;
            }

            return $nameTokens->contains(function (string $nameToken) use ($tokens): bool {
                if (mb_strlen($nameToken) < 4) {
                    return false;
                }

                return $tokens->contains(fn (string $token): bool => abs(mb_strlen($nameToken) - mb_strlen($token)) <= 1
                    && levenshtein($nameToken, $token) <= 1);
            });
        });

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function extractDate(string $message): ?CarbonImmutable
    {
        $date = DateParser::parse($message);

        if ($date === null
            || $date->lessThan(CarbonImmutable::today())
            || $date->greaterThan(CarbonImmutable::today()->addYear())
        ) {
            return null;
        }

        return $date;
    }

    private function datePrompt(
        string $message,
        string $sessionId,
        string $channel,
        ?string $error = null,
        ?string $doctorName = null,
        ?string $language = null,
        ?string $serviceName = null,
    ): string {
        $isSwahili = $language === self::LANGUAGE_SWAHILI
            || ($language === null && $this->isSwahiliDateMessage($message));
        if (! $isSwahili && $language === null) {
            $previousMessage = $this->latestConversation($sessionId, $channel)?->user_message;
            $isSwahili = is_string($previousMessage) && $this->isSwahiliDateMessage($previousMessage);
        }

        if ($isSwahili) {
            $prompt = match ($error) {
                'past' => 'Tarehe hiyo imepita. Tafadhali chagua tarehe ijayo kutoka kwenye orodha hapa chini.',
                'too_far' => 'Tafadhali chagua tarehe inayopatikana kutoka kwenye orodha hapa chini.',
                'invalid', 'ambiguous', 'unrecognized' => 'Samahani, sikuweza kuelewa. Tafadhali chagua tarehe kutoka kwenye orodha hapa chini.',
                default => 'Tafadhali chagua tarehe inayopatikana kutoka kwenye orodha hapa chini.',
            };

            if ($error === null && $serviceName !== null) {
                $serviceConfirmation = $doctorName !== null
                    ? $doctorName.' anapatikana kwa huduma ya '.$serviceName.'.'
                    : 'Naweza kukusaidia kuweka miadi ya '.$serviceName.'.';

                return $serviceConfirmation.' '.$prompt;
            }

            return $doctorName !== null && $error === null
                ? $doctorName.' ana huduma kwa miadi hiyo. '.$prompt
                : $prompt;
        }

        $prompt = match ($error) {
            'past' => 'That date is in the past. Please choose a future date from the list below.',
            'too_far' => 'That date is too far ahead. Please choose an available date from the list below.',
            'invalid' => sprintf(
                "I couldn't understand '%s'. Please choose an available date from the list below.",
                $message,
            ),
            'ambiguous' => "Sorry, I didn't catch that date. Please choose an available date from the list below.",
            'unrecognized' => "I didn't quite catch the date. Choose an available date from the list below.",
            default => 'What date would you prefer? Choose an available date from the list below.',
        };

        if ($error === null && $serviceName !== null) {
            $serviceConfirmation = $doctorName !== null
                ? $doctorName.' is available for '.$serviceName.'.'
                : 'I can help you book '.$serviceName.'.';

            return $serviceConfirmation.' '.$prompt;
        }

        return $doctorName !== null && $error === null
            ? $doctorName.' is available for this service. '.$prompt
            : $prompt;
    }

    private function isSwahiliDateMessage(string $message): bool
    {
        return preg_match(
            '/\b(habari|hujambo|sijambo|jambo|mambo|vipi|niaje|sasa|shikamoo|marahaba|salama|poa|freshi|mzuri|nzuri|miadi|daktari|tafadhali|samahani|ndiyo|hapana|kesho|leo|huduma|namba|simu|jina|naomba|nataka|tarehe|siku|jumatatu|jumanne|jumatano|alhamisi|ijumaa|jumamosi|jumapili)\b/iu',
            $message,
        ) === 1;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function resolveReplyLanguage(string $message, array $state): string
    {
        $sessionLanguage = in_array($state['language'] ?? null, [
            self::LANGUAGE_ENGLISH,
            self::LANGUAGE_SWAHILI,
        ], true)
            ? $state['language']
            : self::LANGUAGE_ENGLISH;
        $normalizedMessage = mb_strtolower(trim($message));

        if (in_array($normalizedMessage, ['yes', 'no', 'ok', 'sawa', 'y', 'n'], true)) {
            return $sessionLanguage;
        }

        $messageLanguage = $this->languageDetector->detectLanguage($message);
        if ($messageLanguage === self::LANGUAGE_SWAHILI
            && ! $this->languageDetector->hasConfidentLanguageSignal($message)
        ) {
            return $messageLanguage;
        }

        if ($this->languageDetector->hasConfidentLanguageSignal($message)) {
            return $messageLanguage;
        }

        return $sessionLanguage;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function handleReminderReply(
        string $sessionId,
        string $channel,
        string $message,
        Hospital $hospital,
        string $profileIdentity,
        array $state,
    ): ?ChatResponse {
        $normalizedMessage = mb_strtolower(trim($message));
        $action = match ($normalizedMessage) {
            '1', 'yes', 'y', 'ndio', 'ndiyo', 'sawa' => 'confirm',
            '2', 'no', 'n', 'hapana' => 'reschedule',
            default => null,
        };
        $isNumberChoice = in_array($normalizedMessage, ['1', '2'], true);
        if ($action === null && ! $isNumberChoice) {
            return null;
        }

        $appointment = $this->appointmentFollowUps->findRecentReminderAppointment(
            $hospital,
            $channel,
            $profileIdentity,
        );
        if ($appointment === null) {
            if (! $isNumberChoice) {
                return null;
            }

            $language = $state['language'];
            $clarification = $language === self::LANGUAGE_SWAHILI
                ? 'Sijaona ujumbe wa hivi karibuni wa kukukumbusha miadi kwenye nambari hii. Ungependa kuthibitisha au kubadilisha miadi ipi?'
                : "I couldn't find a recent appointment reminder linked to this WhatsApp number. Which appointment would you like to confirm or reschedule?";

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $clarification,
                $this->emptyState(language: $language, stateVersion: $state['state_version']),
                source: 'appointment_reminder_clarification',
            );
        }

        if ($action === 'confirm') {
            if (! $this->appointmentFollowUps->confirmPatientAttendance($appointment)) {
                $unavailableMessage = $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Samahani, sikuweza kuthibitisha miadi hii. Tafadhali wasiliana na hospitali kwa usaidizi.'
                    : 'Sorry, I could not confirm this appointment. Please contact the hospital for help.';

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $unavailableMessage,
                    $this->emptyState(language: $state['language'], stateVersion: $state['state_version']),
                    (int) $appointment->id,
                    source: 'appointment_reminder_confirmation_unavailable',
                );
            }

            $appointmentDate = $appointment->preferred_date?->format('d/m/Y') ?? '';
            $appointmentTime = filled($appointment->slot_start_time)
                ? CarbonImmutable::parse($appointment->slot_start_time)->format('g:i A')
                : '';
            $confirmation = $state['language'] === self::LANGUAGE_SWAHILI
                ? sprintf('Asante, tumerekodi uthibitisho wako wa miadi ya %s saa %s. Tutakuona hivi karibuni.', $appointmentDate, $appointmentTime)
                : sprintf("Thanks, I've recorded your confirmation for %s at %s. We look forward to seeing you.", $appointmentDate, $appointmentTime);

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $confirmation,
                $this->emptyState(language: $state['language'], stateVersion: $state['state_version']),
                (int) $appointment->id,
                source: 'appointment_reminder_confirmation',
            );
        }

        if (! $this->appointmentPolicy->evaluate($appointment)->canReschedule) {
            $unavailableMessage = $state['language'] === self::LANGUAGE_SWAHILI
                ? 'Samahani, muda wa kubadilisha miadi hii umepita kulingana na sera ya hospitali. Tafadhali wasiliana na hospitali kwa usaidizi.'
                : 'Sorry, this appointment is inside the hospital rescheduling cutoff. Please contact the hospital for help.';

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $unavailableMessage,
                $this->emptyState(language: $state['language'], stateVersion: $state['state_version']),
                (int) $appointment->id,
                source: 'appointment_reminder_reschedule_unavailable',
            );
        }

        $state = $this->emptyState(
            self::STATE_LIFECYCLE_RESCHEDULE_DATE,
            $state['language'],
            $state['state_version'],
        );
        $state['lifecycle_action'] = 'reschedule';
        $state['lifecycle_appointment_id'] = (int) $appointment->id;
        $prompt = $state['language'] === self::LANGUAGE_SWAHILI
            ? 'Ni tarehe gani mpya ungependa? Tumia DD/MM/YYYY (mfano 15/10/2026), YYYY-MM-DD, au sema "kesho".'
            : 'What new date would you prefer? Use DD/MM/YYYY (e.g. 15/10/2026), YYYY-MM-DD, or say "tomorrow".';

        return $this->respond(
            $sessionId,
            $channel,
            $message,
            $prompt,
            $state,
            (int) $appointment->id,
            source: 'appointment_reminder_reschedule',
        );
    }

    private function extractTime(string $message): ?string
    {
        $normalized = $this->normalizeSwahiliTime(trim($message));
        if (preg_match('/^\d{1,2}[\/-]\d{1,2}\s*[?.!]*$/u', $normalized) === 1) {
            return null;
        }

        $normalized = preg_replace(
            '/\b(?:\d{4}-\d{1,2}-\d{1,2}|\d{1,2}[\/-]\d{1,2}[\/-]\d{4})\b/u',
            ' ',
            $normalized,
        ) ?? $normalized;
        $normalized = preg_replace(
            '/\b(?:\d{1,2}(?:st|nd|rd|th)?\s+'.DateParser::ENGLISH_MONTH_PATTERN.'\s+\d{4}|(?:(?:monday|tuesday|wednesday|thursday|friday|saturday|sunday)\s*,?\s*)?'.DateParser::ENGLISH_MONTH_PATTERN.'\s+\d{1,2}(?:st|nd|rd|th)?(?:,?\s+\d{4})?)\b/iu',
            ' ',
            $normalized,
        ) ?? $normalized;

        if (preg_match('/\bnoon\b/i', $normalized)) {
            return '12:00';
        }

        if (preg_match('/\bmidnight\b/i', $normalized)) {
            return '00:00';
        }

        if (preg_match('/\b(?:quarter|a quarter)\s+(?:past|after)\s+([1-9]|1[0-2])\b/i', $normalized, $matches)) {
            return sprintf('%02d:15', (int) $matches[1]);
        }

        if (preg_match('/\bhalf\s+(?:past|after)\s+([1-9]|1[0-2])\b/i', $normalized, $matches)) {
            return sprintf('%02d:30', (int) $matches[1]);
        }

        if (preg_match('/\bquarter\s+to\s+([1-9]|1[0-2])\b/i', $normalized, $matches)) {
            $hour = (int) $matches[1];
            $minute = 45;

            return sprintf('%02d:%02d', $hour === 12 ? 11 : ($hour % 12), $minute);
        }

        if (preg_match('/\b([1-9]|1[0-2])\s*o\s*[\'’]?clock\b/i', $normalized, $matches)) {
            return sprintf('%02d:00', (int) $matches[1]);
        }

        if (preg_match('/\b([1-9]|1[0-2])(?::([0-5]\d))?\s*(a\.?m\.?|p\.?m\.?)\b/iu', $normalized, $matches)) {
            return $this->normalizeClockTime(
                (int) $matches[1],
                (int) ($matches[2] ?? 0),
                str_starts_with(mb_strtolower($matches[3]), 'p') ? 'pm' : 'am',
            );
        }

        if (preg_match('/(?<![\pL\pN])(\d{1,2})\s*[:.]\s*([0-5]\d)(?!\d)/u', $normalized, $matches)) {
            return $this->normalizeClockTime((int) $matches[1], (int) $matches[2]);
        }

        if (preg_match('/(?<![\pL\pN])([01]?\d|2[0-3])\s*(?:[:.]\s*([0-5]\d))\b/u', $normalized, $matches)) {
            return $this->normalizeClockTime((int) $matches[1], (int) ($matches[2] ?? 0));
        }

        if (preg_match('/\b([01]\d|2[0-3])\b/', $normalized, $matches)) {
            return $this->normalizeClockTime((int) $matches[1], 0);
        }

        return null;
    }

    private function normalizeClockTime(int $hour, int $minute, ?string $period = null): ?string
    {
        if ($minute > 59 || $hour > ($period === null ? 23 : 12) || $hour < ($period === null ? 0 : 1)) {
            return null;
        }

        if ($period !== null) {
            $hour %= 12;
            if ($period === 'pm') {
                $hour += 12;
            }
        }

        return CarbonImmutable::parse(
            sprintf('%02d:%02d', $hour, $minute),
            config('app.timezone'),
        )->format('H:i');
    }

    private function normalizeSwahiliTime(string $input): string
    {
        return preg_replace_callback(
            '/(?<![\pL\pN])(?:saa\s+)?(0?[1-9]|1[0-2])(?::([0-5]\d))?\s*(asubuhi|mchana|jioni|usiku)\b/iu',
            static function (array $matches): string {
                $hour = (int) $matches[1];
                $minute = (int) ($matches[2] ?? 0);

                $hour = match (mb_strtolower($matches[3])) {
                    'asubuhi' => $hour === 12 ? 0 : $hour,
                    'mchana' => $hour === 12 ? 12 : $hour + 12,
                    'jioni' => $hour === 12 ? 0 : $hour + 12,
                    'usiku' => $hour === 12 ? 0 : ($hour <= 4 ? $hour : $hour + 12),
                };

                return sprintf('%02d:%02d', $hour, $minute);
            },
            $input,
        ) ?? $input;
    }

    private function looksLikeTimeAttempt(string $message): bool
    {
        return preg_match('/\b(?:noon|midnight|quarter\s+(?:past|to)|half\s+past|[0-9]{1,2}\s*(?:[.:][0-9]{2})?\s*(?:am|pm)|[0-9]{1,2}\s*o\s*[\'’]?clock)\b/i', $message) === 1;
    }

    private function invalidDateInputError(string $message): ?string
    {
        if (preg_match('/^\s*\d{1,2}[\/-]\d{1,2}\s*[?.!]*\s*$/u', $message) === 1) {
            return 'ambiguous';
        }

        $monthPattern = DateParser::ENGLISH_MONTH_PATTERN;
        $hasDateStructure = preg_match(
            '/\b(?:\d{1,2}[\/-]\d{1,2}[\/-]\d{4}|\d{4}-\d{1,2}-\d{1,2}|'
                .$monthPattern.'\s+\d{1,2}(?:,?\s+\d{4})?|'
                .'\d{1,2}\s+'.$monthPattern.'(?:\s+\d{4})?)\b/iu',
            $message,
        ) === 1;

        return $hasDateStructure ? 'invalid' : null;
    }

    private function isLowSignalInput(string $message): bool
    {
        return preg_match('/^(?:blah|asdf(?:gh)?|qwerty|zxcv|xyz)+[.!?]*$/iu', trim($message)) === 1;
    }

    private function isTimeOutsideHospitalHours(string $time): bool
    {
        try {
            $hour = CarbonImmutable::parse($time)->hour;

            return $hour < 8 || $hour >= 17;
        } catch (Throwable) {
            return false;
        }
    }

    private function formatTimeForResponse(string $time): string
    {
        try {
            $parsedTime = CarbonImmutable::parse($time);
            $format = $parsedTime->format('g:i A');

            return $parsedTime->hour === 0 ? '12:00 AM' : $format;
        } catch (Throwable) {
            return 'that time';
        }
    }

    private function extractPhone(string $message): ?string
    {
        if (preg_match('/(?<!\d)(2547\d{8}|07\d{8})(?!\d)/', $message, $matches)) {
            return str_starts_with($matches[1], '07')
                ? '254'.substr($matches[1], 1)
                : $matches[1];
        }

        return null;
    }

    private function extractEmail(string $message): ?string
    {
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $message, $matches)
            && filter_var($matches[0], FILTER_VALIDATE_EMAIL)
        ) {
            return mb_strtolower($matches[0]);
        }

        return null;
    }

    private function extractName(string $message): ?string
    {
        if (preg_match(
            '/\b(?:my name is|i am|i\'m|this is)\s+([\pL][\pL\pN\'-]*(?:\s+[\pL][\pL\pN\'-]*){0,3}?)(?=\s+(?:and|with|phone|email|tomorrow|today|next)\b|[,.;]|$)/iu',
            $message,
            $matches,
        )) {
            return trim($matches[1]);
        }

        if (preg_match(
            '/\b(?:jina langu ni|ninaitwa)\s+([\pL][\pL\'-]*(?:\s+[\pL][\pL\'-]*){0,3}?)(?=\s+(?:na|simu|namba|kesho|leo)\b|[,.;]|$)/iu',
            $message,
            $matches,
        )) {
            return trim($matches[1]);
        }

        return null;
    }

    private function extractIntent(string $message, string $state): string
    {
        $normalized = $this->normalizeIntentKeywords($message);

        if ($this->isSelfIntroduction($message)) {
            return 'greeting';
        }

        if (preg_match('/\b(cancel|cancell?ation|futa|ghairi)\b.{0,30}\b(my\s+)?(appointment|booking|miadi)\b|\b(futa|ghairi)\s+(miadi|appointment)\b/u', $normalized) === 1) {
            return 'cancel_appointment';
        }
        if (preg_match('/\b(reschedule|rebook|change)\b.{0,30}\b(my\s+)?(appointment|booking|miadi)\b|\b(badilisha|hamisha)\s+(miadi|appointment)\b/u', $normalized) === 1) {
            return 'reschedule_appointment';
        }
        if ($state !== self::STATE_IDLE
            && preg_match('/\b(start over|start again|restart|reset|begin again|anza upya|tuanzie upya)\b/u', $normalized)
        ) {
            return 'reset';
        }
        if ($state === self::STATE_CONFIRMING && preg_match('/^\s*1\s*$/u', $normalized) === 1) {
            return 'yes';
        }
        if ($state === self::STATE_CONFIRMING && preg_match('/^\s*(?:2|hapana)\b/u', $normalized) === 1) {
            return 'no';
        }
        if ($state !== self::STATE_IDLE
            && preg_match('/\b(cancel|never mind|nevermind|hapana|stop booking|forget it|don\'t|stop)\b/u', $normalized)
        ) {
            return 'cancel';
        }
        // Extract yes/no in all states, but handle specially based on state
        if (preg_match('/^\s*(?:yes|y|yeah|yep|sure|certainly|absolutely|of course|ok|confirm|book it|proceed|ndiyo|ndio|sawa)\b/u', $normalized)) {
            return 'yes';
        }
        if (preg_match('/^\s*(?:no|n|nope)\b/u', $normalized)) {
            return 'no';
        }
        if (preg_match('/\b(status|payment status|booking status)\b/u', $normalized)) {
            return 'status';
        }
        if (preg_match('/\b(continue booking|resume booking)\b/u', $normalized)) {
            return 'continue_booking';
        }
        if ($this->containsBookingKeyword($normalized)) {
            return 'book';
        }
        if ($this->isBroadServicesOverview($message)) {
            return 'services';
        }
        if ($this->isDoctorScheduleQuestion($message)
            && $this->specialtyTermsForMessage($message) !== []
        ) {
            return 'doctors';
        }
        if ($state !== self::STATE_IDLE && preg_match('/^\s*miadi\s*[?!.]*\s*$/iu', $normalized) === 1) {
            return 'book';
        }
        if ($this->containsEscalationPhrase($message)) {
            return 'escalation';
        }
        if (preg_match('/\b(price|prices|fee|fees|cost|costs|how much|charge|charges|bei|ada)\b/u', $normalized)) {
            return 'pricing';
        }
        if (preg_match('/\b(what services|which services|services do you offer|services are available|hospital services|huduma zenu|huduma gani)\b/iu', $normalized)) {
            return 'services';
        }
        if (preg_match('/^\s*(?:services?|huduma)\s*[?!.]*\s*$/iu', $normalized)) {
            return 'services';
        }
        if (
            (
                preg_match('/\b(dentist|dentists|doctor|doctors|doc|daktari|madaktari|specialist|specialists|radiologist|physiotherapist|obstetrician|gynecologist|gynaecologist|oncologist|pediatrician|paediatrician|neurologist|psychiatrist|urologist|orthopedic(?:\s+surgeon)?|orthopaedic(?:\s+surgeon)?|cardiologist|nephrologist|gastroenterologist|fertility specialist|optometrist|occupational therapist|pharmacist|surgeon|ENT(?:\s+specialist)?)\b/iu', $normalized)
                && (
                    preg_match('/\b(do you have|is there|are there|available|availability|which|who|can i see|mna|yupo|wapo|yupi|yuko|gimme|give me)\b/iu', $normalized)
                    || preg_match('/^\s*(?:a\s+)?(?:dentists?|doctors?|docs?|daktari|madaktari)\s*[?!.]*\s*$/iu', $normalized)
                )
            )
            || preg_match('/\b(?:who|which)\s+(?:is\s+)?available\s+(?:today|tomorrow|on\s+[\pL\d-]+)/iu', $message) === 1
        ) {
            return 'doctors';
        }
        if (preg_match('/\b(?:do you (?:offer|provide)|is (?:the )?service available)\b/iu', $normalized) === 1) {
            return 'services';
        }
        if (preg_match('/\b(opening hours|working hours|outpatient hours|emergency hours|what time|when do you open|when are you open|hours|saa ngapi|mnafunga)\b/iu', $normalized)) {
            return 'hours';
        }
        if (preg_match('/\b(where are you|where is|location|address|directions?|how do i get there|mko wapi|iko wapi|mnapatikana wapi)\b/iu', $normalized)) {
            return 'location';
        }
        if (preg_match('/\b(contact(?: the hospital)?|phone number|hospital phone|telephone number|email address|hospital email|website|whatsapp number|call the hospital|what is your phone number)\b/iu', $normalized)) {
            return 'contact';
        }
        if (preg_match('/\b(?:are you (?:okay|ok|well)|how are you|how(?:\'s| is) it going)\b/iu', $normalized)) {
            return 'social';
        }
        if (preg_match('/^(?:hi|hello|hey|habari(?:\s+yako|\s+za\s+(?:asubuhi|mchana|jioni))?|hujambo|jambo|mambo(?:\s+vipi)?|vipi|niaje|sasa|shikamoo|marahaba|salama|poa|freshi|mzuri|nzuri|yo|sup|what\s+s\s+up|whats\s+up|good morning|good afternoon|good evening)[.!?,\s]*$/u', $normalized)) {
            return 'greeting';
        }
        if (preg_match('/\b(help|support|what can you do|how does this work|nisaidie|msaada|saidia)\b/iu', $normalized)) {
            return 'help';
        }
        if (preg_match('/\b(thank you|thanks|thank you very much|asante|shukran|appreciate it)\b/iu', $normalized)) {
            return 'thanks';
        }
        if (preg_match('/\b(capital of|president of|who is (?:the )?president|population of|weather|stock price|who invented|who won|tell me (?:a )?joke|define|meaning of|translate)\b/u', $normalized)) {
            return 'out_of_scope';
        }

        return 'other';
    }

    private function normalizeIntentKeywords(string $message): string
    {
        $normalized = $this->normalize($message);
        $normalized = preg_replace('/\br\b/u', 'are', $normalized) ?? $normalized;
        $normalized = preg_replace('/\bu\b/u', 'you', $normalized) ?? $normalized;
        $normalized = preg_replace('/\bwanna\b/u', 'want to', $normalized) ?? $normalized;
        $normalized = preg_replace('/\bgimme\b/u', 'give me', $normalized) ?? $normalized;
        $keywords = [
            'appointment',
            'booking',
            'book',
            'cancel',
            'cancer',
            'dentist',
            'doctor',
            'hello',
            'location',
            'located',
            'look',
            'pricing',
            'price',
            'prize',
            'schedule',
            'support',
            'took',
            'what',
            'whats',
            'where',
        ];
        $tokens = explode(' ', $normalized);

        foreach ($tokens as &$token) {
            $closestMatches = [];
            $closestSimilarity = 0.0;

            foreach ($keywords as $keyword) {
                $similarity = FuzzyMatcher::similarityPercentage($token, $keyword);

                if ($similarity < 75) {
                    continue;
                }

                if ($similarity > $closestSimilarity) {
                    $closestMatches = [$keyword];
                    $closestSimilarity = $similarity;
                } elseif ($similarity === $closestSimilarity) {
                    $closestMatches[] = $keyword;
                }
            }

            if (count($closestMatches) === 1) {
                $token = $closestMatches[0];
            }
        }
        unset($token);

        return implode(' ', $tokens);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function beginAppointmentLifecycle(
        string $channelId,
        string $sessionId,
        string $channel,
        string $message,
        Hospital $hospital,
        array $state,
        string $action,
    ): ChatResponse {
        $user = auth()->user();
        $appointments = AppointmentRequest::query()
            ->where('hospital_id', $hospital->id)
            ->whereNotNull('slot_start_time')
            ->whereIn('status', [
                AppointmentRequest::STATUS_PENDING,
                AppointmentRequest::STATUS_CONFIRMED,
            ])
            ->whereDate('preferred_date', '>=', now()->toDateString())
            ->where(function ($query) use ($sessionId, $user): void {
                $query->where('session_id', $sessionId);
                if ($user instanceof User && (int) $user->hospital_id === (int) hospital()->id) {
                    $query->orWhere('patient_id', $user->id);
                }
            })
            ->orderByDesc('preferred_date')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $eligible = $appointments->filter(function (AppointmentRequest $appointment) use ($action): bool {
            $decision = $this->appointmentPolicy->evaluate($appointment);

            return $action === 'cancel' ? $decision->canCancel : $decision->canReschedule;
        })->values();

        if ($eligible->isEmpty()) {
            if (in_array($state['state'], [
                self::STATE_IDENTIFYING,
                self::STATE_COLLECTING,
                self::STATE_CONFIRMING,
            ], true)) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Sikupata miadi ijayo ya kubadilisha. Maelezo ya miadi unayojaza hayajabadilika.'
                        : 'I could not find an upcoming appointment to change. Your in-progress booking details are unchanged.',
                    $state,
                );
            }

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Sikupata miadi ijayo inayohusishwa na mazungumzo haya ambayo inaweza kubadilishwa. Tafadhali ingia kwenye dashibodi ya wagonjwa kusimamia miadi.'
                    : 'I could not find an upcoming appointment linked to this chat that can be changed. Please sign in to manage appointments in your patient dashboard.',
                $this->emptyState(
                    language: $state['language'],
                    stateVersion: $state['state_version'],
                ),
            );
        }

        $state = $this->emptyState(
            self::STATE_LIFECYCLE_SELECT,
            $state['language'],
            $state['state_version'],
        );
        $state['lifecycle_action'] = $action;
        $state['appointment_candidates'] = $eligible->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($eligible->count() === 1) {
            return $this->selectLifecycleAppointment(
                $channelId,
                $sessionId,
                $channel,
                $message,
                $hospital,
                $state,
                (int) $eligible->first()->id,
            );
        }

        $isSwahili = $state['language'] === self::LANGUAGE_SWAHILI;
        $items = $eligible->values()->map(fn (AppointmentRequest $appointment, int $index): string => sprintf(
            '%d. #%d — %s %s',
            $index + 1,
            $appointment->id,
            $appointment->preferred_date?->format('d/m/Y'),
            $appointment->slot_start_time ? substr((string) $appointment->slot_start_time, 0, 5) : '',
        ))->implode("\n");
        $prompt = $isSwahili
            ? "Umepangiwa miadi zaidi ya mmoja. Jibu kwa nambari ya miadi unayotaka kubadilisha:\n".$items
            : "You have more than one eligible appointment. Reply with the number of the appointment to change:\n".$items;

        return $this->respond($sessionId, $channel, $message, $prompt, $state);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function handleAppointmentLifecycleState(
        string $channelId,
        string $sessionId,
        string $channel,
        string $message,
        Hospital $hospital,
        array $state,
    ): ChatResponse {
        if ($state['state'] === self::STATE_LIFECYCLE_SELECT) {
            if (preg_match('/^\s*([1-9]\d?)\s*$/', $message, $matches) !== 1) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Jibu kwa nambari iliyo karibu na miadi unayotaka kubadilisha.'
                        : 'Reply with the number beside the appointment you want to change.',
                    $state,
                );
            }

            $index = (int) $matches[1] - 1;
            $appointmentId = $state['appointment_candidates'][$index] ?? null;
            if (! is_int($appointmentId)) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Chaguo hilo si sahihi. Jibu kwa mojawapo ya nambari za miadi zilizoonyeshwa.'
                        : 'That selection is not valid. Reply with one of the appointment numbers shown.',
                    $state,
                );
            }

            return $this->selectLifecycleAppointment(
                $channelId,
                $sessionId,
                $channel,
                $message,
                $hospital,
                $state,
                $appointmentId,
            );
        }

        if (preg_match('/^\s*(cancel|reschedule|futa|badilisha)\s*$/iu', $message) === 1) {
            $state['lifecycle_action'] = in_array(mb_strtolower(trim($message)), ['cancel', 'futa'], true)
                ? 'cancel'
                : 'reschedule';
            $state['state'] = self::STATE_LIFECYCLE_SELECT;
            $appointments = AppointmentRequest::query()
                ->where('hospital_id', $hospital->id)
                ->whereIn('id', $state['appointment_candidates'] ?? [])
                ->get();
            $eligible = $appointments->filter(function (AppointmentRequest $candidate) use ($state): bool {
                $decision = $this->appointmentPolicy->evaluate($candidate);

                return $state['lifecycle_action'] === 'cancel'
                    ? $decision->canCancel
                    : $decision->canReschedule;
            })->values();
            $state['appointment_candidates'] = $eligible->pluck('id')->map(fn ($candidateId): int => (int) $candidateId)->all();

            if ($eligible->count() === 1) {
                return $this->selectLifecycleAppointment(
                    $channelId,
                    $sessionId,
                    $channel,
                    $message,
                    $hospital,
                    $state,
                    (int) $eligible->first()->id,
                );
            }

            if ($eligible->isEmpty()) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Miadi hiyo haiwezi kubadilishwa kulingana na sera ya sasa ya hospitali.'
                        : 'That appointment cannot be changed under the current hospital policy.',
                    $this->emptyState(
                        language: $state['language'],
                        stateVersion: $state['state_version'],
                    ),
                );
            }

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Jibu kwa nambari ya miadi unayotaka kubadilisha.'
                    : 'Reply with the number of the appointment you want to change.',
                $state,
            );
        }

        $appointmentId = $state['lifecycle_appointment_id'] ?? null;
        if (! is_int($appointmentId)
            || ! $this->chatAppointmentIsOwned($appointmentId, $sessionId, $hospital->id, $channel, $channelId)
        ) {
            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Sikuweza kuthibitisha miadi hiyo kwa mazungumzo haya. Tafadhali ingia kwenye dashibodi yako ya wagonjwa kuisimamia.'
                    : 'I could not verify that appointment for this chat. Please sign in to manage it in your patient dashboard.',
                $this->emptyState(
                    language: $state['language'],
                    stateVersion: $state['state_version'],
                ),
            );
        }

        $appointment = AppointmentRequest::query()
            ->where('hospital_id', $hospital->id)
            ->findOrFail($appointmentId);
        $intent = $this->extractIntent($message, $state['state']);
        $isSwahili = $state['language'] === self::LANGUAGE_SWAHILI;

        if ($state['state'] === self::STATE_LIFECYCLE_CANCEL_CONFIRM) {
            if (preg_match('/^\s*(?:no|n|nope|hapana)\b/iu', $message) === 1) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $isSwahili ? 'Sawa, miadi yako haijaghairiwa.' : 'Okay, your appointment has not been cancelled.',
                    $this->emptyState(
                        language: $state['language'],
                        stateVersion: $state['state_version'],
                    ),
                );
            }
            if (preg_match('/^\s*(?:yes|y|yeah|yep|ok|confirm|book it|proceed|ndiyo|ndio|sawa)\b/iu', $message) !== 1) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $isSwahili ? 'Tafadhali jibu ndiyo au hapana.' : 'Please reply yes or no to confirm cancellation.',
                    $state,
                );
            }

            try {
                $result = $this->appointmentLifecycle->cancel(
                    $appointmentId,
                    (int) $hospital->id,
                    auth()->user() instanceof User ? auth()->user() : null,
                    reason: 'Patient requested cancellation in chat',
                );
            } catch (AppointmentLifecycleException $exception) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $exception->getMessage(),
                    $this->emptyState(
                        language: $state['language'],
                        stateVersion: $state['state_version'],
                    ),
                );
            }

            $response = $isSwahili
                ? 'Miadi yako imeghairiwa.'
                : 'Your appointment has been cancelled.';
            if ($result->forfeitedAmount > 0) {
                $response .= $isSwahili
                    ? ' KSh '.number_format($result->forfeitedAmount, 2).' zimezuiliwa kulingana na sera ya kughairi ya hospitali.'
                    : ' KSh '.number_format($result->forfeitedAmount, 2).' was retained under the hospital cancellation policy.';
            } elseif ($result->paymentOutcome === 'refund_pending') {
                $response .= $isSwahili
                    ? ' Marejesho yoyote yanayosubiri yanahitaji ukaguzi wa malipo kwa mikono.'
                    : ' Any refundable balance is pending manual payment review.';
            }

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $response,
                $this->emptyState(
                    language: $state['language'],
                    stateVersion: $state['state_version'],
                ),
                $appointmentId,
            );
        }

        if ($state['state'] === self::STATE_LIFECYCLE_RESCHEDULE_DATE) {
            $date = DateParser::parse($message);
            if ($date === null
                || $date->toDateString() < CarbonImmutable::today()->toDateString()
                || $date->greaterThan(CarbonImmutable::today()->addYear())
            ) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $isSwahili
                        ? 'Tafadhali chagua tarehe halali ya baadaye ndani ya miezi 12 ijayo, kwa mfano 15/10/2026.'
                        : 'Please choose a valid future date within the next 12 months, such as 15/10/2026.',
                    $state,
                );
            }

            $state['lifecycle_date'] = $date->toDateString();
            $state['state'] = self::STATE_LIFECYCLE_RESCHEDULE_TIME;

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $isSwahili ? 'Ungependa miadi iwe saa ngapi?' : 'What time would you prefer? For example, 10:30 AM.',
                $state,
            );
        }

        if ($state['state'] === self::STATE_LIFECYCLE_RESCHEDULE_TIME) {
            $time = $this->extractTime($message);
            if ($time === null || $appointment->doctor_id === null) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $isSwahili
                        ? 'Tafadhali weka muda halali, kama 10:30 AM.'
                        : 'Please enter a valid time, such as 10:30 AM.',
                    $state,
                );
            }

            $availableSlots = $this->availability->getAvailableSlots(
                (int) $appointment->doctor_id,
                (string) $state['lifecycle_date'],
            );
            if (($availableSlots[$time] ?? false) !== true) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $isSwahili
                        ? 'Muda huo haupatikani kwa daktari wako wa sasa. Tafadhali chagua muda mwingine au anza tena kwa tarehe tofauti.'
                        : 'That time is not available with your current doctor. Please choose another time or start again with a different date.',
                    $state,
                );
            }

            $state['lifecycle_time'] = $time;
            $state['state'] = self::STATE_LIFECYCLE_RESCHEDULE_CONFIRM;

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                sprintf(
                    $isSwahili
                        ? 'Tafadhali thibitisha kuhamisha miadi #%d hadi %s saa %s. Jibu ndiyo au hapana.'
                        : 'Please confirm moving appointment #%d to %s at %s. Reply yes or no.',
                    $appointment->id,
                    CarbonImmutable::parse((string) $state['lifecycle_date'])->format('d/m/Y'),
                    CarbonImmutable::parse($time)->format('g:i A'),
                ),
                $state,
                $appointmentId,
            );
        }

        if ($state['state'] === self::STATE_LIFECYCLE_RESCHEDULE_CONFIRM) {
            if (preg_match('/^\s*(?:no|n|nope|hapana)\b/iu', $message) === 1) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $isSwahili ? 'Sawa, miadi yako haijabadilishwa.' : 'Okay, your appointment has not been changed.',
                    $this->emptyState(
                        language: $state['language'],
                        stateVersion: $state['state_version'],
                    ),
                );
            }
            if (preg_match('/^\s*(?:yes|y|yeah|yep|ok|confirm|book it|proceed|ndiyo|ndio|sawa)\b/iu', $message) !== 1) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $isSwahili
                        ? 'Tafadhali jibu ndiyo au hapana kuthibitisha muda mpya wa miadi.'
                        : 'Please reply yes or no to confirm the new appointment time.',
                    $state,
                );
            }

            try {
                $this->appointmentLifecycle->reschedule(
                    $appointmentId,
                    (int) $hospital->id,
                    (int) $appointment->doctor_id,
                    (string) $state['lifecycle_date'],
                    (string) $state['lifecycle_time'],
                    auth()->user() instanceof User ? auth()->user() : null,
                    reason: 'Patient requested rescheduling in chat',
                );
            } catch (AppointmentLifecycleException $exception) {
                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $exception->getMessage(),
                    $this->emptyState(
                        language: $state['language'],
                        stateVersion: $state['state_version'],
                    ),
                );
            }

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $isSwahili ? 'Miadi yako imebadilishwa.' : 'Your appointment has been rescheduled.',
                $this->emptyState(
                    language: $state['language'],
                    stateVersion: $state['state_version'],
                ),
                $appointmentId,
            );
        }

        return $this->respond(
            $sessionId,
            $channel,
            $message,
            $isSwahili
                ? 'Sikuweza kuendelea na ombi hilo la miadi. Tafadhali anza tena.'
                : 'I could not continue that appointment request. Please start again.',
            $this->emptyState(
                language: $state['language'],
                stateVersion: $state['state_version'],
            ),
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function selectLifecycleAppointment(
        string $channelId,
        string $sessionId,
        string $channel,
        string $message,
        Hospital $hospital,
        array $state,
        int $appointmentId,
    ): ChatResponse {
        $appointment = AppointmentRequest::query()
            ->where('hospital_id', $hospital->id)
            ->find($appointmentId);
        if (! $appointment || ! $this->chatAppointmentIsOwned(
            $appointmentId,
            $sessionId,
            $hospital->id,
            $channel,
            $channelId,
        )) {
            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Sikuweza kuthibitisha miadi hiyo kwa mazungumzo haya.'
                    : 'I could not verify that appointment for this chat.',
                $this->emptyState(
                    language: $state['language'],
                    stateVersion: $state['state_version'],
                ),
            );
        }

        $state['lifecycle_appointment_id'] = $appointment->id;
        $state['appointment_candidates'] = [];
        if ($state['lifecycle_action'] === 'cancel') {
            $state['state'] = self::STATE_LIFECYCLE_CANCEL_CONFIRM;
            $response = sprintf(
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Ungependa kughairi miadi #%d ya tarehe %s saa %s? Jibu ndiyo au hapana.'
                    : 'Cancel appointment #%d on %s at %s? Reply yes or no.',
                $appointment->id,
                $appointment->preferred_date?->format('d/m/Y'),
                $appointment->slot_start_time ? CarbonImmutable::parse($appointment->slot_start_time)->format('g:i A') : 'the scheduled time',
            );
        } else {
            $state['state'] = self::STATE_LIFECYCLE_RESCHEDULE_DATE;
            $response = $state['language'] === self::LANGUAGE_SWAHILI
                ? 'Ni tarehe gani mpya ungependa? Tumia DD/MM/YYYY (mfano 15/10/2026), YYYY-MM-DD, au sema "kesho".'
                : 'What new date would you prefer? Use DD/MM/YYYY (e.g. 15/10/2026), YYYY-MM-DD, or say "tomorrow".';
        }

        return $this->respond(
            $sessionId,
            $channel,
            $message,
            $response,
            $state,
            $appointment->id,
        );
    }

    private function chatAppointmentIsOwned(
        int $appointmentId,
        string $sessionId,
        int $hospitalId,
        string $channel,
        string $channelId,
    ): bool {
        $appointment = AppointmentRequest::query()
            ->where('hospital_id', $hospitalId)
            ->whereKey($appointmentId)
            ->first(['id', 'session_id', 'patient_id', 'phone']);
        if ($appointment === null) {
            return false;
        }

        $user = auth()->user();
        if ($appointment->session_id === $sessionId
            || ($user instanceof User && (int) $user->hospital_id === $hospitalId && (int) $appointment->patient_id === (int) $user->id)
        ) {
            return true;
        }

        return $channel === 'whatsapp'
            && $this->appointmentFollowUps->matchesWhatsAppPhone(
                (string) $appointment->phone,
                $channelId,
            );
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyState(
        string $status = self::STATE_IDLE,
        string $language = self::LANGUAGE_ENGLISH,
        int $stateVersion = 0,
    ): array {
        return [
            'state' => $status,
            'language' => $language,
            'state_version' => $stateVersion,
            'service_id' => null,
            'offered_service_id' => null,
            'doctor_id' => null,
            'date' => null,
            'time' => null,
            'patient_name' => null,
            'patient_phone' => null,
            'patient_email' => null,
            'appointment_id' => null,
            'lifecycle_action' => null,
            'lifecycle_appointment_id' => null,
            'appointment_candidates' => [],
            'lifecycle_date' => null,
            'lifecycle_time' => null,
            'escalation_pending' => false,
            'pending_escalation_message' => null,
            'unrecognized_message_count' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function bookingRecoveryPrompt(
        array $state,
        Hospital $hospital,
        string $message,
        string $sessionId,
        string $channel,
    ): string {
        $field = $this->nextMissingField($state);

        if ($field === 'service_id') {
            return ($state['language'] === self::LANGUAGE_SWAHILI
                ? 'Bado nahitaji kujua huduma unayotaka. '
                : 'I still need to know which service you want. ').$this->servicePrompt($hospital, $state['language']);
        }

        if ($field === 'date') {
            if (($state['unrecognized_message_count'] ?? 0) >= 2) {
                return $state['language'] === self::LANGUAGE_SWAHILI
                    ? 'Samahani, bado sijapata tarehe. Ungependa kughairi miadi hii au kuzungumza na mhudumu wa afya?'
                    : 'I may not have understood. Would you like to cancel this booking or speak to a human? Reply “cancel” or “I want to speak to a human.”';
            }

            return ($state['language'] === self::LANGUAGE_SWAHILI
                ? 'Bado nahitaji tarehe ili kuendelea. '
                : 'I still need a date to continue. ').$this->datePrompt(
                    $message,
                    $sessionId,
                    $channel,
                    $this->invalidDateInputError($message) ?? 'unrecognized',
                    language: $state['language'],
                );
        }

        if ($field !== null) {
            return ($state['language'] === self::LANGUAGE_SWAHILI
                ? 'Bado nahitaji taarifa moja ya miadi. '
                : 'I still need one booking detail. ').$this->fieldPrompt($field, $state);
        }

        return 'I still need one booking detail to continue.';
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function recoveryMenuPrompt(array $state): string
    {
        return $state['language'] === self::LANGUAGE_SWAHILI
            ? 'Tuanze upya. Ungependa kufanya nini? Jibu "miadi" kuweka miadi, uliza kuhusu hospitali, au sema "binadamu" kuzungumza na mhudumu.'
            : 'Let me start over. What would you like to do? Reply book to make an appointment, ask about services or hospital information, or say human to speak with someone.';
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function respond(
        string $sessionId,
        string $channel,
        string $userMessage,
        string $response,
        array $state,
        ?int $appointmentId = null,
        bool $paymentRequired = false,
        ?string $source = null,
        bool $escalated = false,
        ?Closure $beforePersist = null,
        ?array $quickReplies = null,
        ?string $interactiveType = null,
        bool $confirmationNotificationQueued = false,
    ): ChatResponse {
        $state['language'] = in_array($state['language'] ?? null, [
            self::LANGUAGE_ENGLISH,
            self::LANGUAGE_SWAHILI,
        ], true)
            ? $state['language']
            : self::LANGUAGE_ENGLISH;
        if (! $this->persistState(
            $sessionId,
            $channel,
            $userMessage,
            $response,
            $state,
            $appointmentId,
            $escalated,
            $beforePersist,
        )) {
            return $this->retryResponse($sessionId, $channel, $state['language']);
        }
        $state['state_version']++;
        $hospital = hospital();
        if (! $hospital instanceof Hospital) {
            throw new RuntimeException('A hospital context is required to build chat quick replies.');
        }

        return new ChatResponse(
            $response,
            $state['state'],
            $appointmentId,
            $paymentRequired,
            $state,
            $source,
            $quickReplies ?? ($source === null ? $this->quickRepliesForState($state, $hospital) : []),
            $interactiveType,
            $confirmationNotificationQueued,
        );
    }

    /**
     * @return array<int, array{id: string, label: string, value: string}>
     */
    private function yesNoQuickReplies(string $language): array
    {
        return [
            [
                'id' => 'yes',
                'label' => $language === self::LANGUAGE_SWAHILI ? 'Ndiyo' : 'Yes',
                'value' => 'yes',
            ],
            [
                'id' => 'no',
                'label' => $language === self::LANGUAGE_SWAHILI ? 'Hapana' : 'No',
                'value' => 'no',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function normalizeInteractiveSelection(string $message, array $state): string
    {
        if ($state['state'] === self::STATE_IDLE
            && filled($state['offered_service_id'] ?? null)
        ) {
            if (preg_match('/\Arebook[_-](yes|no)\z/i', $message, $matches) === 1) {
                return mb_strtolower($matches[1]);
            }

            if (in_array($message, ['1', '2'], true)) {
                return $message === '1' ? 'yes' : 'no';
            }
        }

        if ($state['state'] === self::STATE_COLLECTING
            && filled($state['service_id'] ?? null)
            && ! filled($state['doctor_id'] ?? null)
            && preg_match('/\Adoctor_(\d{1,10})\z/i', $message, $matches) === 1
        ) {
            return '__doctor:'.$matches[1].'__';
        }

        return $message;
    }

    /**
     * @return array<int, array{id: string, label: string, value: string}>
     */
    private function paymentQuickReplies(string $language): array
    {
        return [
            ['id' => 'payment-mpesa', 'label' => 'Pay via M-Pesa', 'value' => 'mpesa'],
            [
                'id' => 'payment-cash',
                'label' => $language === self::LANGUAGE_SWAHILI ? 'Lipa hospitalini' : 'Pay at hospital',
                'value' => 'cash',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<int, array{id: string, label: string, value: string}>
     */
    private function quickRepliesForState(array $state, Hospital $hospital): array
    {
        if ($state['state'] !== self::STATE_COLLECTING) {
            return [];
        }

        return match ($this->nextMissingField($state)) {
            'service_id' => $this->serviceQuickReplies($hospital, $state['language']),
            'doctor_id' => $this->doctorQuickReplies($state, $hospital),
            'date' => $this->dateQuickReplies($state),
            'time' => $this->timeQuickReplies($state),
            default => [],
        };
    }

    /**
     * @return array<int, array{id: string, label: string, value: string}>
     */
    private function serviceQuickReplies(Hospital $hospital, string $language, int $offset = 0): array
    {
        $services = $hospital->services()
            ->where('hospital_id', $hospital->id)
            ->active()
            ->orderBy('id');
        $total = (clone $services)->count();
        $pageSize = 6;
        $options = $services->offset($offset)->limit($pageSize)->get();
        $quickReplies = $options->map(fn (Service $service): array => [
            'id' => 'service-'.$service->id,
            'label' => $service->name,
            'value' => '__service:'.$service->id.'__',
        ])->all();

        if ($offset > 0) {
            array_unshift($quickReplies, [
                'id' => 'service-previous',
                'label' => $language === self::LANGUAGE_SWAHILI ? 'Huduma zilizotangulia' : 'Previous services',
                'value' => '__service_page:'.max(0, $offset - $pageSize).'__',
            ]);
        }

        if ($offset + $pageSize < $total) {
            $quickReplies[] = [
                'id' => 'service-more',
                'label' => $language === self::LANGUAGE_SWAHILI ? 'Huduma zaidi' : 'More services',
                'value' => '__service_page:'.($offset + $pageSize).'__',
            ];
        }

        return $quickReplies;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<int, array{id: string, label: string, value: string}>
     */
    private function doctorQuickReplies(array $state, Hospital $hospital): array
    {
        $service = $this->serviceById((int) $state['service_id'], $hospital);

        return $this->eligibleDoctors($hospital, $service)
            ->take(8)
            ->map(fn (User $doctor): array => [
                'id' => 'doctor-'.$doctor->id,
                'label' => $doctor->name,
                'value' => '__doctor:'.$doctor->id.'__',
            ])
            ->all();
    }

    /**
     * @return array<int, array{id: string, label: string, value: string}>
     */
    private function dateQuickReplies(array $state): array
    {
        if (! filled($state['doctor_id'] ?? null)) {
            return [];
        }

        $availableDates = [];
        $today = CarbonImmutable::today();
        for ($dayOffset = 1; $dayOffset <= 90 && count($availableDates) < 5; $dayOffset++) {
            $date = $today->addDays($dayOffset);
            if ($this->availableTimesForDate((int) $state['doctor_id'], $date->toDateString()) !== []) {
                $availableDates[] = $date;
            }
        }

        return $this->dateQuickRepliesForDates($availableDates, $state['language']);
    }

    /**
     * @param  array<int, CarbonImmutable>  $dates
     * @return array<int, array{id: string, label: string, value: string}>
     */
    private function dateQuickRepliesForDates(array $dates, string $language): array
    {
        return array_map(fn (CarbonImmutable $date): array => [
            'id' => 'date-'.$date->toDateString(),
            'label' => $language === self::LANGUAGE_SWAHILI
                ? $date->format('d/m/Y')
                : $date->format('D, M j'),
            'value' => $date->toDateString(),
        ], $dates);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<int, array{id: string, label: string, value: string}>
     */
    private function timeQuickReplies(array $state): array
    {
        if (! filled($state['doctor_id'] ?? null) || ! filled($state['date'] ?? null)) {
            return [];
        }

        return collect($this->availableTimesForDate(
            (int) $state['doctor_id'],
            CarbonImmutable::parse((string) $state['date'])->toDateString(),
        ))
            ->take(8)
            ->map(fn (string $time): array => [
                'id' => 'time-'.sha1($time),
                'label' => $time,
                'value' => $time,
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function availableTimesForDate(int $doctorId, string $date): array
    {
        return collect($this->availability->getAvailableSlots($doctorId, $date))
            ->filter(fn (bool $isAvailable, string $time): bool => $isAvailable
                && ! $this->isTimeOutsideHospitalHours($time))
            ->keys()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function persistState(
        string $sessionId,
        string $channel,
        string $userMessage,
        string $response,
        array $state,
        ?int $appointmentId = null,
        bool $escalated = false,
        ?Closure $beforePersist = null,
    ): bool {
        $state = $this->validatedState($state, $sessionId, $channel);
        $hospital = hospital();
        if (! $hospital instanceof Hospital) {
            throw new RuntimeException('A hospital context is required to persist booking conversation state.');
        }

        return DB::transaction(function () use (
            $hospital,
            $sessionId,
            $channel,
            $userMessage,
            $response,
            $state,
            $escalated,
            $beforePersist,
        ): bool {
            $latestConversation = $this->latestStateConversation($sessionId, $channel, true);
            if (! $latestConversation) {
                Hospital::query()->whereKey($hospital->id)->lockForUpdate()->firstOrFail();
                $latestConversation = $this->latestStateConversation($sessionId, $channel, true);
            }
            $latestVersion = (int) data_get($latestConversation?->chat_state, 'state_version', 0);

            if ($latestVersion !== (int) $state['state_version']) {
                return false;
            }

            $beforePersist?->__invoke();
            $state['state_version']++;
            Conversation::query()->create([
                'session_id' => $sessionId,
                'user_message' => $userMessage,
                'ai_response' => $response,
                'confidence_score' => 1.0,
                'channel' => $channel,
                'language' => $state['language'],
                'escalated' => $escalated,
                'chat_state' => $state,
                'chat_state_updated_at' => now(),
            ]);

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function persistStateOnConversation(
        Conversation $conversation,
        array $state,
        bool $escalated,
    ): bool {
        $hospital = hospital();
        if (! $hospital instanceof Hospital) {
            throw new RuntimeException('A hospital context is required to persist booking conversation state.');
        }

        $sessionId = (string) $conversation->session_id;
        $channel = (string) $conversation->channel;
        $state = $this->validatedState($state, $sessionId, $channel);

        return DB::transaction(function () use (
            $conversation,
            $hospital,
            $sessionId,
            $channel,
            $state,
            $escalated,
        ): bool {
            $latestState = $this->latestStateConversation($sessionId, $channel, true);
            if (! $latestState) {
                Hospital::query()->whereKey($hospital->id)->lockForUpdate()->firstOrFail();
                $latestState = $this->latestStateConversation($sessionId, $channel, true);
            }

            $latestConversation = Conversation::query()
                ->where('session_id', $sessionId)
                ->where('channel', $channel)
                ->where(function ($query): void {
                    $query->whereNull('chat_state->system_event')
                        ->orWhereNotIn('chat_state->system_event', ['payment_receipt', 'receipt_ready']);
                })
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ((int) $latestConversation?->getKey() !== (int) $conversation->getKey()
                || (int) data_get($latestState?->chat_state, 'state_version', 0) !== (int) $state['state_version']
            ) {
                return false;
            }

            $state['state_version']++;
            $conversation->forceFill([
                'chat_state' => $state,
                'chat_state_updated_at' => now(),
                'escalated' => $escalated,
            ])->save();

            return true;
        });
    }

    private function retryResponse(string $sessionId, string $channel, string $language): ChatResponse
    {
        $conversation = $this->latestStateConversation($sessionId, $channel);
        $state = $conversation && is_array($conversation->chat_state)
            ? $this->validatedState($conversation->chat_state, $sessionId, $channel)
            : $this->emptyState();
        $language = in_array($language, [self::LANGUAGE_ENGLISH, self::LANGUAGE_SWAHILI], true)
            ? $language
            : self::LANGUAGE_ENGLISH;

        return new ChatResponse(
            $language === self::LANGUAGE_SWAHILI
                ? 'Mazungumzo yamesasishwa kwenye ombi jingine. Tafadhali jaribu tena.'
                : 'This chat was updated by another request. Please try again.',
            $state['state'],
            $state['appointment_id'] ?? null,
            collectedFields: $state,
            source: 'retry',
        );
    }

    private function sessionLockKey(Hospital $hospital, string $channel, string $sessionId): string
    {
        return 'booking-chat-state:'.hash('sha256', implode(':', [
            $hospital->id,
            $channel,
            $sessionId,
        ]));
    }

    private function delegateToAssistant(
        string $sessionId,
        string $channel,
        string $message,
        array $state,
        Patient $patient,
        ?string $followUpMessage = null,
    ): ChatResponse {
        $previousConversationId = Conversation::query()
            ->where('session_id', $sessionId)
            ->where('channel', $channel)
            ->latest('id')
            ->value('id') ?? 0;
        $patientPhone = filled($state['patient_phone'] ?? null)
            ? (string) $state['patient_phone']
            : null;
        $result = $this->assistant->processMessageWithPatientPhone(
            $message,
            $sessionId,
            $channel,
            $patientPhone,
            $state['language'],
            $patient,
            ! $this->conversationHasExpired($this->latestStateConversation($sessionId, $channel)),
        );
        $response = (string) ($result['response'] ?? (
            $state['language'] === self::LANGUAGE_SWAHILI
                ? 'Sikuweza kuchakata ujumbe huo. Tafadhali jaribu tena.'
                : 'I could not process that message. Please try again.'
        ));
        if ($followUpMessage !== null && ! ($result['escalated'] ?? false)) {
            $response = rtrim($response).' '.$followUpMessage;
        }

        $conversation = Conversation::query()
            ->where('session_id', $sessionId)
            ->where('channel', $channel)
            ->where('user_message', $message)
            ->where('id', '>', $previousConversationId)
            ->latest('id')
            ->first();

        if ($conversation) {
            if ($followUpMessage !== null && ! ($result['escalated'] ?? false)) {
                $conversation->forceFill(['ai_response' => $response])->save();
            }

            if (! $this->persistStateOnConversation(
                $conversation,
                $state,
                (bool) ($result['escalated'] ?? false),
            )) {
                return $this->retryResponse($sessionId, $channel, $state['language']);
            }
        } else {
            if (! $this->persistState(
                $sessionId,
                $channel,
                $message,
                $response,
                $state,
                escalated: (bool) ($result['escalated'] ?? false),
            )) {
                return $this->retryResponse($sessionId, $channel, $state['language']);
            }
        }
        $state['state_version']++;

        return new ChatResponse(
            $response,
            $state['state'],
            $result['appointment_id'] ?? null,
            collectedFields: $state,
            source: isset($result['source']) ? (string) $result['source'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function promptForNextField(
        array $state,
        Hospital $hospital,
        string $message,
        string $sessionId,
        string $channel,
    ): string {
        $field = $this->nextMissingField($state);
        if ($field === 'service_id') {
            return $this->servicePrompt($hospital, $state['language']);
        }

        if ($field === 'date') {
            $serviceName = $this->serviceById((int) $state['service_id'], $hospital)->name;

            return $this->datePrompt(
                $message,
                $sessionId,
                $channel,
                language: $state['language'],
                serviceName: $serviceName,
            );
        }

        if ($field === 'doctor_id') {
            return $this->doctorPrompt($state, $hospital);
        }

        return $field !== null
            ? $this->fieldPrompt($field, $state)
            : 'Please provide the missing booking detail so I can continue.';
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function fieldPrompt(string $field, array $state): string
    {
        $prompts = ($state['language'] ?? self::LANGUAGE_ENGLISH) === self::LANGUAGE_SWAHILI
            ? self::SWAHILI_FIELD_PROMPTS
            : self::FIELD_PROMPTS;

        return $prompts[$field] ?? 'Please provide the missing booking detail so I can continue.';
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function doctorPrompt(array $state, Hospital $hospital): string
    {
        $service = $this->serviceById((int) $state['service_id'], $hospital);
        $doctors = $this->eligibleDoctors($hospital, $service);

        return $state['language'] === self::LANGUAGE_SWAHILI
            ? 'Ungependa kumwona daktari gani? Madaktari wanaopatikana: '.$doctors->pluck('name')->implode(', ').'.'
            : 'Which doctor would you prefer? Available doctors: '.$doctors->pluck('name')->implode(', ').'.';
    }

    private function handleExplicitHumanRequest(
        string $sessionId,
        string $channel,
        string $message,
        array $state,
        Hospital $hospital,
    ): ChatResponse {
        $phone = $this->extractPhone($message) ?? ($state['patient_phone'] ?? null);
        $state['state'] ??= self::STATE_IDLE;
        $isSwahili = $state['language'] === self::LANGUAGE_SWAHILI;
        $phonePrompt = $isSwahili
            ? sprintf('Nimeandika ombi lako. Tafadhali shiriki namba yako ya simu — ni namba gani bora kwa timu ya %s kukufikia?', $hospital->name)
            : sprintf(
                "I've noted your request. Please share your phone number — what's the best phone number for a member of the %s team to reach you on?",
                $hospital->name,
            );
        $handoffConfirmation = $isSwahili
            ? sprintf(
                'Ombi lako limetumwa kwa timu ya %s. Mtu atawasiliana nawe hivi karibuni.',
                $hospital->name,
            )
            : sprintf("I've passed your request to the %s team. Someone will reach out shortly.", $hospital->name);

        if ($state['escalation_pending'] ?? false) {
            if ($phone !== null) {
                $pendingMessage = (string) ($state['pending_escalation_message'] ?? $message);
                $state['patient_phone'] ??= $phone;
                $state['escalation_pending'] = false;
                $state['pending_escalation_message'] = null;
                $state['unrecognized_message_count'] = 0;

                return $this->respond(
                    $sessionId,
                    $channel,
                    $message,
                    $isSwahili
                        ? $handoffConfirmation."\n\nTaarifa za miadi yako zimehifadhiwa — sema \"endelea na miadi\" ukiwa tayari kumalizia."
                        : $handoffConfirmation."\n\nYour booking details are saved — say \"continue booking\" whenever you're ready to finish.",
                    $state,
                    source: 'human_escalation',
                    escalated: true,
                    beforePersist: fn () => app(EscalationService::class)->createEscalation(
                        $sessionId,
                        $pendingMessage,
                        $handoffConfirmation,
                        $phone,
                    ),
                );
            }

            $state['state'] = self::STATE_COLLECTING;

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $phonePrompt,
                $state,
                source: 'human_escalation_contact_details',
            );
        }

        if ($phone !== null) {
            $state['patient_phone'] ??= $phone;
            $state['unrecognized_message_count'] = 0;

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                $isSwahili
                    ? 'Asante. Ombi lako limepelekwa kwa timu ya hospitali. Mhudumu wa afya atawasiliana nawe hivi karibuni.'
                    : sprintf(
                        "Thank you. Your request has been passed to the %s team. I'm connecting you to a health worker now; someone will reach out shortly.",
                        $hospital->name,
                    ),
                $state,
                source: 'human_escalation',
                escalated: true,
                beforePersist: fn () => app(EscalationService::class)->createEscalation(
                    $sessionId,
                    $message,
                    $phonePrompt,
                    $phone,
                ),
            );
        }

        $state['state'] = self::STATE_COLLECTING;
        $state['escalation_pending'] = true;
        $state['pending_escalation_message'] = $message;
        $state['unrecognized_message_count'] = 0;

        return $this->respond(
            $sessionId,
            $channel,
            $message,
            $phonePrompt,
            $state,
            source: 'human_escalation_contact_details',
        );
    }

    private function servicePrompt(Hospital $hospital, string $language = self::LANGUAGE_ENGLISH): string
    {
        $names = $hospital->services()->active()->orderBy('name')->pluck('name');
        if ($names->isEmpty()) {
            return $language === self::LANGUAGE_SWAHILI
                ? 'Hakuna huduma zinazopatikana kwa sasa. Tafadhali wasiliana na hospitali.'
                : 'There are no services available to book right now. Please contact the hospital.';
        }

        return $language === self::LANGUAGE_SWAHILI
            ? sprintf("Sawa, naweza kukusaidia kupanga miadi katika %s.\n\nUnahitaji huduma gani?", $hospital->name)
            : "I'd be happy to help you book an appointment! Which service do you need?";
    }

    private function serviceUnavailablePrompt(
        Hospital $hospital,
        string $language = self::LANGUAGE_ENGLISH,
        string $message = '',
    ): string {
        $names = $hospital->services()->active()->orderBy('name')->pluck('name');
        if ($names->isEmpty()) {
            return $language === self::LANGUAGE_SWAHILI
                ? 'Hakuna huduma zinazopatikana kwa sasa. Tafadhali wasiliana na hospitali.'
                : 'There are no services available to book right now. Please contact the hospital.';
        }

        $requestedService = $this->requestedServicePhrase($message);
        $suggestions = $this->suggestedAvailableServices($requestedService, $names);
        $suggestionPrompt = $suggestions === []
            ? ' '
            : ' Did you mean '.implode(' or ', $suggestions).'? ';

        return $language === self::LANGUAGE_SWAHILI
            ? sprintf(
                'Sikuweza kutambua huduma hiyo. Huduma zinazopatikana katika %s: %s. Unahitaji huduma gani?',
                $hospital->name,
                $names->implode(', '),
            )
            : sprintf(
                "I'm not quite sure what you meant by '%s'.%s Here is a list of our available services to choose from: %s. Which service would you like?",
                $requestedService ?? 'that service',
                rtrim($suggestionPrompt),
                $names->implode(', '),
            );
    }

    /**
     * @param  \Illuminate\Support\Collection<int, string>  $serviceNames
     * @return array<int, string>
     */
    private function suggestedAvailableServices(
        ?string $requestedService,
        \Illuminate\Support\Collection $serviceNames,
    ): array {
        if ($requestedService === null) {
            return [];
        }

        $requestedTokens = $this->meaningfulTokens($requestedService);
        if ($requestedTokens === []) {
            return [];
        }

        return $serviceNames
            ->filter(fn (string $serviceName): bool => array_intersect(
                $requestedTokens,
                $this->meaningfulTokens($serviceName),
            ) !== [])
            ->take(2)
            ->values()
            ->all();
    }

    private function requestedServicePhrase(string $message): ?string
    {
        $phrase = preg_replace(
            '/^\s*(?:(?:please\s+)?i\s+(?:want|would like)\s+to\s+book|i\s+need(?:\s+to\s+book)?|can\s+i\s+book|book|schedule|reserve)\s+/iu',
            '',
            trim($message),
        );
        $phrase = preg_replace('/^(?:a|an|the)\s+/iu', '', (string) $phrase);
        $phrase = preg_replace('/\s+(?:appointment|for me|please)[?.!,;]*$/iu', '', (string) $phrase);
        $phrase = trim((string) preg_replace('/[?.!,;]+$/u', '', (string) $phrase));

        return in_array(mb_strtolower($phrase), ['service', 'services', 'doctor', 'appointment'], true)
            ? null
            : ($phrase !== '' ? $phrase : null);
    }

    private function hasAmbiguousServiceMatch(string $message, Hospital $hospital): bool
    {
        $requestedService = $this->requestedServicePhrase($message);
        if ($requestedService === null) {
            return false;
        }

        $normalizedRequest = $this->normalize($requestedService);
        $matchingServices = $hospital->services()
            ->active()
            ->get()
            ->filter(fn (Service $service): bool => preg_match(
                '/(?<![\pL\pN])'.preg_quote($normalizedRequest, '/').'(?![\pL\pN])/u',
                $this->normalize($service->name),
            ) === 1);

        return $matchingServices->count() > 1;
    }

    private function bookingSummary(array $state, Hospital $hospital): string
    {
        $service = $this->serviceById((int) $state['service_id'], $hospital);
        $doctor = $this->eligibleDoctors($hospital, $service)->firstWhere('id', (int) $state['doctor_id']);
        $paymentAmount = (float) ($service->price ?? 0);
        $paymentAmountSummary = '';
        if ($hospital->requiresOnlinePayment() && $hospital->hasFeature('mpesa') && $paymentAmount > 0) {
            $paymentAmountSummary = sprintf(
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? ' Kiasi cha M-Pesa ni KSh %s.'
                    : ' M-Pesa amount: KSh %s.',
                number_format($paymentAmount, 2, '.', ','),
            );
        } elseif ($hospital->bookingPaymentMode() === Hospital::BOOKING_PAYMENT_MODE_CASH && $paymentAmount > 0) {
            $paymentAmountSummary = sprintf(
                $state['language'] === self::LANGUAGE_SWAHILI
                    ? ' Malipo ya KSh %s yatafanywa hospitalini.'
                    : ' Payment of KSh %s is due at the hospital.',
                number_format($paymentAmount, 2, '.', ','),
            );
        }
        $date = $state['language'] === self::LANGUAGE_SWAHILI
            ? CarbonImmutable::parse((string) $state['date'])->format('d/m/Y')
            : CarbonImmutable::parse((string) $state['date'])->toFormattedDateString();

        return $state['language'] === self::LANGUAGE_SWAHILI
            ? sprintf(
                'Tafadhali thibitisha: %s kwa miadi na %s tarehe %s saa %s kwa %s, simu %s.',
                $service->name,
                $doctor?->name ?? 'daktari uliyemchagua',
                $date,
                $state['time'],
                $state['patient_name'],
                $state['patient_phone'],
            ).$paymentAmountSummary
            : sprintf(
                'Please confirm: %s with %s on %s at %s for %s, phone %s.',
                $service->name,
                $doctor?->name ?? 'your selected doctor',
                $date,
                $state['time'],
                $state['patient_name'],
                $state['patient_phone'],
            ).$paymentAmountSummary;
    }

    private function appointmentConfirmationMessage(
        AppointmentRequest $appointment,
        Hospital $hospital,
        string $language,
    ): string {
        $service = $appointment->service?->name ?? $appointment->reason;
        $doctor = $appointment->doctor?->name ?? 'Not assigned';
        $isSwahili = $language === self::LANGUAGE_SWAHILI;
        $date = $isSwahili
            ? ($appointment->preferred_date?->format('d/m/Y') ?? 'Haijawekwa')
            : ($appointment->preferred_date?->format('l, F j, Y') ?? 'Not set');
        $time = filled($appointment->slot_start_time)
            ? CarbonImmutable::parse($appointment->slot_start_time)->format('g:i A')
            : ($isSwahili ? 'Itapangwa' : 'To be arranged');
        $location = trim(implode(', ', array_filter([$hospital->name, $hospital->address])));
        $reminder = $hospital->reminder_enabled && $this->sms->isConfigured()
            ? ($isSwahili
                ? sprintf('Ujumbe wa SMS utakutumwa saa %d kabla ya miadi.', (int) ($hospital->reminder_hours_before ?? 24))
                : sprintf('An SMS reminder is scheduled %d hours before your appointment.', (int) ($hospital->reminder_hours_before ?? 24)))
            : ($hospital->reminder_enabled
                ? ($isSwahili
                    ? 'Kwa sasa, hakuna ukumbusho wa SMS uliopangwa. Tafadhali hifadhi taarifa hizi za miadi.'
                    : 'No SMS reminder is scheduled right now. Please save these appointment details.')
                : ($isSwahili ? 'Ujumbe wa SMS wa ukumbusho umezimwa kwa sasa.' : 'SMS reminders are currently disabled.'));

        return implode("\n", [
            $isSwahili ? 'Miadi yako imethibitishwa.' : 'Your appointment is confirmed.',
            ($isSwahili ? 'Nambari ya rejea: ' : 'Booking reference: ').$appointment->booking_reference,
            ($isSwahili ? 'Huduma: ' : 'Service: ').$service,
            ($isSwahili ? 'Daktari: ' : 'Doctor: ').$doctor,
            ($isSwahili ? 'Tarehe: ' : 'Date: ').$date,
            ($isSwahili ? 'Saa: ' : 'Time: ').$time,
            ($isSwahili ? 'Mahali: ' : 'Location: ').$location,
            $reminder,
            $isSwahili ? 'Tafadhali fika dakika 15 mapema.' : 'Please arrive 15 minutes early.',
            ($isSwahili ? 'Simu: ' : 'Phone: ').$appointment->phone,
            $this->appointmentPortalLinks($appointment),
        ]);
    }

    private function appointmentPortalLinks(AppointmentRequest $appointment): string
    {
        $portalUrl = URL::temporarySignedRoute(
            'patient-portal.show',
            now()->addDays(7),
            ['appointment' => $appointment->id],
        );
        $links = ['Manage your appointment: '.$portalUrl];

        if ($appointment->status === AppointmentRequest::STATUS_CONFIRMED && filled($appointment->intake_token)) {
            $links[] = 'Before your visit, please fill this short form (takes 1 minute): '
                .route('intake.show', ['token' => $appointment->intake_token]);
        }

        return implode("\n", $links);
    }

    private function serviceById(int $serviceId, Hospital $hospital): Service
    {
        return $hospital->services()->active()->findOrFail($serviceId);
    }

    /**
     * @return Collection<int, User>
     */
    private function eligibleDoctors(Hospital $hospital, ?Service $service): Collection
    {
        $specialty = $this->requiredSpecialty($service);
        if ($specialty !== null) {
            $specialtyDoctors = $this->specialtyDoctors($hospital, $specialty);
            if ($specialtyDoctors->isNotEmpty()) {
                return $specialtyDoctors;
            }
        }

        return $this->activeDoctors($hospital)
            ->orderBy('name')
            ->get();
    }

    private function specialtyDoctors(Hospital $hospital, string $specialty): Collection
    {
        $normalizedSpecialty = $this->normalizeSpecialty($specialty);

        return $this->activeDoctors($hospital)
            ->get()
            ->filter(fn (User $doctor): bool => $this->specialtiesMatch(
                $normalizedSpecialty,
                $this->normalizeSpecialty((string) $doctor->specialization),
            ))
            ->sortBy('name')
            ->values();
    }

    private function specialtiesMatch(string $requiredSpecialty, string $doctorSpecialty): bool
    {
        if ($requiredSpecialty === '' || $doctorSpecialty === '') {
            return false;
        }

        return $requiredSpecialty === $doctorSpecialty
            || str_contains($requiredSpecialty, $doctorSpecialty)
            || str_contains($doctorSpecialty, $requiredSpecialty)
            || substr($requiredSpecialty, 0, 4) === substr($doctorSpecialty, 0, 4);
    }

    private function normalizeSpecialty(string $specialty): string
    {
        return trim(mb_strtolower($specialty));
    }

    private function activeDoctors(Hospital $hospital): HasMany
    {
        return $hospital->users()
            ->where('is_doctor', true)
            ->where('is_active', true);
    }

    private function requiredSpecialty(?Service $service): ?string
    {
        return filled($service?->requires_specialty)
            ? trim((string) $service->requires_specialty)
            : null;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function offerBookingAlternatives(
        string $sessionId,
        string $channel,
        string $message,
        Hospital $hospital,
        array $state,
    ): ChatResponse {
        $doctor = $hospital->users()->findOrFail((int) $state['doctor_id']);
        $requestedDate = CarbonImmutable::parse((string) $state['date']);
        $availableTimes = array_slice(
            $this->availableTimesForDate((int) $doctor->id, $requestedDate->toDateString()),
            0,
            5,
        );

        if ($availableTimes !== []) {
            $state['state'] = self::STATE_COLLECTING;
            $state['time'] = null;
            $times = implode(', ', $availableTimes);

            return $this->respond(
                $sessionId,
                $channel,
                $message,
                sprintf(
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? 'Muda huo haupatikani. Nafasi za karibu zaidi kwa %s tarehe %s ni: %s. Ni ipi inayokufaa?'
                        : "That time isn't available. The nearest available times with %s on %s are: %s. Which works for you?",
                    $doctor->name,
                    $state['language'] === self::LANGUAGE_SWAHILI
                        ? $requestedDate->format('d/m/Y')
                        : $requestedDate->format('F j'),
                    $times,
                ),
                $state,
                quickReplies: $this->timeQuickReplies($state),
            );
        }

        $searchFrom = $requestedDate->greaterThan(CarbonImmutable::today())
            ? $requestedDate->addDay()
            : CarbonImmutable::tomorrow();
        $availableDates = [];
        for ($dayOffset = 0; $dayOffset < 90 && count($availableDates) < 3; $dayOffset++) {
            $date = $searchFrom->addDays($dayOffset);
            if ($this->availableTimesForDate((int) $doctor->id, $date->toDateString()) !== []) {
                $availableDates[] = $date;
            }
        }

        $state['state'] = self::STATE_COLLECTING;
        $state['date'] = null;
        $state['time'] = null;
        $isSwahili = $state['language'] === self::LANGUAGE_SWAHILI;

        if ($availableDates === []) {
            $response = $isSwahili
                ? sprintf(
                    '%s hapatikani tarehe %s, na hakuna nafasi nyingine zilizopatikana. Tafadhali chagua daktari mwingine au wasiliana na hospitali.',
                    $doctor->name,
                    $requestedDate->format('d/m/Y'),
                )
                : sprintf(
                    '%s has no available slots on %s, and no upcoming times were found. Please choose another doctor or contact the hospital.',
                    $doctor->name,
                    $requestedDate->format('F j'),
                );
        } else {
            if ($isSwahili) {
                $dateList = implode(', ', array_map(
                    fn (CarbonImmutable $date): string => $date->format('d/m/Y'),
                    $availableDates,
                ));
                $response = sprintf(
                    '%s hapatikani tarehe %s. Tarehe zinazofuata zenye nafasi ni %s. Tafadhali chagua tarehe moja.',
                    $doctor->name,
                    $requestedDate->format('d/m/Y'),
                    $dateList,
                );
            } else {
                $formattedDates = array_map(
                    fn (CarbonImmutable $date): string => $date->format('l F j').' ('.$date->format('d/m/Y').')',
                    $availableDates,
                );
                $lastDate = array_pop($formattedDates);
                $dateList = $formattedDates === []
                    ? $lastDate
                    : implode(', ', $formattedDates).' or '.$lastDate;
                $response = sprintf(
                    '%s has no available slots on %s. The next available dates are %s. Which date works for you?',
                    $doctor->name,
                    $requestedDate->format('l F j'),
                    $dateList,
                );
            }
        }

        return $this->respond(
            $sessionId,
            $channel,
            $message,
            $response,
            $state,
            quickReplies: $this->dateQuickRepliesForDates($availableDates, $state['language']),
        );
    }

    private function normalize(string $value): string
    {
        $normalized = mb_strtolower($value);

        return trim((string) preg_replace('/[^\pL\pN]+/u', ' ', $normalized));
    }

    private function isBroadServicesOverview(string $message): bool
    {
        return preg_match(
            '/^\s*(?:services?|huduma)\s*[?!.]*\s*$'
                .'|\b(?:what|which|list|show|tell me|give me|i asked for)\b.{0,50}\b(?:services?|treatments?|huduma)\b'
                .'|\b(?:services?|treatments?|huduma)\b.{0,50}\b(?:offered|available|offer|provide|list|zipo|ni zipi)\b'
                .'|\b(?:all services|full service list|services overview|huduma zenu|huduma gani)\b/iu',
            $message,
        ) === 1;
    }

    private function isGeneralServiceCatalogQuestion(string $message, Hospital $hospital): bool
    {
        return $this->isBroadServicesOverview($message)
            && ! $this->hasSpecificServiceReference($message, $hospital);
    }

    private function serviceForInquiry(string $message, Hospital $hospital): ?Service
    {
        if ($this->isGeneralServiceCatalogQuestion($message, $hospital)) {
            return null;
        }

        return $this->extractService($message, $hospital);
    }

    /**
     * @return Collection<int, Service>
     */
    private function servicesForInquiry(string $message, Hospital $hospital): Collection
    {
        if ($this->isGeneralServiceCatalogQuestion($message, $hospital)) {
            return new Collection;
        }

        $normalizedMessage = $this->normalize($message);
        $matchedAliases = collect(array_keys($this->serviceAliases()))
            ->map(fn (string $alias): string => $this->normalize($alias))
            ->filter(function (string $alias) use ($message, $normalizedMessage): bool {
                if ($alias === ''
                    || preg_match('/(?<![\pL\pN])'.preg_quote($alias, '/').'(?![\pL\pN])/u', $normalizedMessage) !== 1
                ) {
                    return false;
                }

                return $alias !== 'scan'
                    || count($this->meaningfulTokens($this->requestedServicePhrase($message) ?? $message)) <= 1;
            })
            ->unique()
            ->values();

        $matchedAliases = $matchedAliases->reject(function (string $alias) use ($matchedAliases): bool {
            return $matchedAliases->contains(
                fn (string $otherAlias): bool => $alias !== $otherAlias
                    && mb_strlen($otherAlias) > mb_strlen($alias)
                    && str_contains(' '.$otherAlias.' ', ' '.$alias.' '),
            );
        })->values();

        if ($matchedAliases->isEmpty()) {
            return new Collection;
        }

        return $hospital->services()
            ->active()
            ->orderBy('id')
            ->get()
            ->filter(function (Service $service) use ($matchedAliases): bool {
                $normalizedName = $this->normalize($service->name);

                foreach ($matchedAliases as $alias) {
                    if (preg_match(
                        '/(?<![\pL\pN])'.preg_quote($alias, '/').'(?![\pL\pN])/u',
                        $normalizedName,
                    ) === 1) {
                        return true;
                    }
                }

                return false;
            })
            ->values();
    }

    private function hasSpecificServiceReference(string $message, Hospital $hospital): bool
    {
        $genericTerms = [
            'all',
            'asked',
            'at',
            'available',
            'do',
            'for',
            'give',
            'have',
            'hospital',
            'list',
            'offer',
            'offered',
            'pearl',
            'provide',
            'service',
            'services',
            'show',
            'tell',
            'the',
            'treatment',
            'treatments',
            'what',
            'which',
            'you',
        ];
        $queryTerms = array_values(array_diff($this->meaningfulTokens($message), $genericTerms));

        if ($queryTerms === []) {
            return false;
        }

        $serviceTerms = $hospital->services()
            ->active()
            ->pluck('name')
            ->flatMap(fn (string $serviceName): array => $this->meaningfulTokens($serviceName))
            ->unique()
            ->all();

        foreach ($queryTerms as $queryTerm) {
            foreach ($serviceTerms as $serviceTerm) {
                if ($queryTerm === $serviceTerm
                    || (mb_strlen($queryTerm) >= 4
                        && FuzzyMatcher::similarityPercentage($queryTerm, $serviceTerm) > 80)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isInsuranceQuestion(string $message): bool
    {
        $mentionsInsurance = preg_match('/\b(?:insurance|insurer|medical cover|health cover)\b/iu', $message) === 1;
        $asksAcceptance = preg_match('/\b(?:accept|take|cover)\b/iu', $message) === 1;

        return ($mentionsInsurance && $asksAcceptance)
            || preg_match('/\bdo you accept\b/iu', $message) === 1;
    }

    private function extractInsuranceProvider(string $message): ?string
    {
        if (preg_match(
            '/\b(?:accept|take|cover)\s+(?:the\s+)?(.+?)[?.!,]*$/iu',
            $message,
            $matches,
        ) !== 1) {
            return null;
        }

        $provider = preg_replace(
            '/\s+(?:insurance|insurer|medical cover|health cover|insurance plan)(?:\s+for\s+.*)?$/iu',
            '',
            trim($matches[1]),
        );
        $provider = preg_replace('/\s+(?:for|with|on)\s+.*$/iu', '', $provider ?? '');
        $provider = trim($provider ?? '', " \t\n\r\0\x0B,.;:!?");
        if ($provider === ''
            || preg_match('/^(?:my|your|insurance|insurer|medical|health|cover)$/iu', $provider) === 1
        ) {
            return null;
        }

        return mb_substr($provider, 0, 80);
    }

    private function isServiceInquiry(string $message): bool
    {
        return preg_match(
            '/\b(?:do you have|do you offer|do you provide|is there|are there|is .{1,50} available|tell me about)\b'
                .'|\bwhat\b.{0,50}\b(?:services?|treatments?)\b/iu',
            $message,
        ) === 1;
    }

    private function greetingResponse(
        Hospital $hospital,
        string $language,
        ?string $patientName = null,
        bool $returning = false,
    ): string {
        if ($returning && filled($patientName)) {
            return $language === self::LANGUAGE_SWAHILI
                ? sprintf('Karibu tena, %s! Nikusaidie nini leo?', $patientName)
                : sprintf('Welcome back, %s! How can I help you today?', $patientName);
        }

        return $language === self::LANGUAGE_SWAHILI
            ? sprintf(
                'Habari! 👋🏾 Mimi ni %s, msaidizi wa afya wa %s. Naweza kukusaidia kuweka miadi, kuangalia upatikanaji wa daktari, au kujibu maswali kuhusu huduma zetu.',
                $hospital->chatbotName() ?? 'Assistant',
                $hospital->name,
            )
            : sprintf(
                "Hello! 👋🏾 I'm %s, %s's AI health assistant. How can I help you today? I can help you book an appointment, check doctor availability, or answer any questions about our services.",
                $hospital->chatbotName() ?? 'Assistant',
                $hospital->name,
            );
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{message: string, quickReplies: array<int, array{id: string, label: string, value: string}>}
     */
    private function patientGreeting(
        string $sessionId,
        Hospital $hospital,
        string $language,
        Patient $patient,
        bool $returning,
        array &$state,
    ): array {
        $recentAppointment = $returning
            ? AppointmentRequest::withoutGlobalScope('hospital')
                ->where('hospital_id', $hospital->id)
                ->where('session_id', $sessionId)
                ->whereIn('status', [AppointmentRequest::STATUS_CONFIRMED, AppointmentRequest::STATUS_COMPLETED])
                ->whereBetween('preferred_date', [now()->subMonths(3)->toDateString(), now()->subDay()->toDateString()])
                ->whereNotNull('service_id')
                ->latest('preferred_date')
                ->first()
            : null;
        $patientName = $patient->name ?: $recentAppointment?->name;
        $message = $this->greetingResponse(
            $hospital,
            $language,
            $patientName,
            returning: $returning && filled($patientName),
        );
        $quickReplies = [];

        if ($recentAppointment !== null && $recentAppointment->service_id !== null) {
            $service = Service::query()
                ->where('hospital_id', $hospital->id)
                ->active()
                ->whereKey($recentAppointment->service_id)
                ->first();

            if ($service !== null) {
                $state['offered_service_id'] = $service->id;
                $message .= $language === self::LANGUAGE_SWAHILI
                    ? ' Je, ungependa kuweka tena miadi ya '.$service->name.'?'
                    : ' Would you like to rebook '.$service->name.'?';
                $quickReplies = $this->yesNoQuickReplies($language);
            }
        }

        return ['message' => $message, 'quickReplies' => $quickReplies];
    }

    private function rememberPatient(
        string $profileIdentity,
        string $channel,
        string $message,
        array $state,
    ): Patient {
        $hospital = hospital();
        if (! $hospital instanceof Hospital) {
            throw new RuntimeException('A hospital context is required to remember chat preferences.');
        }

        $identityHash = hash('sha256', implode(':', [
            $hospital->id,
            $channel,
            $profileIdentity,
        ]));
        $patient = Patient::query()->firstOrNew([
            'channel' => $channel,
            'identity_hash' => $identityHash,
        ]);
        if (! $patient->exists) {
            $patient->preferred_language = $state['language'];
        }

        $introducedName = $this->extractIntroducedName($message);
        if ($introducedName !== null && blank($patient->name)) {
            $patient->name = $introducedName;
        }

        return $patient;
    }

    private function extractIntroducedName(string $message): ?string
    {
        if (preg_match(
            '/^\s*(?:(?:hello|hi)\s*,?\s*)?(?:my name is|call me|i am|i\'m|am)\s+([\pL][\pL\'’-]*(?:\s+[\pL][\pL\'’-]*){0,2})\s*[.!?]*\s*$/iu',
            $message,
            $matches,
        ) !== 1) {
            return null;
        }

        $name = trim($matches[1]);
        $firstName = mb_strtolower(strtok($name, ' ') ?: '');

        return in_array($firstName, [
            'doing', 'feeling', 'fine', 'good', 'here', 'having', 'looking',
            'not', 'okay', 'ready', 'sick', 'sorry', 'tired', 'unwell', 'well',
        ], true)
            ? null
            : $name;
    }

    private function isSelfIntroduction(string $message): bool
    {
        return $this->extractIntroducedName($message) !== null;
    }

    private function isCorrectionMessage(string $message): bool
    {
        return preg_match(
            '/\b(?:i\s+did\s+not\s+say\s+that|i\s+didn[\'’]t\s+say\s+that|i\s+never\s+said\s+that|that[\'’]s\s+not\s+what\s+i\s+said|that\s+is\s+not\s+what\s+i\s+said|you\s+misunderstood)\b/iu',
            $message,
        ) === 1;
    }

    private function recentAssistantGreeting(?Conversation $conversation): bool
    {
        if ($conversation === null
            || $conversation->created_at === null
            || $conversation->created_at->lessThan(now()->subMinutes(self::SESSION_TIMEOUT_MINUTES))
        ) {
            return false;
        }

        $response = ltrim((string) $conversation->ai_response);

        return Str::startsWith($response, ['Hello! 👋🏾', 'Welcome back, ', 'Habari! 👋🏾', 'Karibu tena, ']);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function isFaqTopicChangeDuringCollection(string $message, string $intent, array $state): bool
    {
        return $state['state'] === self::STATE_COLLECTING
            && DateParser::parse($message) === null
            && (
                in_array($intent, ['services', 'doctors', 'hours', 'location', 'contact', 'pricing'], true)
                || $this->isServiceInquiry($message)
            );
    }

    private function isAwaitingBookingDateOrTime(array $state): bool
    {
        return $state['state'] === self::STATE_COLLECTING
            && in_array($this->nextMissingField($state), ['date', 'time'], true);
    }

    private function isBookingCancellationMessage(string $message, string $intent): bool
    {
        return in_array($intent, ['cancel', 'no'], true)
            || preg_match(
                '/\b(?:not\s+booking|not\s+going\s+to\s+book|do\s+not\s+want\s+to\s+book|don[\'’]t\s+want\s+to\s+book|stop\s+booking)\b/iu',
                $message,
            ) === 1;
    }

    private function isQuestionLikeMessage(string $message): bool
    {
        return str_contains($message, '?')
            || preg_match(
                '/^\s*(?:am|are|can|could|did|do|does|has|have|how|is|was|were|what|when|where|which|who|why|will|would)\b/iu',
                $message,
            ) === 1;
    }

    /**
     * @return array<int, string>
     */
    private function specialtyTermsForMessage(string $message): array
    {
        $normalizedMessage = mb_strtolower($message);

        return match (true) {
            preg_match('/\b(dentist|dentists|dental|daktari wa meno|madaktari wa meno)\b/iu', $normalizedMessage) === 1 => ['dent', 'oral'],
            preg_match('/\b(ob\/gyn|obstetrician|gynecologist|gynaecologist|maternity)\b/iu', $normalizedMessage) === 1 => ['obstetric', 'gynec', 'gynaec'],
            preg_match('/\b(radiologist|radiology)\b/iu', $normalizedMessage) === 1 => ['radiolog'],
            preg_match('/\b(physiotherapist|physiotherapy)\b/iu', $normalizedMessage) === 1 => ['physiotherap'],
            preg_match('/\b(oncolo(?:gist|gy))\b/iu', $normalizedMessage) === 1 => ['oncolog'],
            preg_match('/\b(?:pediatrician|paediatrician|pediatrics|paediatrics)\b/iu', $normalizedMessage) === 1 => ['pediatric', 'paediatric'],
            preg_match('/\b(neurolog(?:ist|y))\b/iu', $normalizedMessage) === 1 => ['neurolog'],
            preg_match('/\b(psychiatr(?:ist|y))\b/iu', $normalizedMessage) === 1 => ['psychiatr'],
            preg_match('/\b(urolog(?:ist|y))\b/iu', $normalizedMessage) === 1 => ['urolog'],
            preg_match('/\b(orthopedic|orthopaedic|orthopedist|orthopaedist)\b/iu', $normalizedMessage) === 1 => ['orthop', 'orthopaed'],
            preg_match('/\b(cardiolog(?:ist|y))\b/iu', $normalizedMessage) === 1 => ['cardiolog'],
            preg_match('/\b(nephrolog(?:ist|y))\b/iu', $normalizedMessage) === 1 => ['nephrolog'],
            preg_match('/\b(gastroenterolog(?:ist|y))\b/iu', $normalizedMessage) === 1 => ['gastroenterolog'],
            preg_match('/\b(fertility specialist|fertility)\b/iu', $normalizedMessage) === 1 => ['fertility'],
            preg_match('/\b(optometrist|optometry)\b/iu', $normalizedMessage) === 1 => ['optometr'],
            preg_match('/\b(occupational therapist|occupational therapy)\b/iu', $normalizedMessage) === 1 => ['occupational therapist'],
            preg_match('/\b(pharmacist|pharmacy)\b/iu', $normalizedMessage) === 1 => ['pharmac'],
            preg_match('/\b(surgeon|surgery)\b/iu', $normalizedMessage) === 1 => ['surgeon'],
            preg_match('/\bENT(?:\s+specialist|\s+clinic)?\b/iu', $normalizedMessage) === 1 => ['ent'],
            default => [],
        };
    }

    /**
     * @return Collection<int, User>
     */
    private function doctorsMatchingIntent(Hospital $hospital, string $message): Collection
    {
        $doctors = $hospital->doctors()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
        $specialtyTerms = $this->specialtyTermsForMessage($message);

        return $specialtyTerms === []
            ? $doctors
            : $doctors->filter(
                fn (User $doctor): bool => collect($specialtyTerms)
                    ->contains(fn (string $term): bool => str_contains(
                        mb_strtolower((string) $doctor->specialization),
                        $term,
                    )),
            )->values();
    }

    private function isVagueServiceRequest(string $message): bool
    {
        return preg_match(
            '/\b(?:thing|something|service)\b.{0,50}\b(?:stomach|abdomen|tummy|belly|tumbo)\b|\b(?:stomach|abdomen|tummy|belly|tumbo)\b.{0,50}\b(?:thing|something|service)\b/iu',
            $message,
        ) === 1;
    }

    private function serviceInquiryResponse(
        Service $service,
        Hospital $hospital,
        string $language,
        ?string $knowledgeAnswer = null,
    ): string {
        if (filled($knowledgeAnswer)) {
            return $language === self::LANGUAGE_SWAHILI
                ? trim($knowledgeAnswer).' Je, ungependa kuweka miadi ya '.$service->name.'?'
                : trim($knowledgeAnswer).' Would you like help booking '.$service->name.'?';
        }

        $details = [];
        if (filled($service->description)) {
            $details[] = trim((string) $service->description);
        }
        if ((float) $service->price > 0) {
            $details[] = 'KES '.number_format((float) $service->price, 2);
        }
        if ((int) $service->duration_minutes > 0) {
            $details[] = sprintf('usually takes %d minutes', (int) $service->duration_minutes);
        }

        if ($language === self::LANGUAGE_SWAHILI) {
            $detail = $details === [] ? '' : ' ('.implode('; ', $details).')';

            return sprintf(
                'Ndiyo, %s inapatikana katika %s%s. Je, ungependa kuweka miadi au una swali lingine?',
                $service->name,
                $hospital->name,
                $detail,
            );
        }

        $detail = $details === [] ? '' : ' ('.implode('; ', $details).')';

        return sprintf(
            'Yes, we offer %s%s at %s. Would you like to book an appointment, or do you have another question?',
            $service->name,
            $detail,
            $hospital->name,
        );
    }

    /**
     * @param  Collection<int, Service>  $services
     */
    private function serviceOptionsInquiryResponse(
        Collection $services,
        Hospital $hospital,
        string $language,
    ): string {
        $serviceNames = $services->pluck('name')->implode(', ');

        return $language === self::LANGUAGE_SWAHILI
            ? sprintf(
                'Ndiyo, tunatoa %s katika %s. Ungependa kusaidiwa kuweka miadi ya mojawapo ya huduma hizi?',
                $serviceNames,
                $hospital->name,
            )
            : sprintf(
                'Yes, we offer %s at %s. Would you like help booking one of these services?',
                $serviceNames,
                $hospital->name,
            );
    }

    private function serviceCatalogResponse(Hospital $hospital, string $language): string
    {
        $services = $hospital->services()->active()->orderBy('name')->pluck('name');

        if ($services->isEmpty()) {
            return sprintf(
                $language === self::LANGUAGE_SWAHILI
                    ? '%s haina huduma zilizoorodheshwa kwa sasa. Tafadhali wasiliana na hospitali kwa msaada.'
                    : '%s has no active services listed right now. Please contact the hospital for help.',
                $hospital->name,
            );
        }

        return sprintf(
            $language === self::LANGUAGE_SWAHILI
                ? 'Huduma zinazopatikana katika %s ni: %s.'
                : 'Available services at %s: %s.',
            $hospital->name,
            $services->implode(', '),
        );
    }

    private function serviceClarificationResponse(string $message, Hospital $hospital, string $language): string
    {
        $suggestions = $this->knowledgeBase->suggestServices($message);
        if ($suggestions === []) {
            $suggestions = $hospital->services()
                ->active()
                ->orderBy('name')
                ->limit(3)
                ->pluck('name')
                ->all();
        }

        if ($suggestions === []) {
            return $language === self::LANGUAGE_SWAHILI
                ? 'Sina uhakika unamaanisha huduma gani. Tafadhali eleza zaidi, au wasiliana na hospitali kwa msaada.'
                : "I'm not sure which service you mean. Could you tell me a little more, or contact the hospital for help?";
        }

        $suggestedServices = implode(', ', $suggestions);

        return $language === self::LANGUAGE_SWAHILI
            ? 'Sina uhakika unamaanisha huduma gani. Je, unamaanisha '.$suggestedServices.' au huduma nyingine?'
            : "I'm not sure which service you mean. Do you mean ".$suggestedServices.', or something else?';
    }

    private function isDoctorScheduleQuestion(string $message): bool
    {
        return preg_match('/\b(?:when|what days?|which days?|weekly schedule|schedule|availability|available)\b/iu', $message) === 1;
    }

    /**
     * @param  Collection<int, User>  $doctors
     */
    private function doctorWeeklyScheduleResponse(Hospital $hospital, Collection $doctors, string $language): string
    {
        $doctorIds = $doctors->pluck('id')->all();
        $availabilities = $doctorIds === []
            ? collect()
            : $hospital->availabilities()
                ->where('hospital_id', $hospital->id)
                ->whereIn('doctor_id', $doctorIds)
                ->where('is_active', true)
                ->whereHas('doctor', fn ($query) => $query
                    ->where('hospital_id', $hospital->id)
                    ->where('is_doctor', true)
                    ->where('is_active', true))
                ->with(['doctor' => fn ($query) => $query
                    ->where('hospital_id', $hospital->id)
                    ->where('is_doctor', true)
                    ->where('is_active', true)])
                ->orderBy('doctor_id')
                ->orderBy('day_of_week')
                ->orderBy('start_time')
                ->get();

        if ($availabilities->isEmpty()) {
            $specialists = $doctors->pluck('name')->implode(', ');

            return $language === self::LANGUAGE_SWAHILI
                ? 'Saa za kila wiki za '.($specialists ?: 'madaktari hawa').' hazijaorodheshwa. Tafadhali wasiliana na hospitali kuthibitisha ratiba.'
                : 'I could not find published weekly hours for '.($specialists ?: 'this specialist').'. Please contact the hospital to confirm the schedule.';
        }

        $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $scheduleLines = $availabilities
            ->filter(fn ($availability): bool => $availability->doctor !== null)
            ->groupBy('doctor_id')
            ->map(function (Collection $doctorAvailabilities) use ($days): string {
                $doctorName = $doctorAvailabilities->first()->doctor->name;
                $times = $doctorAvailabilities
                    ->map(fn ($availability): string => sprintf(
                        '%s %s to %s',
                        $days[(int) $availability->day_of_week] ?? 'Day '.$availability->day_of_week,
                        CarbonImmutable::parse($availability->start_time)->format('g:i A'),
                        CarbonImmutable::parse($availability->end_time)->format('g:i A'),
                    ))
                    ->implode('; ');

                return $doctorName.' is available '.$times;
            })
            ->values()
            ->implode('. ');

        return $language === self::LANGUAGE_SWAHILI
            ? $scheduleLines.'. Tafadhali niambie ikiwa ungependa kuweka miadi.'
            : $scheduleLines.'. Let me know if you would like to book an appointment.';
    }

    /**
     * @return array<int, string>
     */
    private function meaningfulTokens(string $value): array
    {
        return array_values(array_filter(
            explode(' ', $this->normalize($value)),
            fn (string $token): bool => mb_strlen($token) >= 3,
        ));
    }

    private function nextMissingField(array $state): ?string
    {
        foreach (array_keys(self::FIELD_PROMPTS) as $field) {
            if (! filled($state[$field] ?? null)) {
                return $field;
            }
        }

        return null;
    }

    private function sessionId(string $channelId, string $channel): string
    {
        if ($channel === 'whatsapp') {
            $phone = $this->mpesa->normalisePhone($channelId);

            return 'whatsapp:'.$phone;
        }

        return $channelId;
    }

    private function latestConversation(string $channelId, string $channel): ?Conversation
    {
        return Conversation::query()
            ->where('session_id', $this->sessionId($channelId, $channel))
            ->where('channel', $channel)
            ->where(function ($query): void {
                $query->whereNull('chat_state->system_event')
                    ->orWhereNotIn('chat_state->system_event', ['payment_receipt', 'receipt_ready']);
            })
            ->latest('id')
            ->first();
    }

    private function latestStateConversation(
        string $sessionId,
        string $channel,
        bool $lockForUpdate = false,
    ): ?Conversation {
        $query = Conversation::query()
            ->where('session_id', $sessionId)
            ->where('channel', $channel)
            ->whereNotNull('chat_state')
            ->where(function ($query): void {
                $query->whereNull('chat_state->system_event')
                    ->orWhereNotIn('chat_state->system_event', ['payment_receipt', 'receipt_ready']);
            })
            ->latest('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    private function conversationHasExpired(?Conversation $conversation): bool
    {
        if ($conversation === null
            || data_get($conversation->chat_state, 'state') === self::STATE_PAYMENT_PENDING
        ) {
            return false;
        }

        $lastActivity = $conversation->chat_state_updated_at ?? $conversation->updated_at;

        return $lastActivity !== null
            && $lastActivity->lessThanOrEqualTo(now()->subMinutes(self::SESSION_TIMEOUT_MINUTES));
    }

    /**
     * @return array<string, mixed>
     */
    private function persistedState(string $channelId, string $channel): array
    {
        $sessionId = $this->sessionId($channelId, $channel);
        $conversation = $this->latestStateConversation($sessionId, $channel);

        if (! $conversation || ! is_array($conversation->chat_state)) {
            return $this->emptyState();
        }

        return $this->validatedState($conversation->chat_state, $channelId, $channel);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function validatedState(array $state, string $channelId, string $channel): array
    {
        $allowedKeys = [
            'state',
            'language',
            'state_version',
            'service_id',
            'offered_service_id',
            'doctor_id',
            'date',
            'time',
            'patient_name',
            'patient_phone',
            'patient_email',
            'appointment_id',
            'lifecycle_action',
            'lifecycle_appointment_id',
            'appointment_candidates',
            'lifecycle_date',
            'lifecycle_time',
            'escalation_pending',
            'pending_escalation_message',
            'unrecognized_message_count',
            'summary',
        ];
        $validStates = [
            self::STATE_IDLE,
            self::STATE_IDENTIFYING,
            self::STATE_COLLECTING,
            self::STATE_CONFIRMING,
            self::STATE_PAYMENT_CHOICE,
            self::STATE_PAYMENT_PENDING,
            self::STATE_COMPLETED,
            self::STATE_CANCELLED,
            self::STATE_LIFECYCLE_SELECT,
            self::STATE_LIFECYCLE_CANCEL_CONFIRM,
            self::STATE_LIFECYCLE_RESCHEDULE_DATE,
            self::STATE_LIFECYCLE_RESCHEDULE_TIME,
            self::STATE_LIFECYCLE_RESCHEDULE_CONFIRM,
        ];

        $date = $state['date'] ?? null;
        $parsedDate = is_string($date)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone(config('app.timezone')))
            : false;
        $idsAreValid = true;
        foreach (['service_id', 'offered_service_id', 'doctor_id', 'appointment_id'] as $idKey) {
            if (array_key_exists($idKey, $state)
                && $state[$idKey] !== null
                && (! is_int($state[$idKey]) || $state[$idKey] < 1)
            ) {
                $idsAreValid = false;
                break;
            }
        }

        $isValid = array_diff(array_keys($state), $allowedKeys) === []
            && in_array($state['state'] ?? null, $validStates, true)
            && (! array_key_exists('state_version', $state)
                || (is_int($state['state_version']) && $state['state_version'] >= 0))
            && in_array($state['language'] ?? self::LANGUAGE_ENGLISH, [
                self::LANGUAGE_ENGLISH,
                self::LANGUAGE_SWAHILI,
            ], true)
            && $idsAreValid
            && (! array_key_exists('lifecycle_action', $state)
                || $state['lifecycle_action'] === null
                || in_array($state['lifecycle_action'], ['cancel', 'reschedule'], true))
            && (! array_key_exists('lifecycle_appointment_id', $state)
                || $state['lifecycle_appointment_id'] === null
                || (is_int($state['lifecycle_appointment_id']) && $state['lifecycle_appointment_id'] > 0))
            && $this->appointmentCandidatesAreValid($state['appointment_candidates'] ?? [])
            && $this->lifecycleDateIsValid($state['lifecycle_date'] ?? null)
            && (! array_key_exists('lifecycle_time', $state)
                || $state['lifecycle_time'] === null
                || (is_string($state['lifecycle_time']) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $state['lifecycle_time']) === 1))
            && ($date === null || (
                $parsedDate instanceof DateTimeImmutable
                && $parsedDate->format('Y-m-d') === $date
                && $parsedDate > now()->startOfDay()->toDateTimeImmutable()
            ))
            && (! array_key_exists('time', $state) || $state['time'] === null
                || (is_string($state['time']) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $state['time']) === 1))
            && (! array_key_exists('escalation_pending', $state) || is_bool($state['escalation_pending']))
            && (! array_key_exists('unrecognized_message_count', $state)
                || (is_int($state['unrecognized_message_count'])
                    && $state['unrecognized_message_count'] >= 0
                    && $state['unrecognized_message_count'] <= 3))
            && $this->nullableStringFieldIsValid($state, 'patient_name', 255)
            && $this->nullableStringFieldIsValid($state, 'patient_phone', 32)
            && $this->nullableStringFieldIsValid($state, 'patient_email', 254)
            && $this->nullableStringFieldIsValid($state, 'pending_escalation_message', 2000)
            && $this->nullableStringFieldIsValid($state, 'summary', 2000);

        if ($isValid) {
            $state['language'] ??= self::LANGUAGE_ENGLISH;
            $state['state_version'] ??= 0;

            return $state;
        }

        Log::error('Invalid booking chat state was reset.', [
            'channel' => $channel,
            'session_hash' => hash('sha256', $this->sessionId($channelId, $channel)),
            'unknown_keys' => array_values(array_diff(array_keys($state), $allowedKeys)),
        ]);

        return $this->emptyState(
            stateVersion: is_int($state['state_version'] ?? null) && $state['state_version'] >= 0
                ? $state['state_version']
                : 0,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function nullableStringFieldIsValid(array $state, string $key, int $maxLength): bool
    {
        return ! array_key_exists($key, $state)
            || $state[$key] === null
            || (is_string($state[$key]) && mb_strlen($state[$key]) <= $maxLength);
    }

    private function appointmentCandidatesAreValid(mixed $candidateIds): bool
    {
        if (! is_array($candidateIds) || count($candidateIds) > 10) {
            return false;
        }

        foreach ($candidateIds as $candidateId) {
            if (! is_int($candidateId) || $candidateId < 1) {
                return false;
            }
        }

        return count($candidateIds) === count(array_unique($candidateIds));
    }

    private function lifecycleDateIsValid(mixed $date): bool
    {
        if ($date === null) {
            return true;
        }

        if (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return false;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function reconcilePaymentState(array $state): array
    {
        if (($state['state'] ?? null) !== self::STATE_PAYMENT_PENDING
            || ! isset($state['appointment_id'])
        ) {
            return $state;
        }

        $appointment = AppointmentRequest::query()->find((int) $state['appointment_id']);
        if (! $appointment) {
            return $state;
        }

        if ($appointment->payment_status === 'paid') {
            $state['state'] = self::STATE_COMPLETED;
        } elseif ($appointment->status === AppointmentRequest::STATUS_CANCELLED
            || $appointment->payment_status === 'failed'
        ) {
            $state['state'] = self::STATE_CANCELLED;
        }

        return $state;
    }
}
