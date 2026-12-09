<?php

namespace Tests\Feature;

use App\Jobs\SendPaymentNotification;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\AppointmentRequest;
use App\Models\Conversation;
use App\Models\DoctorAvailability;
use App\Models\Escalation;
use App\Models\Hospital;
use App\Models\HospitalIntegrationCredential;
use App\Models\MpesaPayment;
use App\Models\Service;
use App\Models\User;
use App\Services\BookingChatService;
use App\Services\Chat\ChatResponse;
use App\Services\MpesaService;
use App\Services\PearlieServiceV2;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BookingChatServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_confirms_a_delivered_whatsapp_reminder_and_records_attendance(): void
    {
        [$hospital] = $this->createContext();
        Http::preventStrayRequests();
        $appointment = $this->createWhatsAppReminder($hospital, '254712345678');

        $response = app(BookingChatService::class)->handle('254712345678', '1', 'whatsapp');

        $appointment->refresh();
        $this->assertSame('appointment_reminder_confirmation', $response->source);
        $this->assertStringContainsString('recorded your confirmation', $response->message);
        $this->assertSame(AppointmentRequest::STATUS_CONFIRMED, $appointment->status);
        $this->assertNotNull($appointment->patient_confirmed_at);
    }

    public function test_two_starts_rescheduling_for_the_delivered_whatsapp_reminder(): void
    {
        [$hospital] = $this->createContext();
        Http::preventStrayRequests();
        $appointment = $this->createWhatsAppReminder($hospital, '254712345678');
        $chat = app(BookingChatService::class);

        $reschedulePrompt = $chat->handle('254712345678', '2', 'whatsapp');
        $dateResponse = $chat->handle('254712345678', 'tomorrow', 'whatsapp');

        $this->assertSame('appointment_reminder_reschedule', $reschedulePrompt->source);
        $this->assertStringContainsString('What new date would you prefer?', $reschedulePrompt->message);
        $this->assertSame((int) $appointment->id, (int) $reschedulePrompt->appointmentId);
        $this->assertSame('LIFECYCLE_RESCHEDULE_TIME', $dateResponse->state);
    }

    public function test_hapana_starts_the_swahili_reschedule_flow_for_a_delivered_reminder(): void
    {
        [$hospital] = $this->createContext();
        Http::preventStrayRequests();
        $this->createWhatsAppReminder($hospital, '254712345678');

        $response = app(BookingChatService::class)->handle('254712345678', 'hapana', 'whatsapp');

        $this->assertSame('appointment_reminder_reschedule', $response->source);
        $this->assertStringContainsString('Ni tarehe gani mpya ungependa?', $response->message);
    }

    public function test_one_from_a_different_whatsapp_phone_cannot_confirm_a_reminder(): void
    {
        [$hospital] = $this->createContext();
        Http::preventStrayRequests();
        $appointment = $this->createWhatsAppReminder($hospital, '254712345678');

        $response = app(BookingChatService::class)->handle('254798765432', '1', 'whatsapp');

        $appointment->refresh();
        $this->assertSame('appointment_reminder_clarification', $response->source);
        $this->assertNull($appointment->patient_confirmed_at);
    }

    public function test_one_does_not_use_another_tenant_reminder_and_asks_which_appointment(): void
    {
        [$hospital] = $this->createContext();
        $otherHospital = Hospital::factory()->create();
        app()->instance('currentHospital', $otherHospital);
        $this->createWhatsAppReminder($otherHospital, '254712345678');
        app()->instance('currentHospital', $hospital);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle('254712345678', '1', 'whatsapp');

        $this->assertSame('appointment_reminder_clarification', $response->source);
        $this->assertStringContainsString('Which appointment', $response->message);
    }

    public function test_swahili_affirmative_confirms_a_reminder_in_swahili(): void
    {
        [$hospital] = $this->createContext();
        Http::preventStrayRequests();
        $this->createWhatsAppReminder($hospital, '254712345678');

        $response = app(BookingChatService::class)->handle('254712345678', 'ndio', 'whatsapp');

        $this->assertSame('appointment_reminder_confirmation', $response->source);
        $this->assertStringContainsString('tumerekodi uthibitisho wako', $response->message);
    }

    public function test_extracts_service_by_full_name(): void
    {
        [$hospital, $services] = $this->createContext();

        app(BookingChatService::class)->handle('extract-service-full', 'Book Dental Cleaning', 'web');

        $this->assertSame($services[0]->id, $this->state('extract-service-full')['service_id']);
    }

    public function test_extracts_service_by_partial_name(): void
    {
        [$hospital, $services] = $this->createContext();

        app(BookingChatService::class)->handle('extract-service-partial', 'I need dental', 'web');

        $this->assertSame($services[0]->id, $this->state('extract-service-partial')['service_id']);
    }

    public function test_chat_recognizes_a_service_from_a_distinctive_partial_message(): void
    {
        [, $services] = $this->createContext([
            'CT Scan (Head/Chest/Abdomen)',
            'Ultrasound Scan (Obstetric)',
        ]);

        app(BookingChatService::class)->handle('extract-service-distinctive-partial', 'I need obstetric', 'web');

        $this->assertSame($services[1]->id, $this->state('extract-service-distinctive-partial')['service_id']);
    }

    public function test_ambiguous_service_match_returns_null_and_requests_clarification(): void
    {
        $this->createContext(['Dental Cleaning', 'Teeth Cleaning']);

        $response = app(BookingChatService::class)->handle('extract-service-ambiguous', 'Book a cleaning', 'web');

        $this->assertNull($this->state('extract-service-ambiguous')['service_id']);
        $this->assertStringContainsString('Which service do you need?', $response->message);
    }

    public function test_unknown_service_returns_null_and_lists_available_services(): void
    {
        $this->createContext([
            'CT Scan (Head/Chest/Abdomen)',
            'Ultrasound Scan (Obstetric)',
            'Dental Cleaning',
        ]);

        $response = app(BookingChatService::class)->handle('extract-service-unknown', 'I want to book a brain scan', 'web');

        $this->assertNull($this->state('extract-service-unknown')['service_id']);
        $this->assertStringContainsString("I'm not quite sure what you meant by 'brain scan'.", $response->message);
        $this->assertStringContainsString('Did you mean CT Scan (Head/Chest/Abdomen) or Ultrasound Scan (Obstetric)?', $response->message);
        $this->assertStringContainsString('Here is a list of our available services to choose from:', $response->message);
        $this->assertStringNotContainsString("I couldn't find", $response->message);
        $this->assertStringContainsString('Dental Cleaning', $response->message);
    }

    public function test_typoed_appointment_word_starts_service_selection(): void
    {
        $this->createContext(['Dental Cleaning', 'General Consultation']);

        $response = app(BookingChatService::class)->handle(
            'typo-appointment-intent',
            'Book appointmen',
            'web',
        );

        $this->assertSame('COLLECTING', $response->state);
        $this->assertStringContainsString('Which service do you need?', $response->message);
        $this->assertStringNotContainsString("I couldn't find", $response->message);
        $this->assertSame(['Dental Cleaning', 'General Consultation'], array_column($response->quickReplies, 'label'));
    }

    public function test_transposed_service_typo_matches_dental_cleaning(): void
    {
        [, $services] = $this->createContext(['Dental Checkup & Cleaning', 'General Consultation']);

        $response = app(BookingChatService::class)->handle(
            'transposed-service-typo',
            'I want dnetal',
            'web',
        );

        $this->assertSame($services[0]->id, $this->state('transposed-service-typo')['service_id']);
        $this->assertStringContainsString('Dental Checkup & Cleaning', $response->message);
        $this->assertStringNotContainsString("I couldn't find", $response->message);
    }

    public function test_transposed_location_question_returns_current_hospital_address(): void
    {
        [$hospital] = $this->createContext();
        $hospital->forceFill(['address' => 'Updated clinic address, Nyahururu'])->save();
        $hospital->knowledgeBases()->create([
            'category' => 'location',
            'language' => 'en',
            'subcategory' => 'address',
            'keywords' => ['where are you located', 'location', 'address'],
            'question' => 'Where is the hospital located?',
            'answer' => $hospital->name.' is located at '.$hospital->address.'.',
            'source' => 'Test Hospital',
            'last_updated' => now()->toDateString(),
        ]);

        $response = app(BookingChatService::class)->handle(
            'transposed-location-question',
            'whre r u located',
            'web',
        );

        $this->assertSame('knowledge_base', $response->source);
        $this->assertStringContainsString('Updated clinic address, Nyahururu', $response->message);
        $this->assertStringNotContainsString('What date', $response->message);
    }

    public function test_knowledge_base_matches_a_typo_in_parking_keyword(): void
    {
        [$hospital] = $this->createContext();
        $hospital->knowledgeBases()->create([
            'category' => 'location',
            'language' => 'en',
            'subcategory' => 'parking',
            'keywords' => ['parking', 'car park'],
            'question' => 'Where can I park?',
            'answer' => 'Visitor parking is available at the hospital entrance.',
            'source' => 'Test Hospital',
            'last_updated' => now()->toDateString(),
        ]);

        $response = app(BookingChatService::class)->handle(
            'typo-parking-knowledge',
            'Where is the parkin?',
            'web',
        );

        $this->assertSame('knowledge_base', $response->source);
        $this->assertStringContainsString('Visitor parking is available', $response->message);
    }

    public function test_i_want_to_book_asks_for_service_not_phone(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle('want-book', 'I want to book an appointment', 'web');

        $this->assertStringContainsString('Which service do you need?', $response->message);
        $this->assertStringNotContainsString('health worker', mb_strtolower($response->message));
        $this->assertStringNotContainsString('phone number', mb_strtolower($response->message));
    }

    #[DataProvider('affirmativeBookingReplies')]
    public function test_affirmative_reply_to_service_offer_starts_that_service_booking(string $affirmation): void
    {
        [, $services] = $this->createContext(['Dental Checkup & Cleaning']);
        $chat = app(BookingChatService::class);
        $chat->handle('service-offer-affirmation', 'Do you have dental?', 'web');

        $response = $chat->handle('service-offer-affirmation', $affirmation, 'web');

        $this->assertSame('COLLECTING', $response->state);
        $this->assertSame($services[0]->id, $response->collectedFields['service_id']);
        $datePrompt = $affirmation === 'Ndio'
            ? 'Tafadhali chagua tarehe inayopatikana'
            : 'What date would you prefer';
        $this->assertStringContainsString($datePrompt, $response->message);
        $this->assertStringNotContainsString('There is no booking waiting', $response->message);
    }

    public static function affirmativeBookingReplies(): array
    {
        return [
            'yes' => ['Yes'],
            'yeah' => ['Yeah'],
            'sure' => ['Sure'],
            'Swahili' => ['Ndio'],
        ];
    }

    public function test_i_want_to_book_without_a_service_shows_the_service_menu(): void
    {
        $this->createContext(['Dental Cleaning', 'General Consultation']);

        $response = app(BookingChatService::class)->handle(
            'generic-booking-intent',
            'I want to book',
            'web',
        );

        $this->assertSame('COLLECTING', $response->state);
        $this->assertStringContainsString('Which service do you need?', $response->message);
        $this->assertStringNotContainsString('I could not match that service', $response->message);
        $this->assertSame(['Dental Cleaning', 'General Consultation'], array_column($response->quickReplies, 'label'));
    }

    public function test_booking_request_with_a_typoed_appointment_word_shows_the_service_menu(): void
    {
        $this->createContext(['Dental Cleaning', 'General Consultation']);

        $response = app(BookingChatService::class)->handle(
            'typoed-appointment-booking',
            'I want to book appointmen',
            'web',
        );

        $this->assertSame('COLLECTING', $response->state);
        $this->assertStringContainsString('Which service do you need?', $response->message);
        $this->assertStringNotContainsString('could not match', mb_strtolower($response->message));
    }

    public function test_services_message_lists_catalog_without_escalating(): void
    {
        $this->createContext(['Dental Cleaning', 'General Consultation']);

        $response = app(BookingChatService::class)->handle(
            'services-catalog-request',
            'Services',
            'web',
        );

        $this->assertSame('hospital_services', $response->source);
        $this->assertStringContainsString('Dental Cleaning', $response->message);
        $this->assertStringContainsString('General Consultation', $response->message);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_parking_question_during_booking_answers_and_preserves_a_resume_offer(): void
    {
        [$hospital, $services] = $this->createContext(['Dental Cleaning']);
        $hospital->knowledgeBases()->create([
            'category' => 'location',
            'language' => 'en',
            'subcategory' => 'parking',
            'keywords' => ['parking', 'car park'],
            'question' => 'Where is parking?',
            'answer' => 'Visitor parking is at 12 Hospital Road, Nyahururu.',
            'source' => 'Test Hospital',
            'last_updated' => now()->toDateString(),
        ]);
        $chat = app(BookingChatService::class);
        $chat->handle('parking-during-booking', 'Book Dental Cleaning', 'web');

        $response = $chat->handle('parking-during-booking', 'Where is parking?', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertSame('topic_change', $response->source);
        $this->assertStringContainsString('12 Hospital Road, Nyahururu', $response->message);
        $this->assertStringContainsString('would you still like to book Dental Cleaning', $response->message);

        $resumed = $chat->handle('parking-during-booking', 'Yes', 'web');

        $this->assertSame('COLLECTING', $resumed->state);
        $this->assertSame($services[0]->id, $resumed->collectedFields['service_id']);
        $this->assertStringContainsString('What date would you prefer', $resumed->message);
    }

    public function test_random_affirmation_starts_with_service_selection_instead_of_booking_error(): void
    {
        $this->createContext(['Dental Cleaning', 'General Consultation']);

        $response = app(BookingChatService::class)->handle(
            'random-affirmation',
            'Yes',
            'web',
        );

        $this->assertSame('COLLECTING', $response->state);
        $this->assertStringContainsString('Great! What service would you like to book?', $response->message);
        $this->assertSame(['Dental Cleaning', 'General Consultation'], array_column($response->quickReplies, 'label'));
    }

    #[DataProvider('generalBookingMessages')]
    public function test_general_booking_request_without_a_service_shows_service_selection(string $message): void
    {
        $this->createContext(['Dental Cleaning', 'General Consultation']);

        $response = app(BookingChatService::class)->handle(
            'general-booking-service-'.md5($message),
            $message,
            'web',
        );

        $this->assertSame('COLLECTING', $response->state);
        $this->assertStringContainsString("I'd be happy to help you book an appointment!", $response->message);
        $this->assertStringContainsString('Which service do you need?', $response->message);
        $this->assertStringNotContainsString('I could not match that service', $response->message);
        $this->assertNotEmpty($response->quickReplies);
        $this->assertSame(['Dental Cleaning', 'General Consultation'], array_column($response->quickReplies, 'label'));
    }

    public static function generalBookingMessages(): array
    {
        return [
            'generic service' => ['I want to book a service'],
            'booking question' => ['Can I book?'],
            'doctor request' => ['I need a doctor'],
        ];
    }

    public function test_service_quick_replies_are_tenant_scoped_and_paginated(): void
    {
        [$hospital, $services] = $this->createContext([
            'Service One',
            'Service Two',
            'Service Three',
            'Service Four',
            'Service Five',
            'Service Six',
            'Service Seven',
        ]);
        $otherHospital = Hospital::factory()->create();
        app()->instance('currentHospital', $otherHospital);
        $foreignService = $otherHospital->services()->create([
            'name' => 'Foreign Service',
            'price' => 10,
            'duration_minutes' => 30,
            'is_active' => true,
        ]);
        app()->instance('currentHospital', $hospital);
        $this->assertNotSame($hospital->id, $otherHospital->id);
        $this->assertSame($otherHospital->id, $foreignService->hospital_id);

        $chat = app(BookingChatService::class);
        $firstPage = $chat->handle('service-quick-replies', 'Book an appointment', 'web');
        $secondPage = $chat->handle('service-quick-replies', '__service_page:6__', 'web');
        $selected = $chat->handle('service-quick-replies', '__service:'.$services[6]->id.'__', 'web');

        $this->assertSame($hospital->id, hospital()->id);
        $this->assertCount(7, $firstPage->quickReplies);
        $this->assertSame('service-more', $firstPage->quickReplies[6]['id']);
        $this->assertSame('COLLECTING', $secondPage->state);
        $this->assertSame(['Previous services', 'Service Seven'], array_column($secondPage->quickReplies, 'label'));
        $this->assertNotContains($foreignService->name, array_column($secondPage->quickReplies, 'label'));
        $this->assertSame($services[6]->id, $selected->collectedFields['service_id']);
        $this->assertSame($hospital->id, Service::query()->findOrFail($selected->collectedFields['service_id'])->hospital_id);
    }

    public function test_date_doctor_and_available_time_options_follow_booking_state(): void
    {
        [, $services, $doctors] = $this->createContext(
            ['Dental Cleaning'],
            ['Dr. Amina Njeri', 'Dr. Brian Otieno'],
        );
        $chat = app(BookingChatService::class);
        $sessionId = 'contextual-booking-options';

        $chat->handle($sessionId, 'Book an appointment', 'web');
        $doctorPrompt = $chat->handle($sessionId, 'Dental Cleaning', 'web');
        $datePrompt = $chat->handle($sessionId, '__doctor:'.$doctors[0]->id.'__', 'web');
        $timePrompt = $chat->handle($sessionId, '2026-10-05', 'web');

        $this->assertSame($services[0]->id, $doctorPrompt->collectedFields['service_id']);
        $this->assertSame('doctor-'.$doctors[0]->id, $doctorPrompt->quickReplies[0]['id']);
        $this->assertCount(5, $datePrompt->quickReplies);
        $this->assertSame('2026-10-03', $datePrompt->quickReplies[0]['value']);
        $this->assertSame($doctors[0]->id, $timePrompt->collectedFields['doctor_id']);
        $this->assertSame('2026-10-05', $timePrompt->collectedFields['date']);
        $this->assertStringContainsString('09:00, 09:30', $timePrompt->message);
        $this->assertSame(['09:00', '09:30'], array_column($timePrompt->quickReplies, 'value'));
    }

    public function test_selecting_a_date_returns_real_available_times_for_the_selected_doctor(): void
    {
        [, , $doctors] = $this->createContext();
        $chat = app(BookingChatService::class);
        $sessionId = 'date-shows-available-times';

        $chat->handle($sessionId, 'Book an appointment', 'web');
        $chat->handle($sessionId, 'Dental Cleaning', 'web');
        $datePrompt = $chat->handle($sessionId, 'Sun, Nov 15', 'web');

        $this->assertSame('2026-11-15', $datePrompt->collectedFields['date']);
        $this->assertSame($doctors[0]->id, $datePrompt->collectedFields['doctor_id']);
        $this->assertStringContainsString('Dr. Amina Njeri', $datePrompt->message);
        $this->assertStringContainsString('Sunday, Nov 15', $datePrompt->message);
        $this->assertSame(['09:00', '09:30'], array_column($datePrompt->quickReplies, 'value'));
    }

    public function test_unavailable_selected_date_offers_three_available_dates_and_date_menu_excludes_closed_days(): void
    {
        [, , $doctors] = $this->createContext();
        $this->travelTo(CarbonImmutable::parse('2026-11-14 08:00:00'));
        DoctorAvailability::query()
            ->where('doctor_id', $doctors[0]->id)
            ->where('day_of_week', 0)
            ->update(['is_active' => false]);
        $chat = app(BookingChatService::class);
        $sessionId = 'unavailable-date-available-options';

        $chat->handle($sessionId, 'Book an appointment', 'web');
        $datePrompt = $chat->handle($sessionId, 'Dental Cleaning', 'web');
        $response = $chat->handle($sessionId, 'Sun, Nov 15', 'web');

        $offeredDates = array_column($datePrompt->quickReplies, 'value');
        $this->assertNotContains('2026-11-15', $offeredDates);
        $this->assertSame(['2026-11-16', '2026-11-17', '2026-11-18'], array_column($response->quickReplies, 'value'));
        $this->assertStringContainsString('no available slots', mb_strtolower($response->message));
        $this->assertNull($response->collectedFields['date']);
        $this->assertSame('COLLECTING', $response->state);
    }

    #[DataProvider('clockTimeInputs')]
    public function test_single_digit_clock_times_are_parsed_as_the_requested_hour(
        string $timeInput,
        string $expectedTime,
    ): void {
        $this->createContext();

        $response = app(BookingChatService::class)->handle(
            'parse-clock-time-'.$expectedTime,
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at '.$timeInput.'. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );

        $this->assertSame('CONFIRMING', $response->state);
        $this->assertSame($expectedTime, $response->collectedFields['time']);
    }

    public static function clockTimeInputs(): array
    {
        return [
            'single digit with minutes' => ['9:00', '09:00'],
            'single digit with meridiem' => ['9am', '09:00'],
            'zero-padded hour' => ['09:00', '09:00'],
        ];
    }

    public function test_specialist_question_lists_the_matching_doctor_without_starting_a_booking(): void
    {
        [, , $doctors] = $this->createContext(
            doctorNames: ['Dr. Samuel Kiptoo', 'Dr. Brian Otieno'],
        );
        $doctors[0]->update(['specialization' => 'Oncologist']);
        $doctors[1]->update(['specialization' => 'General Practitioner']);

        $response = app(BookingChatService::class)->handle(
            'specialist-question-oncologist',
            'do you have an oncologist?',
            'web',
        );

        $this->assertSame('hospital_doctors', $response->source);
        $this->assertSame('IDLE', $response->state);
        $this->assertStringContainsString('Dr. Samuel Kiptoo (Oncologist)', $response->message);
        $this->assertStringNotContainsString('Dr. Brian Otieno', $response->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_service_offer_question_confirms_catalog_entry_without_starting_a_booking(): void
    {
        $this->createContext(['IVF & Fertility Consultation']);

        $response = app(BookingChatService::class)->handle(
            'service-offer-ivf',
            'do you offer IVF?',
            'web',
        );

        $this->assertSame('IDLE', $response->state);
        $this->assertSame('hospital_services', $response->source);
        $this->assertStringContainsString('IVF & Fertility Consultation', $response->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_service_question_lists_matching_services_when_an_alias_is_ambiguous(): void
    {
        $this->createContext(['Dental Checkup', 'Dental Cleaning', 'General Consultation']);

        $response = app(BookingChatService::class)->handle(
            'ambiguous-dental-service-inquiry',
            'Do you offer dental?',
            'web',
        );

        $this->assertSame('IDLE', $response->state);
        $this->assertSame('hospital_services', $response->source);
        $this->assertStringContainsString('Dental Checkup, Dental Cleaning', $response->message);
        $this->assertStringContainsString('Would you like help booking one of these services?', $response->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_ambiguous_service_question_during_booking_lists_matching_services(): void
    {
        $this->createContext(['Dental Checkup', 'Dental Cleaning', 'General Consultation']);
        $chat = app(BookingChatService::class);
        $chat->handle('ambiguous-dental-topic-change', 'Book General Consultation', 'web');

        $response = $chat->handle('ambiguous-dental-topic-change', 'Do you offer dental?', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertSame('topic_change', $response->source);
        $this->assertStringContainsString('Dental Checkup, Dental Cleaning', $response->message);
        $this->assertNull($this->state('ambiguous-dental-topic-change')['offered_service_id']);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_ultrasound_inquiry_confirms_service_without_starting_a_booking_or_asking_for_a_date(): void
    {
        $this->createContext(['Ultrasound Scan']);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            '254748249811',
            'Do you have ultrasound?',
            'whatsapp',
        );

        $this->assertSame('IDLE', $response->state);
        $this->assertStringContainsString('Ultrasound Scan', $response->message);
        $this->assertStringContainsString('KES 1.00', $response->message);
        $this->assertStringContainsString('usually takes 30 minutes', $response->message);
        $this->assertStringContainsString('book', mb_strtolower($response->message));
        $this->assertStringNotContainsString('What date', $response->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    #[DataProvider('specificServiceQuestions')]
    public function test_service_question_uses_knowledge_base_details_before_offering_booking(string $question): void
    {
        [$hospital] = $this->createContext(['Dental Cleaning']);
        $hospital->knowledgeBases()->create([
            'category' => 'services',
            'language' => 'en',
            'subcategory' => 'dental',
            'keywords' => ['dental', 'dental services', 'dentistry'],
            'question' => 'Do you offer dental services?',
            'answer' => 'Dental care includes checkups, cleaning, and treatment for common oral health concerns.',
            'source' => 'Test Hospital',
            'last_updated' => now()->toDateString(),
        ]);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'dental-service-question-kb-first',
            $question,
            'web',
        );

        $this->assertSame('IDLE', $response->state);
        $this->assertSame('hospital_services', $response->source);
        $this->assertStringContainsString('Dental care includes checkups, cleaning, and treatment', $response->message);
        $this->assertStringContainsString('Would you like', $response->message);
        $this->assertStringContainsString('book', mb_strtolower($response->message));
        $this->assertStringNotContainsString('What date', $response->message);
        $this->assertSame(
            $hospital->services()->firstOrFail()->id,
            $this->state('dental-service-question-kb-first')['offered_service_id'],
        );
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public static function specificServiceQuestions(): array
    {
        return [
            'offer question' => ['Do you offer dental services?'],
            'tell me question' => ['Tell me about dental'],
            'what services question' => ['What dental services do you have?'],
        ];
    }

    #[DataProvider('broadServiceCatalogQuestions')]
    public function test_broad_service_catalog_phrases_list_services_without_escalating(string $question): void
    {
        $this->createContext(['Dental Cleaning', 'Optical Eye Checkup']);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'broad-service-catalog',
            $question,
            'web',
        );

        $this->assertSame('IDLE', $response->state);
        $this->assertSame('hospital_services', $response->source);
        $this->assertStringContainsString('Dental Cleaning', $response->message);
        $this->assertStringContainsString('Optical Eye Checkup', $response->message);
        $this->assertCount(2, $response->quickReplies);
        $this->assertDatabaseCount('escalations', 0);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public static function broadServiceCatalogQuestions(): array
    {
        return [
            'offered at hospital' => ['Services offered at Pearl'],
            'repeated request' => ['I asked for services'],
        ];
    }

    public function test_service_question_uses_service_description_when_no_knowledge_base_answer_exists(): void
    {
        [, $services] = $this->createContext(['Optical Eye Checkup']);
        $services[0]->update(['description' => 'A routine eye examination and vision screening.']);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'optical-service-description-fallback',
            'Do you offer optical?',
            'web',
        );

        $this->assertStringContainsString('A routine eye examination and vision screening.', $response->message);
        $this->assertStringContainsString('Would you like to book an appointment', $response->message);
        $this->assertStringNotContainsString('What date', $response->message);
        $this->assertSame('IDLE', $response->state);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_service_question_during_booking_switches_context_to_the_asked_service(): void
    {
        [$hospital, $services] = $this->createContext(['Dental Cleaning', 'Optical Eye Checkup']);
        $hospital->knowledgeBases()->create([
            'category' => 'services',
            'language' => 'en',
            'subcategory' => 'optical',
            'keywords' => ['optical', 'eye checkup', 'vision'],
            'question' => 'Do you offer optical services?',
            'answer' => 'Optical services include vision screening and eye checkups.',
            'source' => 'Test Hospital',
            'last_updated' => now()->toDateString(),
        ]);
        $chat = app(BookingChatService::class);
        $chat->handle('switch-service-during-booking', 'Book Dental Cleaning', 'web');
        Http::preventStrayRequests();

        $response = $chat->handle(
            'switch-service-during-booking',
            'Do you offer optical?',
            'web',
        );

        $this->assertSame('IDLE', $response->state);
        $this->assertStringContainsString('Optical services include vision screening', $response->message);
        $this->assertStringContainsString('booking Optical Eye Checkup', $response->message);
        $this->assertStringNotContainsString('booking Dental Cleaning', $response->message);
        $this->assertStringNotContainsString('What date', $response->message);
        $this->assertSame(
            $services[1]->id,
            $chat->getState('switch-service-during-booking')['offered_service_id'],
        );
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_misspelled_ultrasound_inquiry_matches_the_hospital_service(): void
    {
        $this->createContext(['Ultrasound Scan', 'General Consultation']);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            '254748249812',
            'Do you have ultrasoud?',
            'whatsapp',
        );

        $this->assertSame('IDLE', $response->state);
        $this->assertStringContainsString('Ultrasound Scan', $response->message);
        $this->assertStringNotContainsString('What date', $response->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_ent_availability_question_returns_the_specialist_weekly_schedule_without_booking(): void
    {
        [$hospital, , $doctors] = $this->createContext(
            doctorNames: ['Dr. Amina Njeri', 'Dr. Brian Otieno'],
        );
        $doctors[0]->update(['specialization' => 'ENT Specialist']);
        $doctors[1]->update(['specialization' => 'General Practitioner']);
        DoctorAvailability::query()
            ->where('hospital_id', $hospital->id)
            ->where('doctor_id', $doctors[0]->id)
            ->whereNotIn('day_of_week', [1, 3])
            ->update(['is_active' => false]);
        DoctorAvailability::query()
            ->where('hospital_id', $hospital->id)
            ->where('doctor_id', $doctors[0]->id)
            ->whereIn('day_of_week', [1, 3])
            ->update([
                'start_time' => '09:00',
                'end_time' => '13:00',
            ]);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            '254748249813',
            'When is the ENT doctor available?',
            'whatsapp',
        );

        $this->assertSame('IDLE', $response->state);
        $this->assertStringContainsString('Dr. Amina Njeri', $response->message);
        $this->assertStringContainsString('Monday', $response->message);
        $this->assertStringContainsString('Wednesday', $response->message);
        $this->assertStringContainsString('9:00 AM', $response->message);
        $this->assertStringContainsString('1:00 PM', $response->message);
        $this->assertStringNotContainsString('Dr. Brian Otieno', $response->message);
        $this->assertStringNotContainsString('What date', $response->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_service_question_during_date_collection_answers_faq_and_resets_the_booking(): void
    {
        [$hospital] = $this->createContext(['Ultrasound Scan', 'Dental Cleaning']);
        $hospital->knowledgeBases()->create([
            'category' => 'services',
            'language' => 'en',
            'subcategory' => 'dental',
            'keywords' => ['dental services', 'dental care', 'dentistry'],
            'question' => 'Do you have dental services?',
            'answer' => 'Yes, dental services are available at the hospital.',
            'source' => 'Test Hospital',
            'last_updated' => now()->toDateString(),
        ]);
        $chat = app(BookingChatService::class);
        $datePrompt = $chat->handle('topic-change-during-date', 'Book Ultrasound Scan', 'web');

        $response = $chat->handle(
            'topic-change-during-date',
            'Do you have dental services?',
            'web',
        );

        $this->assertStringContainsString('What date', $datePrompt->message);
        $this->assertSame('IDLE', $response->state);
        $this->assertStringStartsWith('Yes, dental services are available at the hospital.', $response->message);
        $this->assertStringContainsString('Would you like help booking Dental Cleaning?', $response->message);
        $this->assertNull($response->collectedFields['service_id']);
        $this->assertNull($response->collectedFields['date']);
        $this->assertSame(
            $hospital->services()->where('name', 'Dental Cleaning')->value('id'),
            $response->collectedFields['offered_service_id'],
        );
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_declining_to_book_during_date_collection_cancels_without_another_date_prompt(): void
    {
        [$hospital, $services] = $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('decline-booking-session', 'Book Dental Cleaning', 'web');

        $response = $chat->handle('decline-booking-session', 'No am not booking', 'web');

        $this->assertSame("No problem! I've cancelled that. What else can I help you with?", $response->message);
        $this->assertSame('IDLE', $response->state);
        $this->assertNull($response->collectedFields['service_id']);
        $this->assertNull($response->collectedFields['date']);
        $this->assertSame('IDLE', $chat->getState('decline-booking-session')['state']);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_asking_about_a_specific_service_uses_knowledge_base_instead_of_listing_every_service(): void
    {
        [$hospital] = $this->createContext(['Dental Cleaning', 'General Consultation', 'Digital X-Ray']);
        $hospital->knowledgeBases()->create([
            'category' => 'services',
            'language' => 'en',
            'subcategory' => 'maternity-child-health',
            'keywords' => ['maternity', 'antenatal', 'prenatal', 'delivery'],
            'question' => 'What maternity services do you offer?',
            'answer' => 'Maternity services include antenatal clinics, delivery care, and postnatal support.',
            'source' => 'Test Hospital',
            'last_updated' => now()->toDateString(),
        ]);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'specific-maternity-inquiry',
            'Do you offer Maternity services?',
            'web',
        );

        $this->assertStringStartsWith(
            'Maternity services include antenatal clinics, delivery care, and postnatal support.',
            $response->message,
        );
        $this->assertStringContainsString('Would you like help booking this service?', $response->message);
        $this->assertSame('IDLE', $response->state);
        $this->assertStringNotContainsString('What date', $response->message);
        $this->assertStringNotContainsString('Available services at', $response->message);
        $this->assertStringNotContainsString('Dental Cleaning', $response->message);
    }

    public function test_off_topic_question_during_date_collection_is_answered_without_preserving_booking_state(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('alcohol-question-session', 'Book Dental Cleaning', 'web');
        Http::preventStrayRequests();
        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => "I'm just an AI, so I don't drink! 😄 But I'm here to help you with your health. Would you like to book an appointment, or ask about our services?",
                    ],
                ]],
            ]),
        ]);

        $response = $chat->handle('alcohol-question-session', 'Do you take alcohol', 'web');

        $this->assertStringContainsString("I'm just an AI, so I don't drink!", $response->message);
        $this->assertStringNotContainsString('What date', $response->message);
        $this->assertSame('IDLE', $response->state);
        $this->assertNull($response->collectedFields['service_id']);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_doctor_schedule_question_during_date_collection_answers_and_clears_the_booking(): void
    {
        [, , $doctors] = $this->createContext();
        $doctors[0]->update(['specialization' => 'ENT specialist']);
        $chat = app(BookingChatService::class);
        $chat->handle('ent-schedule-during-booking', 'Book Dental Cleaning', 'web');

        $response = $chat->handle('ent-schedule-during-booking', 'When is ENT clinic?', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertSame('topic_change', $response->source);
        $this->assertStringContainsString('Dr. Amina Njeri', $response->message);
        $this->assertStringContainsString('9:00 AM', $response->message);
        $this->assertStringNotContainsString('What date', $response->message);
        $this->assertNull($response->collectedFields['service_id']);
    }

    public function test_single_available_doctor_is_assigned_without_a_selection_prompt(): void
    {
        [, $services, $doctors] = $this->createContext(
            serviceNames: ['Ultrasound Scan'],
            doctorNames: ['Dr. Amina Njeri'],
        );
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'single-doctor-service-booking',
            'Book Ultrasound Scan',
            'web',
        );

        $this->assertSame('COLLECTING', $response->state);
        $this->assertSame($services[0]->id, $response->collectedFields['service_id']);
        $this->assertSame($doctors[0]->id, $response->collectedFields['doctor_id']);
        $this->assertStringNotContainsString('Which doctor would you prefer', $response->message);
        $this->assertStringContainsString('Dr. Amina Njeri', $response->message);
        $this->assertStringContainsString('What date', $response->message);
    }

    public function test_chat_state_expires_after_two_minutes_without_explaining_the_timeout(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('expired-booking-session', 'Book Dental Cleaning', 'web');
        $this->travel(2)->minutes();

        $response = $chat->handle('expired-booking-session', 'tomorrow', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertSame('session_timeout', $response->source);
        $this->assertStringNotContainsString('expired', mb_strtolower($response->message));
        $this->assertStringContainsString("Hello! 👋🏾 I'm", $response->message);
        $this->assertNull($response->collectedFields['service_id']);
        $this->assertSame('IDLE', $chat->getState('expired-booking-session')['state']);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_chat_state_is_preserved_when_the_user_replies_within_one_minute(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('active-booking-session', 'Book Dental Cleaning', 'web');
        $this->travel(59)->seconds();

        $response = $chat->handle('active-booking-session', 'tomorrow', 'web');

        $this->assertNotSame('session_timeout', $response->source);
        $this->assertSame(CarbonImmutable::tomorrow()->toDateString(), $response->collectedFields['date']);
    }

    public function test_gibberish_while_waiting_for_a_date_gets_available_date_guidance(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('date-gibberish', 'Book Dental Cleaning', 'web');

        $response = $chat->handle('date-gibberish', 'banana spaceship', 'web');

        $this->assertSame('COLLECTING', $response->state);
        $this->assertSame(
            "I didn't quite catch the date. Choose an available date from the list below.",
            $response->message,
        );
    }

    public function test_vague_stomach_service_request_uses_knowledge_base_suggestions_without_booking(): void
    {
        [$hospital] = $this->createContext(['General Consultation', 'Ultrasound Scan']);
        $hospital->knowledgeBases()->create([
            'category' => 'services',
            'language' => 'en',
            'subcategory' => 'general-consultation',
            'keywords' => ['stomach', 'tummy', 'abdominal pain'],
            'question' => 'Which service can help with stomach concerns?',
            'answer' => 'A general consultation can help assess symptoms.',
            'source' => 'Test Hospital',
            'last_updated' => now()->toDateString(),
        ]);
        $hospital->knowledgeBases()->create([
            'category' => 'services',
            'language' => 'en',
            'subcategory' => 'ultrasound',
            'keywords' => ['stomach', 'abdomen', 'ultrasound'],
            'question' => 'Which imaging service may help with abdominal concerns?',
            'answer' => 'A clinician may recommend an ultrasound.',
            'source' => 'Test Hospital',
            'last_updated' => now()->toDateString(),
        ]);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            '254748249814',
            'I need the thing for my stomach',
            'whatsapp',
        );

        $this->assertSame('IDLE', $response->state);
        $this->assertSame('clarification', $response->source);
        $this->assertStringContainsString('General Consultation', $response->message);
        $this->assertStringContainsString('Ultrasound', $response->message);
        $this->assertStringNotContainsString('What date', $response->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_unmatched_service_inquiry_can_still_be_answered_from_the_hospital_knowledge_base(): void
    {
        [$hospital] = $this->createContext(['Ultrasound Scan']);
        $hospital->knowledgeBases()->create([
            'category' => 'amenities',
            'language' => 'en',
            'subcategory' => 'parking',
            'keywords' => ['parking', 'park'],
            'question' => 'Is parking available?',
            'answer' => 'Visitor parking is available at the hospital entrance.',
            'source' => 'Test Hospital',
            'last_updated' => now()->toDateString(),
        ]);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'knowledge-base-parking-inquiry',
            'Do you have parking?',
            'web',
        );

        $this->assertSame('knowledge_base', $response->source);
        $this->assertStringContainsString('Visitor parking is available', $response->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_booking_accepts_a_minor_typo_in_a_doctor_name(): void
    {
        [, $services, $doctors] = $this->createContext(
            doctorNames: ['Dr. Amina Njeri', 'Dr. Brian Otieno'],
        );

        app(BookingChatService::class)->handle(
            'doctor-name-typo',
            'Book Dental Cleaning with Dr. Amna tomorrow at 9am',
            'web',
        );

        $state = $this->state('doctor-name-typo');

        $this->assertSame($services[0]->id, $state['service_id']);
        $this->assertSame($doctors[0]->id, $state['doctor_id']);
    }

    public function test_booking_state_machine_survives_repeated_intent_with_available_dates(): void
    {
        [, $services] = $this->createContext();
        $sessionId = 'repeated-booking-intent';
        $chat = app(BookingChatService::class);
        Http::preventStrayRequests();

        app(PearlieServiceV2::class)->handleEscalationIntent('I need a human', $sessionId, 'web');

        $servicePrompt = $chat->handle($sessionId, 'I want to book an appointment', 'web');
        $datePrompt = $chat->handle($sessionId, 'Dental Cleaning', 'web');
        $namePrompt = $chat->handle($sessionId, '15/10/2026', 'web');
        $phonePrompt = $chat->handle($sessionId, 'Test Patient', 'web');
        $timePrompt = $chat->handle($sessionId, '0748249882', 'web');
        $restartPrompt = $chat->handle($sessionId, 'I want to book an appointment', 'web');
        $restartedDatePrompt = $chat->handle($sessionId, 'Dental Cleaning', 'web');
        $restartedNamePrompt = $chat->handle($sessionId, 'tomorrow', 'web');

        $this->assertStringContainsString('Which service do you need?', $servicePrompt->message);
        $this->assertStringContainsString('choose an available date from the list', mb_strtolower($datePrompt->message));
        $this->assertStringContainsString('available times', mb_strtolower($namePrompt->message));
        $this->assertStringContainsString('mobile number', mb_strtolower($phonePrompt->message));
        $this->assertStringContainsString('available times', mb_strtolower($timePrompt->message));
        $this->assertSame('IDLE', $restartPrompt->state);
        $this->assertStringContainsString('start over', mb_strtolower($restartPrompt->message));
        $this->assertNull($restartPrompt->collectedFields['service_id']);
        $this->assertSame($services[0]->id, $restartedDatePrompt->collectedFields['service_id']);
        $this->assertStringContainsString('choose an available date from the list', mb_strtolower($restartedDatePrompt->message));
        $this->assertSame('COLLECTING', $restartedNamePrompt->state);
        $this->assertSame(now()->addDay()->toDateString(), $restartedNamePrompt->collectedFields['date']);
        $this->assertStringContainsString('available times', mb_strtolower($restartedNamePrompt->message));
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_booking_intent_restarts_after_service_was_selected(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $sessionId = 'booking-restart-after-service';

        $chat->handle($sessionId, 'I want to book an appointment', 'web');
        $serviceResponse = $chat->handle($sessionId, 'Dental Cleaning', 'web');
        $restart = $chat->handle($sessionId, 'I want to book an appointment', 'web');

        $this->assertStringContainsString('What date would you prefer', $serviceResponse->message);
        $this->assertSame('IDLE', $restart->state);
        $this->assertSame('booking_reset', $restart->source);
        $this->assertNull($restart->collectedFields['service_id']);
        $this->assertNull($restart->collectedFields['doctor_id']);
        $this->assertNull($restart->collectedFields['date']);
        $this->assertStringContainsString("Let's start over. What service do you need?", $restart->message);
    }

    public function test_booking_collects_name_and_phone_before_showing_all_summary_fields(): void
    {
        [, $services, $doctors] = $this->createContext();
        $chat = app(BookingChatService::class);
        $sessionId = 'booking-summary-fields';

        $chat->handle($sessionId, 'Book Dental Cleaning', 'web');
        $namePrompt = $chat->handle($sessionId, '15/10/2026', 'web');
        $phonePrompt = $chat->handle($sessionId, 'Test Patient', 'web');
        $timePrompt = $chat->handle($sessionId, '254748249882', 'web');
        $summary = $chat->handle($sessionId, '9am', 'web');

        $this->assertStringContainsString('available times', mb_strtolower($namePrompt->message));
        $this->assertStringContainsString('mobile number', mb_strtolower($phonePrompt->message));
        $this->assertStringContainsString('available times', mb_strtolower($timePrompt->message));
        $this->assertSame('CONFIRMING', $summary->state);
        $this->assertSame($services[0]->id, $summary->collectedFields['service_id']);
        $this->assertSame($doctors[0]->id, $summary->collectedFields['doctor_id']);
        $this->assertSame('2026-10-15', $summary->collectedFields['date']);
        $this->assertSame('09:00', $summary->collectedFields['time']);
        $this->assertSame('Test Patient', $summary->collectedFields['patient_name']);
        $this->assertSame('254748249882', $summary->collectedFields['patient_phone']);
        foreach (['Dental Cleaning', 'Dr. Amina Njeri', 'Oct 15, 2026', '09:00', 'Test Patient', '254748249882'] as $field) {
            $this->assertStringContainsString($field, $summary->message);
        }
    }

    public function test_booking_keyword_in_patient_name_does_not_restart_collection(): void
    {
        [, $services] = $this->createContext();
        $chat = app(BookingChatService::class);
        $sessionId = 'booking-name-contains-booking';

        $chat->handle($sessionId, 'I want to book an appointment', 'web');
        $chat->handle($sessionId, 'Dental Cleaning', 'web');
        $chat->handle($sessionId, '15/10/2026', 'web');

        $phonePrompt = $chat->handle($sessionId, 'Readiness Booking', 'web');

        $this->assertSame('COLLECTING', $phonePrompt->state);
        $this->assertSame($services[0]->id, $phonePrompt->collectedFields['service_id']);
        $this->assertSame('2026-10-15', $phonePrompt->collectedFields['date']);
        $this->assertSame('Readiness Booking', $phonePrompt->collectedFields['patient_name']);
        $this->assertStringContainsString('mobile number', mb_strtolower($phonePrompt->message));
    }

    public function test_booking_intent_restarts_a_confirming_flow(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $sessionId = 'confirming-booking-restart';

        $chat->handle(
            $sessionId,
            'Book Dental Cleaning tomorrow at 9am. My name is Test Patient. My phone is 254748249882.',
            'web',
        );
        $confirmation = $chat->getState($sessionId);
        $restart = $chat->handle($sessionId, 'I want to book an appointment', 'web');

        $this->assertSame('CONFIRMING', $confirmation['state']);
        $this->assertSame('IDLE', $restart->state);
        $this->assertSame('booking_reset', $restart->source);
        $this->assertNull($restart->collectedFields['service_id']);
        $this->assertNull($restart->collectedFields['date']);
        $this->assertNull($restart->collectedFields['patient_name']);
        $this->assertNull($restart->collectedFields['patient_phone']);
        $this->assertStringContainsString("Let's start over", $restart->message);
    }

    public static function bookingDateInputs(): array
    {
        return [
            'tomorrow' => ['tomorrow', '2026-10-03'],
            'today' => ['today', '2026-10-02'],
            'kesho' => ['kesho', '2026-10-03'],
            'leo' => ['leo', '2026-10-02'],
            'day month year' => ['15/10/2026', '2026-10-15'],
            'year month day' => ['2026-10-15', '2026-10-15'],
            'hyphenated day month year' => ['15-10-2026', '2026-10-15'],
        ];
    }

    #[DataProvider('bookingDateInputs')]
    public function test_date_field_accepts_supported_formats_without_escalating(
        string $dateInput,
        string $expectedDate,
    ): void {
        $this->createContext();
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);
        $sessionId = 'booking-date-'.str_replace(' ', '-', $dateInput);
        $chat->handle($sessionId, 'Book Dental Cleaning', 'web');

        $response = $chat->handle($sessionId, $dateInput, 'web');

        $this->assertSame($expectedDate, $response->collectedFields['date']);
        $this->assertSame('COLLECTING', $response->state);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_unrecognized_date_stays_in_booking_and_shows_available_dates(): void
    {
        $this->createContext();
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);
        $sessionId = 'invalid-booking-date';
        $chat->handle($sessionId, 'Book Dental Cleaning', 'web');

        $response = $chat->handle($sessionId, '32/13/2026', 'web');

        $this->assertSame('COLLECTING', $response->state);
        $this->assertNull($response->collectedFields['date']);
        $this->assertStringContainsString("I couldn't understand '32/13/2026'", $response->message);
        $this->assertStringContainsString('choose an available date from the list', mb_strtolower($response->message));
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_ambiguous_short_date_does_not_become_booking_time(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $sessionId = 'ambiguous-short-date';
        $chat->handle($sessionId, 'Book Dental Cleaning', 'web');

        $ambiguousDate = $chat->handle($sessionId, '03/04', 'web');
        $validDate = $chat->handle($sessionId, 'tomorrow', 'web');

        $this->assertNull($ambiguousDate->collectedFields['date']);
        $this->assertNull($ambiguousDate->collectedFields['time']);
        $this->assertSame(CarbonImmutable::tomorrow()->toDateString(), $validDate->collectedFields['date']);
        $this->assertNull($validDate->collectedFields['time']);
        $this->assertStringContainsString('available times', mb_strtolower($validDate->message));
    }

    public function test_third_unrecognized_booking_message_resets_to_recovery_menu(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $sessionId = 'third-unrecognized-booking';
        $chat->handle($sessionId, 'Book Dental Cleaning', 'web');

        $chat->handle($sessionId, 'purple giraffe', 'web');
        $chat->handle($sessionId, 'purple giraffe', 'web');
        $recoveryMenu = $chat->handle($sessionId, 'purple giraffe', 'web');

        $this->assertSame('IDLE', $recoveryMenu->state);
        $this->assertSame(0, $recoveryMenu->collectedFields['unrecognized_message_count']);
        $this->assertNull($recoveryMenu->collectedFields['service_id']);
        $this->assertStringContainsString('Let me start over', $recoveryMenu->message);
        $this->assertStringContainsString('Reply book', $recoveryMenu->message);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_three_idle_nonsense_messages_show_recovery_without_handoff(): void
    {
        $this->createContext();
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);
        $sessionId = 'three-idle-nonsense-messages';

        $firstResponse = $chat->handle($sessionId, 'blah', 'web');
        $secondResponse = $chat->handle($sessionId, 'blah', 'web');
        $recoveryMenu = $chat->handle($sessionId, 'blah', 'web');

        $this->assertStringContainsString("I didn't quite catch that", $firstResponse->message);
        $this->assertStringContainsString("I'm still not sure I understood", $secondResponse->message);
        $this->assertNotSame($firstResponse->message, $secondResponse->message);
        $this->assertSame(1, $firstResponse->collectedFields['unrecognized_message_count']);
        $this->assertSame(2, $secondResponse->collectedFields['unrecognized_message_count']);
        $this->assertSame('IDLE', $recoveryMenu->state);
        $this->assertSame(0, $recoveryMenu->collectedFields['unrecognized_message_count']);
        $this->assertStringContainsString('Let me start over', $recoveryMenu->message);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_swahili_name_is_collected_before_phone_and_date_hint_is_complete(): void
    {
        [, $services, , $chat, $sessionId, $datePrompt, $namePrompt, $phonePrompt, $timePrompt] = $this->advanceToSwahiliBookingTimeStep();
        $confirmation = $chat->handle($sessionId, '9am', 'web');

        $this->assertStringContainsString('chagua tarehe inayopatikana', mb_strtolower($datePrompt->message));
        $this->assertStringContainsString('saa zinazopatikana', mb_strtolower($namePrompt->message));
        $this->assertSame('Juma', $phonePrompt->collectedFields['patient_name']);
        $this->assertStringContainsString('nambari gani ya simu', mb_strtolower($phonePrompt->message));
        $this->assertStringContainsString('nafasi za muda', mb_strtolower($timePrompt->message));
        $this->assertSame($services[0]->id, $confirmation->collectedFields['service_id']);
        $this->assertSame('Juma', $confirmation->collectedFields['patient_name']);
        $this->assertSame('254712345678', $confirmation->collectedFields['patient_phone']);
        $this->assertSame('CONFIRMING', $confirmation->state);
        $this->assertStringContainsString('Tafadhali thibitisha', $confirmation->message);
    }

    #[DataProvider('swahiliNaturalTimeProvider')]
    public function test_swahili_natural_time_is_parsed_in_booking_flow(
        string $input,
        string $expectedTime,
    ): void {
        [, , $doctor, $chat, $sessionId] = $this->advanceToSwahiliBookingTimeStep();
        DoctorAvailability::query()->where('doctor_id', $doctor->id)->update([
            'start_time' => '00:00',
            'end_time' => '23:30',
        ]);

        $response = $chat->handle($sessionId, $input, 'web');

        if (in_array($expectedTime, ['03:00', '19:00'], true)) {
            $displayTime = $expectedTime === '03:00' ? '3:00 AM' : '7:00 PM';

            $this->assertStringContainsString($displayTime, $response->message);
            $this->assertStringContainsString('Saa zake za kazi ni 8:00 AM hadi 5:00 PM', $response->message);
            $this->assertNull($response->collectedFields['time']);

            return;
        }

        $this->assertSame('CONFIRMING', $response->state);
        $this->assertSame($expectedTime, $response->collectedFields['time']);
        $this->assertStringContainsString($expectedTime, $response->message);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function swahiliNaturalTimeProvider(): array
    {
        return [
            'morning digit' => ['9 asubuhi', '09:00'],
            'morning explicit' => ['saa 3 asubuhi', '03:00'],
            'midday' => ['12 mchana', '12:00'],
            'afternoon' => ['3 mchana', '15:00'],
            'evening' => ['7 jioni', '19:00'],
            'still accepts 24h' => ['09:00', '09:00'],
            'still accepts am/pm' => ['9:30 am', '09:30'],
        ];
    }

    public function test_cancelling_mid_booking_clears_fields_without_creating_an_escalation(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $sessionId = 'cancel-mid-booking';
        $chat->handle($sessionId, 'Book Dental Cleaning', 'web');
        $chat->handle($sessionId, '15/10/2026', 'web');

        $cancelled = $chat->handle($sessionId, 'cancel', 'web');

        $this->assertSame('CANCELLED', $cancelled->state);
        $this->assertNull($cancelled->collectedFields['service_id']);
        $this->assertNull($cancelled->collectedFields['date']);
        $this->assertDatabaseCount('slot_holds', 0);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_yes_without_booking_context_starts_service_selection(): void
    {
        $this->createContext(['Dental Cleaning', 'General Consultation']);

        $response = app(BookingChatService::class)->handle('yes-without-confirmation', 'yes', 'web');

        $this->assertStringContainsString('Great! What service would you like to book?', $response->message);
        $this->assertStringNotContainsString('There is no booking waiting', $response->message);
        $this->assertSame('COLLECTING', $response->state);
    }

    public function test_typoed_booking_request_starts_the_booking_flow(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle(
            'typo-booking',
            'I want to bok an apointment',
            'web',
        );

        $this->assertSame('COLLECTING', $response->state);
        $this->assertStringContainsString('Which service do you need?', $response->message);
    }

    public function test_typoed_service_name_is_recognized_during_booking(): void
    {
        [, $services] = $this->createContext(['Dental Checkup & Cleaning', 'General Consultation']);
        $chat = app(BookingChatService::class);
        $chat->handle('typo-service', 'I want to book an appointment', 'web');

        $chat->handle('typo-service', 'dntl cleanin', 'web');

        $this->assertSame($services[0]->id, $this->state('typo-service')['service_id']);
    }

    public function test_typoed_greeting_is_recognized(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle('typo-greeting', 'helo', 'web');

        $this->assertStringContainsString('Hello!', $response->message);
    }

    public function test_swahili_booking_request_starts_booking_without_creating_an_appointment(): void
    {
        $this->createContext();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'swahili-booking-intent',
            'Ninataka kuweka miadi',
            'web',
        );

        $this->assertSame('COLLECTING', $response->state);
        $this->assertSame('sw', $response->collectedFields['language']);
        $this->assertStringContainsString('Unahitaji huduma gani?', $response->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_slang_and_swahili_doctor_questions_use_the_local_doctor_answer(): void
    {
        [, , $doctors] = $this->createContext();
        $doctors[0]->update(['specialization' => 'Dentist']);
        Http::preventStrayRequests();

        foreach ([
            'do u have a dentst',
            'gimme a dentist',
            'hey can i see a doc',
            'daktari yupi yuko',
            'doctor',
        ] as $index => $message) {
            $response = app(BookingChatService::class)->handle(
                'doctor-question-'.$index,
                $message,
                'web',
            );

            $this->assertSame('hospital_doctors', $response->source, $message);
            $this->assertStringContainsString('Dr. Amina Njeri', $response->message);
            $this->assertSame('IDLE', $response->state);
        }
    }

    public function test_typos_in_location_question_use_the_current_hospital_address(): void
    {
        [$hospital] = $this->createContext();
        $hospital->forceFill(['address' => 'Updated clinic address, Nyahururu'])->save();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'typo-location-question',
            'whre are you locatd',
            'web',
        );

        $this->assertSame('hospital_information', $response->source);
        $this->assertStringContainsString('Updated clinic address, Nyahururu', $response->message);
    }

    public function test_emergency_messages_override_intent_and_preserve_booking_fields(): void
    {
        [$hospital, $services] = $this->createContext();
        $hospital->forceFill(['emergency_phone' => '0700111222'])->save();
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);

        foreach ([
            'chest pain',
            "I can't breathe",
            'dharura',
            'nina maumivu makali',
        ] as $index => $message) {
            $sessionId = 'emergency-during-booking-'.$index;
            $booking = $chat->handle($sessionId, 'Book Dental Cleaning', 'web');
            $emergency = $chat->handle($sessionId, $message, 'web');
            $state = $chat->getState($sessionId);

            $this->assertSame('COLLECTING', $booking->state);
            $this->assertSame('emergency', $emergency->source);
            $this->assertStringContainsString('0700111222', $emergency->message);
            $this->assertSame('COLLECTING', $state['state']);
            $this->assertSame($services[0]->id, $state['service_id']);
        }

        $this->assertDatabaseCount('appointment_requests', 0);
        $this->assertDatabaseCount('escalations', 4);
        $this->assertDatabaseHas('escalations', ['is_urgent' => true]);
    }

    #[DataProvider('freshGreetings')]
    public function test_fresh_greeting_clears_a_stale_rebooking_offer(string $message): void
    {
        [$hospital, $services] = $this->createContext();
        $chat = app(BookingChatService::class);
        $sessionId = 'returning-patient-chat';

        $chat->handle($sessionId, 'My name is Jane Doe', 'web');
        AppointmentRequest::factory()->for($hospital)->create([
            'session_id' => $sessionId,
            'service_id' => $services[0]->id,
            'name' => 'Jane Doe',
            'preferred_date' => today()->subMonth(),
            'status' => AppointmentRequest::STATUS_COMPLETED,
        ]);
        $staleState = $chat->getState($sessionId);
        $staleState['offered_service_id'] = $services[0]->id;
        Conversation::query()
            ->where('session_id', $sessionId)
            ->where('channel', 'web')
            ->latest('id')
            ->firstOrFail()
            ->forceFill(['chat_state' => $staleState])
            ->save();

        $response = $chat->handle($sessionId, $message, 'web');

        $this->assertStringContainsString('Jane Doe', $response->message);
        $this->assertStringNotContainsString('rebook', mb_strtolower($response->message));
        $this->assertSame([], $response->quickReplies);
        $this->assertSame('IDLE', $response->state);
        $this->assertNull($response->collectedFields['offered_service_id']);
        $this->assertDatabaseHas('patients', ['name' => 'Jane Doe']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function freshGreetings(): array
    {
        return [
            'hello' => ['Hello'],
            'hi' => ['Hi'],
            'niaje' => ['Niaje'],
            'habari' => ['Habari'],
        ];
    }

    public function test_expired_whatsapp_rebooking_selection_advances_to_doctor_and_date_steps(): void
    {
        [$hospital, $services, $doctors] = $this->createContext(
            doctorNames: ['Dr. Amina Njeri', 'Dr. Peter Mwangi'],
        );
        $chat = app(BookingChatService::class);
        $phone = '254712345678';
        $sessionId = 'whatsapp:'.$phone;

        $chat->handle($phone, 'Hello', 'whatsapp');
        AppointmentRequest::factory()->for($hospital)->create([
            'session_id' => $sessionId,
            'service_id' => $services[0]->id,
            'name' => 'Jane Doe',
            'preferred_date' => today()->subMonth(),
            'status' => AppointmentRequest::STATUS_COMPLETED,
        ]);
        $staleState = $chat->getState($phone, 'whatsapp');
        $staleState['offered_service_id'] = $services[0]->id;
        Conversation::query()
            ->where('session_id', $sessionId)
            ->where('channel', 'whatsapp')
            ->latest('id')
            ->firstOrFail()
            ->forceFill(['chat_state' => $staleState])
            ->save();

        $this->travel(2)->minutes();
        $doctorPrompt = $chat->handle($phone, 'rebook_yes', 'whatsapp');

        $this->assertSame('COLLECTING', $doctorPrompt->state);
        $this->assertStringContainsString('Which doctor would you prefer?', $doctorPrompt->message);
        $this->assertSame($services[0]->id, $doctorPrompt->collectedFields['service_id']);

        $datePrompt = $chat->handle($phone, 'doctor_'.$doctors[1]->id, 'whatsapp');

        $this->assertSame('COLLECTING', $datePrompt->state);
        $this->assertSame($doctors[1]->id, $datePrompt->collectedFields['doctor_id']);
        $this->assertStringContainsString('What date', $datePrompt->message);
    }

    public function test_unknown_insurance_is_escalated_without_claiming_coverage(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle(
            'insurance-question',
            'Do you accept AcmeCare insurance?',
            'web',
        );

        $this->assertStringContainsString('not sure', $response->message);
        $this->assertSame('insurance_escalation', $response->source);
        $this->assertDatabaseHas('escalations', [
            'session_id' => 'insurance-question',
            'status' => Escalation::STATUS_PENDING,
        ]);
    }

    public function test_configured_insurance_is_confirmed_from_tenant_knowledge(): void
    {
        [$hospital] = $this->createContext();
        $hospital->knowledgeBases()->create([
            'category' => 'payment',
            'question' => 'Does the hospital accept AcmeCare?',
            'keywords' => ['AcmeCare'],
            'answer' => 'We accept AcmeCare insurance.',
            'source' => 'Hospital billing policy',
            'last_updated' => today()->toDateString(),
        ]);

        $response = app(BookingChatService::class)->handle(
            'known-insurance-question',
            'Do you accept AcmeCare insurance?',
            'web',
        );

        $this->assertSame('insurance_information', $response->source);
        $this->assertStringContainsString('listed', $response->message);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_greetings_out_of_scope_and_nonverbal_messages_stay_local(): void
    {
        $this->createContext();
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);

        foreach (['yo', 'sup', 'whats up', 'mambo vipi', 'shikamoo'] as $index => $message) {
            $greeting = $chat->handle('slang-greeting-'.$index, $message, 'web');

            $this->assertSame('hospital_greeting', $greeting->source, $message);
            $this->assertSame('IDLE', $greeting->state);
        }

        foreach (['capital of France', 'who is the president', 'tell me a joke'] as $index => $message) {
            $outOfScope = $chat->handle('out-of-scope-'.$index, $message, 'web');

            $this->assertStringContainsString('Booking Chat Hospital', $outOfScope->message);
            $this->assertSame('IDLE', $outOfScope->state);
        }

        foreach (['?', '...', '😀😀😀'] as $index => $message) {
            $clarification = $chat->handle('nonverbal-message-'.$index, $message, 'web');

            $this->assertSame('clarification', $clarification->source);
            $this->assertStringContainsString('using words', $clarification->message);
            $this->assertSame('IDLE', $clarification->state);
        }
    }

    public function test_booking_does_not_trigger_escalation(): void
    {
        [, $services] = $this->createContext();

        $response = app(BookingChatService::class)->handle('book-no-escalation', 'Book a dental cleaning', 'web');

        $this->assertSame($services[0]->id, $this->state('book-no-escalation')['service_id']);
        $this->assertStringNotContainsString('health worker', mb_strtolower($response->message));
        $this->assertStringNotContainsString('Available services:', $response->message);
    }

    public function test_booking_recovers_from_a_stale_handoff_and_preserves_collected_fields(): void
    {
        $this->travelTo('2026-10-02 08:00:00');
        [, $services, $doctors] = $this->createContext(doctorNames: ['Dr. Amina Njeri']);
        $sessionId = 'booking-state-machine-reproducer';
        $chat = app(BookingChatService::class);
        Http::preventStrayRequests();

        app(PearlieServiceV2::class)->handleEscalationIntent('help me', $sessionId, 'web');

        $servicePrompt = $chat->handle($sessionId, 'I want to book an appointment', 'web');
        $datePrompt = $chat->handle($sessionId, 'Dental Cleaning', 'web');
        $namePrompt = $chat->handle($sessionId, '15/10/2026', 'web');
        $phonePrompt = $chat->handle($sessionId, 'My name is Test Patient', 'web');
        $timePrompt = $chat->handle($sessionId, '254748249882', 'web');
        $confirmation = $chat->handle($sessionId, '9am', 'web');
        $state = $chat->getState($sessionId);

        $this->assertStringContainsString('Which service do you need?', $servicePrompt->message);
        $this->assertSame($services[0]->id, $state['service_id']);
        $this->assertSame($doctors[0]->id, $state['doctor_id']);
        $this->assertStringContainsString('What date would you prefer', $datePrompt->message);
        $this->assertStringContainsString('available times', mb_strtolower($namePrompt->message));
        $this->assertSame(['09:00', '09:30'], array_column($namePrompt->quickReplies, 'value'));
        $this->assertStringContainsString('mobile number', mb_strtolower($phonePrompt->message));
        $this->assertStringContainsString('available times', mb_strtolower($timePrompt->message));
        $this->assertSame('2026-10-15', $state['date']);
        $this->assertSame('09:00', $state['time']);
        $this->assertSame('Test Patient', $state['patient_name']);
        $this->assertSame('254748249882', $state['patient_phone']);
        $this->assertSame('CONFIRMING', $confirmation->state);
        $this->assertStringContainsString('Oct 15, 2026', $confirmation->message);
        $this->assertStringContainsString('Dr. Amina Njeri', $confirmation->message);
        $this->assertStringContainsString('Test Patient', $confirmation->message);
        $this->assertStringContainsString('254748249882', $confirmation->message);
        $this->assertDatabaseCount('escalations', 0);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_unrecognized_messages_during_booking_recover_without_losing_state_or_escalating(): void
    {
        [, $services] = $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('unrecognized-booking-input', 'Book Dental Cleaning', 'web');

        $firstClarification = $chat->handle('unrecognized-booking-input', 'purple giraffe', 'web');
        $recovery = $chat->handle('unrecognized-booking-input', 'purple giraffe', 'web');
        $state = $chat->getState('unrecognized-booking-input');

        $this->assertSame(
            "I didn't quite catch the date. Choose an available date from the list below.",
            $firstClarification->message,
        );
        $this->assertStringContainsString('cancel this booking', $recovery->message);
        $this->assertStringContainsString('speak to a human', $recovery->message);
        $this->assertStringNotContainsString("I didn't quite catch the date", $recovery->message);
        $this->assertStringNotContainsString('Available services at', $recovery->message);
        $this->assertSame('COLLECTING', $state['state']);
        $this->assertSame($services[0]->id, $state['service_id']);
        $this->assertNull($state['date']);
        $this->assertDatabaseCount('escalations', 0);

        $dateResponse = $chat->handle('unrecognized-booking-input', 'tomorrow', 'web');

        $this->assertSame(CarbonImmutable::tomorrow()->toDateString(), $dateResponse->collectedFields['date']);
    }

    public function test_explicit_handoff_during_booking_preserves_fields_when_phone_is_captured(): void
    {
        [, $services] = $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('booking-explicit-handoff', 'Book Dental Cleaning', 'web');

        $handoffPrompt = $chat->handle('booking-explicit-handoff', 'I need a human', 'web');
        $handoffCreated = $chat->handle('booking-explicit-handoff', 'My phone is 254748249882', 'web');
        $continued = $chat->handle('booking-explicit-handoff', 'continue booking', 'web');

        $this->assertStringContainsString('best phone number', mb_strtolower($handoffPrompt->message));
        $this->assertFalse($handoffCreated->collectedFields['escalation_pending']);
        $this->assertSame($services[0]->id, $handoffCreated->collectedFields['service_id']);
        $this->assertSame('254748249882', $handoffCreated->collectedFields['patient_phone']);
        $this->assertDatabaseHas('escalations', ['session_id' => 'booking-explicit-handoff']);
        $this->assertSame('COLLECTING', $continued->state);
        $this->assertSame($services[0]->id, $continued->collectedFields['service_id']);
        $this->assertStringContainsString('What date would you prefer', $continued->message);
    }

    public function test_handoff_and_booking_state_roll_back_together_when_state_persistence_fails(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $sessionId = 'booking-handoff-atomicity';
        $chat->handle($sessionId, 'Book Dental Cleaning', 'web');
        $chat->handle($sessionId, 'I need a human', 'web');
        $stateBeforeHandoff = $chat->getState($sessionId);

        Event::listen('eloquent.creating: '.Conversation::class, function (Conversation $conversation): void {
            if ($conversation->user_message === 'My phone is 254748249882') {
                throw new \RuntimeException('Simulated conversation persistence failure.');
            }
        });

        $failed = false;
        try {
            $chat->handle($sessionId, 'My phone is 254748249882', 'web');
        } catch (\RuntimeException $exception) {
            $failed = $exception->getMessage() === 'Simulated conversation persistence failure.';
        }

        $this->assertTrue($failed);
        $this->assertDatabaseCount('escalations', 0);
        $this->assertSame($stateBeforeHandoff, $chat->getState($sessionId));
        $this->assertSame('COLLECTING', $stateBeforeHandoff['state']);
        $this->assertNull($stateBeforeHandoff['patient_phone']);
        $this->assertTrue($stateBeforeHandoff['escalation_pending']);
    }

    public function test_swahili_handoff_preserves_booking_fields_and_language(): void
    {
        [, $services] = $this->createContext();
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);
        $sessionId = 'swahili-booking-handoff';

        $chat->handle($sessionId, 'Nataka kuweka miadi', 'web');
        $chat->handle($sessionId, 'Dental Cleaning', 'web');
        $handoff = $chat->handle($sessionId, 'Nataka kuongea na mhudumu', 'web');
        $phonePromptState = $chat->getState($sessionId);
        $phoneResponse = $chat->handle($sessionId, '254748249882', 'web');

        $this->assertStringContainsString('shiriki namba yako ya simu', mb_strtolower($handoff->message));
        $this->assertSame('COLLECTING', $phonePromptState['state']);
        $this->assertSame('sw', $phonePromptState['language']);
        $this->assertSame($services[0]->id, $phonePromptState['service_id']);
        $this->assertTrue($phonePromptState['escalation_pending']);
        $this->assertSame('sw', $phoneResponse->collectedFields['language']);
        $this->assertSame($services[0]->id, $phoneResponse->collectedFields['service_id']);
        $this->assertSame('254748249882', $phoneResponse->collectedFields['patient_phone']);
        $this->assertFalse($phoneResponse->collectedFields['escalation_pending']);
        $this->assertDatabaseCount('escalations', 1);
    }

    public function test_explicit_human_request_triggers_escalation(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle('explicit-human', 'I need a human', 'web');

        $this->assertStringContainsString('best phone number', mb_strtolower($response->message));
        $this->assertStringNotContainsString('What service do you need', $response->message);
    }

    public function test_service_recognized_from_ct_abbreviation(): void
    {
        [, $services] = $this->createContext([
            'CT Scan (Head/Chest/Abdomen)',
            'Ultrasound Scan (Obstetric)',
        ]);

        $response = app(BookingChatService::class)->handle('ct-abbrev', 'CT', 'web');

        $this->assertSame($services[0]->id, $this->state('ct-abbrev')['service_id']);
        $this->assertStringContainsString($services[0]->name, $response->message);
        $this->assertStringContainsString('What date would you prefer', $response->message);
    }

    public function test_tenant_chat_response_names_selected_service_before_requesting_date(): void
    {
        [$hospital, $services] = $this->createContext([
            'CT Scan (Head/Chest/Abdomen)',
            'Ultrasound Scan (Obstetric)',
        ]);

        $response = $this->postJson(route('tenant.chat.post', $hospital->slug), [
            'message' => 'CT',
        ]);

        $response->assertOk()
            ->assertJsonPath('state', 'COLLECTING');
        $this->assertStringContainsString($services[0]->name, $response->json('response'));
        $this->assertStringContainsString('What date would you prefer', $response->json('response'));
    }

    public function test_scan_alias_matches_ultrasound_instead_of_ct(): void
    {
        [, $services] = $this->createContext([
            'CT Scan (Head/Chest/Abdomen)',
            'Ultrasound Scan (Obstetric)',
        ]);

        app(BookingChatService::class)->handle('scan-alias', 'scan', 'web');

        $this->assertSame($services[1]->id, $this->state('scan-alias')['service_id']);
    }

    public function test_service_recognized_from_partial_name(): void
    {
        [$hospital, $services] = $this->createContext([
            'Dental Checkup & Cleaning',
            'General Consultation',
        ]);

        $response = app(BookingChatService::class)->handle('service-partial-name', 'I need dental cleaning', 'web');

        $this->assertSame($services[0]->id, $this->state('service-partial-name')['service_id']);
        $this->assertStringContainsString($services[0]->name, $response->message);
        $this->assertStringContainsString('What date would you prefer?', $response->message);
    }

    public function test_booking_does_not_dump_full_service_list(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle('book-no-service-list', 'I want to book an appointment', 'web');

        $this->assertStringContainsString('Which service do you need?', $response->message);
        $this->assertStringNotContainsString('Available services at', $response->message);
    }

    public function test_booking_keyword_beats_escalation_keyword(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle('book-beats-escalation', 'I need a human and I want to book an appointment', 'web');

        $this->assertStringContainsString('Which service do you need?', $response->message);
        $this->assertStringNotContainsString('best phone number', mb_strtolower($response->message));
    }

    public function test_service_ambiguous_asks_which_one(): void
    {
        $this->createContext(['Dental Checkup & Cleaning', 'Teeth Cleaning']);

        $response = app(BookingChatService::class)->handle('service-ambiguous', 'Book a cleaning', 'web');

        $this->assertNull($this->state('service-ambiguous')['service_id']);
        $this->assertStringContainsString('Which service do you need?', $response->message);
    }

    public function test_multi_field_message_skips_matching_prompt(): void
    {
        [, $services, $doctors] = $this->createContext([
            'Dental Checkup & Cleaning',
            'Optical Eye Checkup',
        ]);
        DoctorAvailability::query()
            ->where('doctor_id', $doctors[0]->id)
            ->update([
                'start_time' => '08:00',
                'end_time' => '17:00',
                'is_active' => true,
            ]);

        $response = app(BookingChatService::class)->handle(
            'multi-field-skip',
            'Book a dental checkup tomorrow at 10am. My name is Patricia Wanjiku. My phone is 254748249882.',
            'web',
        );

        $this->assertSame($services[0]->id, $this->state('multi-field-skip')['service_id']);
        $this->assertSame(CarbonImmutable::now()->addDay()->toDateString(), $this->state('multi-field-skip')['date']);
        $this->assertSame('10:00', $this->state('multi-field-skip')['time']);
        $this->assertSame('Patricia Wanjiku', $this->state('multi-field-skip')['patient_name']);
        $this->assertSame('254748249882', $this->state('multi-field-skip')['patient_phone']);
        $this->assertSame('CONFIRMING', $response->state);
    }

    public function test_mid_booking_escalation_preserves_state(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);

        $chat->handle('mid-booking-escalation', 'Book Dental Cleaning', 'web');
        $escalation = $chat->handle('mid-booking-escalation', 'I need to speak to someone', 'web');
        $continue = $chat->handle('mid-booking-escalation', 'continue booking', 'web');

        $this->assertStringContainsString('best phone number', mb_strtolower($escalation->message));
        $this->assertSame('COLLECTING', $continue->state);
        $this->assertStringContainsString('What date would you prefer?', $continue->message);
        $this->assertStringNotContainsString('Available services at', $continue->message);
    }

    public function test_continue_booking_after_human_escalation_uses_service_prompt(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);

        $chat->handle('continue-booking-after-escalation', 'I want to book an appointment', 'web');
        $chat->handle('continue-booking-after-escalation', 'I need to speak to someone', 'web');
        $continue = $chat->handle('continue-booking-after-escalation', 'continue booking', 'web');

        $this->assertStringContainsString('Which service do you need?', $continue->message);
        $this->assertStringNotContainsString('Available services at', $continue->message);
    }

    public function test_cancel_clears_state(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle('cancel-booking', 'Book Dental Cleaning', 'web');
        $cancelled = app(BookingChatService::class)->handle('cancel-booking', 'cancel', 'web');

        $this->assertSame("No problem! I've cancelled that. What else can I help you with?", $cancelled->message);
        $this->assertSame('IDLE', $cancelled->state);
        $this->assertNull($cancelled->collectedFields['service_id']);
    }

    public function test_idle_cancel_does_not_cancel_a_nonexistent_booking(): void
    {
        $this->createContext();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle('idle-cancel', 'cancel', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertStringNotContainsString('booking has been cancelled', mb_strtolower($response->message));
    }

    public function test_greeting_from_idle_uses_chatbot_name(): void
    {
        [$hospital] = $this->createContext();
        $hospital->forceFill(['chatbot_name' => 'Pearlie'])->save();

        $response = app(BookingChatService::class)->handle('idle-greeting', 'hello', 'web');

        $this->assertStringContainsString('Pearlie', $response->message);
    }

    public function test_hi_gets_one_warm_personalized_greeting(): void
    {
        [$hospital] = $this->createContext();
        $hospital->forceFill([
            'name' => 'Pearl Hospital',
            'chatbot_name' => 'Pearlie',
        ])->save();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle('254748249811', 'Hi', 'whatsapp');

        $this->assertSame(
            "Hello! 👋🏾 I'm Pearlie, Pearl Hospital's AI health assistant. How can I help you today? I can help you book an appointment, check doctor availability, or answer any questions about our services.",
            $response->message,
        );
        $this->assertSame('hospital_greeting', $response->source);
        $this->assertSame(1, Conversation::query()
            ->where('session_id', 'whatsapp:254748249811')
            ->where('channel', 'whatsapp')
            ->count());
    }

    public function test_are_you_okay_gets_a_casual_reply_without_escalation(): void
    {
        $this->createContext();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            '254748249812',
            'Are you okay?',
            'whatsapp',
        );

        $this->assertSame('social', $response->source);
        $this->assertStringContainsString('Asante', $response->message);
        $this->assertStringContainsString('ready to assist you', mb_strtolower($response->message));
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_how_are_you_gets_a_natural_reply_without_escalation(): void
    {
        $this->createContext();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'how-are-you-session',
            'How are you?',
            'web',
        );

        $this->assertSame("I'm doing well, Asante! How are you feeling today?", $response->message);
        $this->assertSame('social', $response->source);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_self_introduction_is_saved_and_does_not_escalate(): void
    {
        $this->createContext();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'self-introduction-session',
            "Hello, I'm Dominic",
            'web',
        );

        $this->assertSame('IDLE', $response->state);
        $this->assertDatabaseHas('patients', [
            'name' => 'Dominic',
            'channel' => 'web',
            'preferred_language' => 'en',
        ]);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_patient_language_is_remembered_between_sessions_and_can_be_switched(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $profileIdentity = 'stable-profile-for-language-memory';

        $swahili = $chat->handle(
            'language-memory-swahili-session',
            'Nisaidie',
            'web',
            $profileIdentity,
        );
        $remembered = $chat->handle(
            'language-memory-returning-session',
            '...',
            'web',
            $profileIdentity,
        );
        $switched = $chat->handle(
            'language-memory-english-session',
            'Hello',
            'web',
            $profileIdentity,
        );

        $this->assertSame('sw', $swahili->collectedFields['language']);
        $this->assertStringContainsString('Tafadhali tuma swali', $remembered->message);
        $this->assertSame('en', $switched->collectedFields['language']);
        $this->assertStringContainsString("Hello! 👋🏾 I'm", $switched->message);
        $this->assertDatabaseHas('patients', [
            'identity_hash' => hash('sha256', implode(':', [
                hospital()->id,
                'web',
                $profileIdentity,
            ])),
            'preferred_language' => 'en',
        ]);
    }

    public function test_correction_uses_recent_history_and_does_not_create_a_booking(): void
    {
        [$hospital] = $this->createContext();
        $sessionId = 'correction-history-session';
        foreach ([
            ['I need help with the hospital services.', 'I can help with hospital services.'],
            ['What services are available?', 'You asked me to book Digital X-Ray.'],
            ['I did not say I wanted a booking.', 'I understand.'],
        ] as [$userMessage, $aiResponse]) {
            Conversation::query()->create([
                'session_id' => $sessionId,
                'user_message' => $userMessage,
                'ai_response' => $aiResponse,
                'channel' => 'web',
            ]);
        }

        $capturedMessages = [];
        Http::preventStrayRequests();
        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => function (ClientRequest $request) use (&$capturedMessages) {
                $capturedMessages = $request->data()['messages'];

                return Http::response([
                    'choices' => [[
                        'message' => [
                            'content' => "You're right, I'm sorry for assuming that. What would you like help with?",
                        ],
                    ]],
                ]);
            },
        ]);

        $response = app(BookingChatService::class)->handle(
            $sessionId,
            'I did not say that',
            'web',
        );

        $this->assertStringContainsString('my apologies', mb_strtolower($response->message));
        $this->assertStringNotContainsString('Digital X-Ray', $response->message);
        $this->assertSame('IDLE', $response->state);
        $this->assertTrue(collect($capturedMessages)->contains(
            fn (array $message): bool => $message['content'] === 'You asked me to book Digital X-Ray.',
        ));
        $this->assertFalse(collect($capturedMessages)->contains(
            fn (array $message): bool => $message['content'] === 'I need help with the hospital services.',
        ));
        $this->assertCount(7, $capturedMessages);
        $this->assertDatabaseCount('appointment_requests', 0);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_greeting_after_timeout_is_sent_once(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('timeout-greeting-session', 'How are you?', 'web');
        $this->travel(2)->minutes();

        $response = $chat->handle('timeout-greeting-session', 'Hello', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertSame('session_timeout', $response->source);
        $this->assertSame(1, substr_count($response->message, "Hello! 👋🏾 I'm"));
        $this->assertStringNotContainsString('expired', mb_strtolower($response->message));
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_direction_keyword_returns_the_hospital_location(): void
    {
        [$hospital] = $this->createContext();
        $hospital->forceFill([
            'address' => 'Nyahururu, along the Nyahururu-Nakuru road',
        ])->save();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            '254748249813',
            'Direction',
            'whatsapp',
        );

        $this->assertSame('hospital_information', $response->source);
        $this->assertStringContainsString('Nyahururu, along the Nyahururu-Nakuru road', $response->message);
        $this->assertStringNotContainsString('There is no booking waiting', $response->message);
    }

    public function test_direction_question_during_date_collection_answers_and_resets_the_booking(): void
    {
        [$hospital] = $this->createContext(['Ultrasound Scan']);
        $hospital->forceFill([
            'address' => 'Nyahururu, along the Nyahururu-Nakuru road',
        ])->save();
        $chat = app(BookingChatService::class);
        $chat->handle('direction-during-booking', 'Book Ultrasound Scan', 'web');

        $response = $chat->handle('direction-during-booking', 'Direction', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertStringContainsString('Nyahururu, along the Nyahururu-Nakuru road', $response->message);
        $this->assertStringContainsString('would you still like to book Ultrasound Scan', $response->message);
        $this->assertNull($response->collectedFields['service_id']);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_keyboard_gibberish_gets_a_polite_local_clarification(): void
    {
        $this->createContext();
        Http::preventStrayRequests();

        $chat = app(BookingChatService::class);
        $response = $chat->handle('keyboard-gibberish', 'asdfgh', 'web');
        $followUp = $chat->handle('keyboard-gibberish', 'asdfgh', 'web');

        $this->assertSame('clarification', $response->source);
        $this->assertStringContainsString('didn\'t quite catch that', $response->message);
        $this->assertStringContainsString('book an appointment', mb_strtolower($response->message));
        $this->assertStringContainsString('question about our services', mb_strtolower($response->message));
        $this->assertNotSame($response->message, $followUp->message);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_greeting_during_booking_prompts_for_the_next_missing_field(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('active-greeting', 'Book Dental Cleaning', 'web');

        $response = $chat->handle('active-greeting', 'hello', 'web');

        $this->assertSame('COLLECTING', $response->state);
        $this->assertStringContainsString('What date would you prefer?', $response->message);
        $this->assertStringNotContainsString('healthcare assistant', mb_strtolower($response->message));
    }

    public function test_out_of_scope_stays_on_topic(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle('out-of-scope', 'What is the capital of Kenya?', 'web');

        $this->assertStringContainsString('services, appointments, and hospital information', $response->message);
    }

    public function test_extracts_doctor_by_full_name(): void
    {
        [, , $doctors] = $this->createContext();

        app(BookingChatService::class)->handle('extract-doctor-full', 'Book with Dr. Amina Njeri', 'web');

        $this->assertSame($doctors[0]->id, $this->state('extract-doctor-full')['doctor_id']);
    }

    public function test_extracts_doctor_by_last_name(): void
    {
        [, , $doctors] = $this->createContext();

        app(BookingChatService::class)->handle('extract-doctor-last', 'Book with Dr. Njeri', 'web');

        $this->assertSame($doctors[0]->id, $this->state('extract-doctor-last')['doctor_id']);
    }

    public function test_extracts_doctor_by_first_name(): void
    {
        [, , $doctors] = $this->createContext();

        app(BookingChatService::class)->handle('extract-doctor-first', 'Book with Amina', 'web');

        $this->assertSame($doctors[0]->id, $this->state('extract-doctor-first')['doctor_id']);
    }

    public function test_extracts_tomorrow_as_the_booking_date(): void
    {
        $this->travelTo('2026-10-02 08:00:00');
        $this->createContext();

        app(BookingChatService::class)->handle('extract-date-tomorrow', 'Book for tomorrow', 'web');

        $this->assertSame('2026-10-03', $this->state('extract-date-tomorrow')['date']);
    }

    public function test_extracts_next_monday_as_the_booking_date(): void
    {
        $this->travelTo('2026-10-02 08:00:00');
        $this->createContext();

        app(BookingChatService::class)->handle('extract-date-monday', 'Book next Monday', 'web');

        $this->assertSame('2026-10-05', $this->state('extract-date-monday')['date']);
    }

    public function test_extracts_an_explicit_booking_date(): void
    {
        $this->travelTo('2026-10-02 08:00:00');
        $this->createContext();

        app(BookingChatService::class)->handle('extract-date-explicit', 'Book for 2026-10-15', 'web');

        $this->assertSame('2026-10-15', $this->state('extract-date-explicit')['date']);
    }

    public function test_booking_date_prompt_directs_the_patient_to_available_date_options(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle(
            'date-format-prompt',
            'Book Dental Cleaning',
            'web',
        );

        $this->assertStringContainsString('choose an available date from the list below', mb_strtolower($response->message));
        $this->assertNotEmpty($response->quickReplies);
        $this->assertSame('2026-10-03', $response->quickReplies[0]['value']);
    }

    public function test_booking_accepts_iso_kenyan_and_hyphenated_dates_and_natural_language(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);

        foreach ([
            'iso' => ['2026-10-15', '2026-10-15'],
            'kenyan' => ['15/10/2026', '2026-10-15'],
            'hyphenated' => ['15-10-2026', '2026-10-15'],
            'english-natural-date' => ['October 15, 2026', '2026-10-15'],
            'swahili-natural-date' => ['tarehe 15 Oktoba 2026', '2026-10-15'],
            'next-monday' => ['next Monday', '2026-10-05'],
            'swahili-weekday' => ['Jumatatu', '2026-10-05'],
            'tomorrow' => ['tomorrow', '2026-10-03'],
            'swahili-tomorrow' => ['kesho', '2026-10-03'],
        ] as $case => [$input, $expectedDate]) {
            $sessionId = 'date-format-'.$case;
            $chat->handle($sessionId, 'Book Dental Cleaning', 'web');
            $response = $chat->handle($sessionId, $input, 'web');

            $this->assertSame($expectedDate, $response->collectedFields['date']);
        }
    }

    public function test_ambiguous_date_is_rejected_with_available_date_guidance(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('date-ambiguous', 'Book Dental Cleaning', 'web');

        $response = $chat->handle('date-ambiguous', '03/04', 'web');

        $this->assertSame('COLLECTING', $response->state);
        $this->assertNull($response->collectedFields['date']);
        $this->assertStringContainsString('Sorry, I didn\'t catch that', $response->message);
        $this->assertStringContainsString('choose an available date from the list', mb_strtolower($response->message));
    }

    public function test_past_date_is_rejected_with_future_date_guidance(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('date-past', 'Book Dental Cleaning', 'web');

        $response = $chat->handle('date-past', '01/01/2020', 'web');

        $this->assertNull($response->collectedFields['date']);
        $this->assertStringContainsString('date is in the past', $response->message);
        $this->assertStringContainsString('choose a future date from the list', mb_strtolower($response->message));
    }

    public function test_date_more_than_twelve_months_ahead_is_rejected(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('date-too-far', 'Book Dental Cleaning', 'web');

        $response = $chat->handle('date-too-far', '01/01/2030', 'web');

        $this->assertNull($response->collectedFields['date']);
        $this->assertStringContainsString('too far ahead', $response->message);
        $this->assertStringContainsString('choose an available date from the list', mb_strtolower($response->message));
    }

    public function test_swahili_booking_date_prompt_and_invalid_date_guidance_are_in_swahili(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $prompt = $chat->handle('date-swahili', 'Nataka Dental Cleaning', 'web');
        $response = $chat->handle('date-swahili', '03/04', 'web');

        $this->assertStringContainsString('chagua tarehe inayopatikana', mb_strtolower($prompt->message));
        $this->assertStringContainsString('Samahani', $response->message);
        $this->assertStringContainsString('tafadhali', mb_strtolower($response->message));

        $chat->handle('date-swahili-past', 'Nataka Dental Cleaning', 'web');
        $pastDateResponse = $chat->handle('date-swahili-past', '01/01/2020', 'web');

        $this->assertStringContainsString('imepita', mb_strtolower($pastDateResponse->message));

        $chat->handle('date-swahili-future', 'Nataka Dental Cleaning', 'web');
        $futureDateResponse = $chat->handle('date-swahili-future', '01/01/2030', 'web');

        $this->assertStringContainsString('chagua tarehe', mb_strtolower($futureDateResponse->message));
    }

    public function test_extracts_9am_as_the_booking_time(): void
    {
        $this->createContext();

        app(BookingChatService::class)->handle('extract-time-9am', 'Book at 9am', 'web');

        $this->assertSame('09:00', $this->state('extract-time-9am')['time']);
    }

    public function test_extracts_1430_as_the_booking_time(): void
    {
        $this->createContext();

        app(BookingChatService::class)->handle('extract-time-1430', 'Book at 14:30', 'web');

        $this->assertSame('14:30', $this->state('extract-time-1430')['time']);
    }

    public function test_extracts_name_email_and_both_kenyan_phone_formats(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);

        $chat->handle(
            'extract-contact-international',
            'Book Dental Cleaning. My name is John Doe, phone 254712345678, email patient@test.com',
            'web',
        );
        $internationalState = $chat->getState('extract-contact-international');
        $chat->handle(
            'extract-contact-local',
            'Book Dental Cleaning. My name is Jane Doe, phone 0712345678, email jane@test.com',
            'web',
        );
        $localState = $chat->getState('extract-contact-local');

        $this->assertSame('254712345678', $internationalState['patient_phone']);
        $this->assertSame('254712345678', $localState['patient_phone']);
        $this->assertSame('John Doe', $internationalState['patient_name']);
        $this->assertSame('patient@test.com', $internationalState['patient_email']);
    }

    public function test_idle_booking_intent_transitions_to_collecting(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle('state-idle-collecting', 'Book dental', 'web');

        $this->assertSame('COLLECTING', $response->state);
        $this->assertSame('COLLECTING', $this->state('state-idle-collecting')['state']);
    }

    public function test_collecting_requests_a_missing_date(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle('state-missing-date', 'Book Dental Cleaning', 'web');

        $this->assertStringContainsString('What date', $response->message);
        $this->assertSame('COLLECTING', $response->state);
    }

    public function test_all_fields_transition_to_confirmation_with_summary(): void
    {
        [$hospital] = $this->createContext();

        $response = app(BookingChatService::class)->handle(
            'state-all-fields',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );

        $this->assertSame('CONFIRMING', $response->state);
        $this->assertStringContainsString('Dental Cleaning', $response->message);
        $this->assertStringContainsString('Dr. Amina Njeri', $response->message);
        $this->assertStringNotContainsString('email', mb_strtolower($response->message));
        $this->assertStringNotContainsString('KSh', $response->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_confirmation_yes_asks_for_payment_method_before_stk_push(): void
    {
        [$hospital] = $this->createContext(price: 1, mpesaEnabled: true);
        $this->configureMpesaFakes();
        $chat = app(BookingChatService::class);
        $summary = $chat->handle(
            'state-confirm-yes',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );

        $this->assertSame('CONFIRMING', $summary->state);
        $this->assertStringContainsString('M-Pesa amount: KSh 1.00', $summary->message);

        $paymentChoice = $chat->handle('state-confirm-yes', 'yes', 'web');

        $this->assertSame('PAYMENT_CHOICE', $paymentChoice->state);
        $this->assertStringContainsString('pay now via M-Pesa', $paymentChoice->message);
        $this->assertDatabaseCount('appointment_requests', 0);

        $response = $chat->handle('state-confirm-yes', 'Pay now', 'web');
        $this->assertSame('PAYMENT_PENDING', $response->state);
        $this->assertSame(1, AppointmentRequest::query()->where('id', $response->appointmentId)->count());
        $this->assertTrue($response->paymentRequired);
        $this->assertStringNotContainsString('KSh', $response->message);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/mpesa/stkpush/v1/processrequest'));
    }

    public function test_cash_only_mode_confirms_without_offering_mpesa(): void
    {
        [$hospital] = $this->createContext(
            price: 1,
            bookingPaymentMode: Hospital::BOOKING_PAYMENT_MODE_CASH,
        );
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);
        $summary = $chat->handle(
            'state-cash-only-mode',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882.',
            'web',
        );

        $response = $chat->handle('state-cash-only-mode', 'yes', 'web');
        $appointment = AppointmentRequest::query()->where('session_id', 'state-cash-only-mode')->firstOrFail();

        $this->assertSame('CONFIRMING', $summary->state);
        $this->assertStringContainsString('Payment of KSh 1.00 is due at the hospital', $summary->message);
        $this->assertSame('COMPLETED', $response->state);
        $this->assertStringNotContainsString('pay now via M-Pesa', mb_strtolower($response->message));
        $this->assertSame(AppointmentRequest::STATUS_CONFIRMED, $appointment->status);
        $this->assertSame('pending', $appointment->payment_status);
        $this->assertSame('cash', $appointment->payment_method);
        $this->assertSame('chat', $appointment->booking_source);
        $this->assertSame('at_hospital', $appointment->payment_due_at);
        $this->assertDatabaseMissing('slot_holds', ['appointment_request_id' => $appointment->id]);
        $this->assertDatabaseCount('mpesa_payments', 0);
    }

    public function test_no_payment_mode_confirms_without_creating_payment_or_receipt(): void
    {
        $this->createContext(
            price: 1,
            bookingPaymentMode: Hospital::BOOKING_PAYMENT_MODE_NONE,
        );
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);
        $summary = $chat->handle(
            'state-no-payment-mode',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882.',
            'web',
        );

        $response = $chat->handle('state-no-payment-mode', 'yes', 'web');
        $appointment = AppointmentRequest::query()->where('session_id', 'state-no-payment-mode')->firstOrFail();

        $this->assertStringNotContainsString('KSh', $summary->message);
        $this->assertSame('COMPLETED', $response->state);
        $this->assertStringNotContainsString('payment', mb_strtolower($response->message));
        $this->assertStringContainsString($appointment->booking_reference, $response->message);
        $this->assertStringContainsString('Dental Cleaning', $response->message);
        $this->assertStringContainsString('Dr. Amina Njeri', $response->message);
        $this->assertStringContainsString('Booking Chat Hospital', $response->message);
        $this->assertStringContainsString('Please arrive 15 minutes early', $response->message);
        $this->assertStringContainsString('254748249882', $response->message);
        $this->assertSame(AppointmentRequest::STATUS_CONFIRMED, $appointment->status);
        $this->assertSame('not_required', $appointment->payment_status);
        $this->assertSame('none', $appointment->payment_method);
        $this->assertNull($appointment->payment_due_at);
        $this->assertSame(0.0, $appointment->fresh()->payment_amount);
        $this->assertDatabaseMissing('slot_holds', ['appointment_request_id' => $appointment->id]);
        $this->assertDatabaseCount('mpesa_payments', 0);
        $this->assertDatabaseCount('receipts', 0);
    }

    public function test_patient_can_pay_at_hospital_without_triggering_mpesa(): void
    {
        [$hospital] = $this->createContext(price: 1, mpesaEnabled: true);
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);
        $chat->handle(
            'state-pay-at-hospital',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882.',
            'web',
        );
        $choice = $chat->handle('state-pay-at-hospital', 'yes', 'web');

        $response = $chat->handle('state-pay-at-hospital', 'Pay at hospital', 'web');
        $appointment = AppointmentRequest::query()->where('session_id', 'state-pay-at-hospital')->firstOrFail();

        $this->assertSame('PAYMENT_CHOICE', $choice->state);
        $this->assertSame('COMPLETED', $response->state);
        $this->assertSame(AppointmentRequest::STATUS_CONFIRMED, $appointment->status);
        $this->assertSame('pending', $appointment->payment_status);
        $this->assertSame('cash', $appointment->payment_method);
        $this->assertSame('at_hospital', $appointment->payment_due_at);
        $this->assertStringContainsString('Payment of KES 1.00 is due at the hospital', $response->message);
        $this->assertDatabaseCount('mpesa_payments', 0);
    }

    public function test_invalid_early_time_offers_available_slots_before_confirmation(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle(
            'alternative-early-time',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 3am. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );

        $this->assertStringContainsString('09:00, 09:30', $response->message);
        $this->assertStringNotContainsString('03:00', $response->message);
        $this->assertSame('COLLECTING', $response->state);
        $this->assertNull($response->collectedFields['time']);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_unavailable_time_offers_alternatives_before_confirmation(): void
    {
        [, , $doctors] = $this->createContext();
        DoctorAvailability::query()
            ->where('doctor_id', $doctors[0]->id)
            ->where('day_of_week', 6)
            ->firstOrFail()
            ->update([
                'start_time' => '09:30',
                'end_time' => '11:00',
                'is_active' => true,
            ]);
        $chat = app(BookingChatService::class);
        $response = $chat->handle(
            'alternative-same-day',
            'Book Dental Cleaning with Dr. Amina Njeri Saturday at 2pm. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );

        $this->assertStringContainsString('09:30, 10:00, 10:30', $response->message);
        $this->assertSame('COLLECTING', $response->state);
        $this->assertSame('2026-10-03', $response->collectedFields['date']);
        $this->assertNull($response->collectedFields['time']);
        $this->assertSame($doctors[0]->id, $response->collectedFields['doctor_id']);
        $this->assertSame('Test Patient', $response->collectedFields['patient_name']);
        $this->assertDatabaseCount('appointment_requests', 0);

    }

    public function test_unavailable_date_offers_the_nearest_available_days(): void
    {
        [, , $doctors] = $this->createContext();
        DoctorAvailability::query()
            ->where('doctor_id', $doctors[0]->id)
            ->whereIn('day_of_week', [0, 6])
            ->update(['is_active' => false]);
        $chat = app(BookingChatService::class);
        $response = $chat->handle(
            'alternative-nearest-days',
            'Book Dental Cleaning with Dr. Amina Njeri Saturday at 9am. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );

        $this->assertStringContainsString('Monday October 5', $response->message);
        $this->assertStringContainsString('Tuesday October 6', $response->message);
        $this->assertStringContainsString('Wednesday October 7', $response->message);
        $this->assertStringContainsString('05/10/2026', $response->message);
        $this->assertStringContainsString('06/10/2026', $response->message);
        $this->assertStringContainsString('07/10/2026', $response->message);
        $this->assertSame('COLLECTING', $response->state);
        $this->assertNull($response->collectedFields['date']);
        $this->assertNull($response->collectedFields['time']);
        $this->assertSame($doctors[0]->id, $response->collectedFields['doctor_id']);
        $this->assertSame('Test Patient', $response->collectedFields['patient_name']);
        $this->assertDatabaseCount('appointment_requests', 0);

        $swahiliResponse = $chat->handle(
            'alternative-nearest-days-swahili',
            'Nataka Dental Cleaning with Dr. Amina Njeri Saturday at 9am. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );

        $this->assertStringContainsString('hapatikani', mb_strtolower($swahiliResponse->message));
        $this->assertStringContainsString('05/10/2026', $swahiliResponse->message);
        $this->assertStringContainsString('06/10/2026', $swahiliResponse->message);
        $this->assertStringContainsString('07/10/2026', $swahiliResponse->message);
        $this->assertStringNotContainsString('October', $swahiliResponse->message);
    }

    public function test_user_picks_an_alternative_slot_and_booking_succeeds(): void
    {
        [, , $doctors] = $this->createContext();
        DoctorAvailability::query()
            ->where('doctor_id', $doctors[0]->id)
            ->where('day_of_week', 6)
            ->firstOrFail()
            ->update([
                'start_time' => '09:30',
                'end_time' => '11:00',
                'is_active' => true,
            ]);
        $chat = app(BookingChatService::class);
        $alternatives = $chat->handle(
            'alternative-booking-success',
            'Book Dental Cleaning with Dr. Amina Njeri Saturday at 2pm. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );
        $confirmation = $chat->handle('alternative-booking-success', '09:30', 'web');

        $chat->handle('alternative-booking-success', 'yes', 'web');
        $response = $chat->handle('alternative-booking-success', 'Pay at hospital', 'web');
        $appointment = AppointmentRequest::query()
            ->where('session_id', 'alternative-booking-success')
            ->firstOrFail();

        $this->assertStringContainsString('09:30, 10:00, 10:30', $alternatives->message);
        $this->assertSame('CONFIRMING', $confirmation->state);
        $this->assertSame('COMPLETED', $response->state);
        $this->assertSame('2026-10-03', CarbonImmutable::parse($appointment->preferred_date)->toDateString());
        $this->assertSame('09:30', CarbonImmutable::parse($appointment->slot_start_time)->format('H:i'));
        $this->assertSame($doctors[0]->id, $appointment->doctor_id);
        $this->assertModelExists($appointment);
    }

    public function test_doctor_selection_filters_by_service_specialty(): void
    {
        [, $services, $doctors] = $this->createContext(
            doctorNames: ['Dr. Amina Njeri', 'Dr. Brian Otieno', 'Dr. Sarah Wambui'],
        );
        $services[0]->update(['requires_specialty' => 'Dentist']);
        $doctors[0]->update(['specialization' => 'Dentist']);
        $doctors[1]->update(['specialization' => 'General']);
        $doctors[2]->update(['specialization' => 'Dentist']);

        $response = app(BookingChatService::class)->handle(
            'specialty-filter',
            'Book Dental Cleaning',
            'web',
        );

        $this->assertStringContainsString('Dr. Amina Njeri', $response->message);
        $this->assertStringContainsString('Dr. Sarah Wambui', $response->message);
        $this->assertStringNotContainsString('Dr. Brian Otieno', $response->message);
    }

    public function test_doctor_selection_falls_back_when_no_matching_specialty_exists(): void
    {
        [, $services, $doctors] = $this->createContext(
            doctorNames: ['Dr. Amina Njeri', 'Dr. Brian Otieno'],
        );
        $services[0]->update(['requires_specialty' => 'Dentist']);
        $doctors[0]->update(['specialization' => 'General']);
        $doctors[1]->update(['specialization' => 'General']);

        $response = app(BookingChatService::class)->handle(
            'specialty-fallback',
            'Book Dental Cleaning',
            'web',
        );

        $this->assertStringContainsString('No doctors with the Dentist specialty', $response->message);
        $this->assertStringContainsString('Dr. Amina Njeri', $response->message);
        $this->assertStringContainsString('Dr. Brian Otieno', $response->message);
        $this->assertSame('COLLECTING', $response->state);
        $this->assertNull($response->collectedFields['doctor_id']);

        $confirmation = app(BookingChatService::class)->handle(
            'specialty-fallback',
            'Dr. Brian Otieno tomorrow at 9am. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );
        app(BookingChatService::class)->handle('specialty-fallback', 'yes', 'web');
        $booking = app(BookingChatService::class)->handle('specialty-fallback', 'Pay at hospital', 'web');
        $appointment = AppointmentRequest::query()
            ->where('session_id', 'specialty-fallback')
            ->firstOrFail();

        $this->assertSame('CONFIRMING', $confirmation->state);
        $this->assertSame('COMPLETED', $booking->state);
        $this->assertSame($doctors[1]->id, $appointment->doctor_id);
        $this->assertModelExists($appointment);
    }

    public function test_extract_doctor_rejects_a_mismatched_service_specialty(): void
    {
        [, $services, $doctors] = $this->createContext(
            doctorNames: ['Dr. Amina Njeri', 'Dr. Brian Otieno'],
        );
        $services[0]->update(['requires_specialty' => 'Dentist']);
        $doctors[0]->update(['specialization' => 'Dentist']);
        $doctors[1]->update(['specialization' => 'General']);

        $response = app(BookingChatService::class)->handle(
            'specialty-mismatch',
            'Book Dental Cleaning with Dr. Brian Otieno',
            'web',
        );

        $this->assertStringContainsString('Dr. Brian Otieno does not offer Dental Cleaning', $response->message);
        $this->assertStringContainsString('Dr. Amina Njeri', $response->message);
        $this->assertSame('COLLECTING', $response->state);
        $this->assertNull($response->collectedFields['doctor_id']);
    }

    public function test_service_without_specialty_shows_all_active_doctors(): void
    {
        $this->createContext(
            serviceNames: ['General Consultation'],
            doctorNames: ['Dr. Amina Njeri', 'Dr. Brian Otieno'],
        );

        $chat = app(BookingChatService::class);
        $doctorPrompt = $chat->handle('specialty-not-required', 'Book General Consultation', 'web');
        $datePrompt = $chat->handle('specialty-not-required', 'Dr. Amina Njeri', 'web');
        $timePrompt = $chat->handle('specialty-not-required', 'tomorrow', 'web');

        $this->assertStringContainsString('Dr. Amina Njeri', $doctorPrompt->message);
        $this->assertStringContainsString('Dr. Brian Otieno', $doctorPrompt->message);
        $this->assertStringContainsString('Which doctor', $doctorPrompt->message);
        $this->assertStringContainsString('What date would you prefer', $datePrompt->message);
        $this->assertStringContainsString('available times', mb_strtolower($timePrompt->message));
        $this->assertSame(['09:00', '09:30'], array_column($timePrompt->quickReplies, 'value'));
    }

    public function test_confirmation_no_returns_to_idle_without_creating_appointment(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle(
            'state-confirm-no',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );

        $response = $chat->handle('state-confirm-no', 'no', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_one_in_confirmation_completes_the_booking_instead_of_repeating_the_prompt(): void
    {
        $this->createContext(bookingPaymentMode: Hospital::BOOKING_PAYMENT_MODE_CASH);
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);
        $summary = $chat->handle(
            'state-confirm-one',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882.',
            'web',
        );

        $response = $chat->handle('state-confirm-one', '1', 'web');

        $this->assertSame('CONFIRMING', $summary->state);
        $this->assertSame('COMPLETED', $response->state);
        $this->assertTrue($response->confirmationNotificationQueued);
        $this->assertStringContainsString('Your appointment is confirmed.', $response->message);
        $this->assertStringNotContainsString('Please confirm:', $response->message);
        $this->assertDatabaseHas('appointment_requests', [
            'session_id' => 'state-confirm-one',
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
    }

    public function test_two_in_confirmation_declines_the_booking_request(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle(
            'state-confirm-two',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882.',
            'web',
        );

        $response = $chat->handle('state-confirm-two', '2', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_hapana_in_confirmation_declines_the_booking_request(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle(
            'state-confirm-hapana',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882.',
            'web',
        );

        $response = $chat->handle('state-confirm-hapana', 'hapana', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_confirmation_does_not_promise_sms_when_the_tenant_api_key_is_invalid(): void
    {
        [$hospital] = $this->createContext(bookingPaymentMode: Hospital::BOOKING_PAYMENT_MODE_CASH);
        $hospital->forceFill(['reminder_enabled' => true])->save();
        config(['integrations.allow_global_fallback' => false]);
        HospitalIntegrationCredential::factory()->create([
            'provider' => HospitalIntegrationCredential::PROVIDER_SMS,
            'credentials' => [
                'provider' => 'africastalking',
                'username' => 'demo',
                'api_key' => 'invalid',
            ],
        ]);
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);
        $chat->handle(
            'state-invalid-sms-confirmation',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882.',
            'web',
        );

        $response = $chat->handle('state-invalid-sms-confirmation', 'yes', 'web');

        $this->assertStringContainsString('No SMS reminder is scheduled right now.', $response->message);
        $this->assertStringNotContainsString('An SMS reminder is scheduled', $response->message);
    }

    public function test_payment_pending_waits_and_reconciles_the_payment_callback(): void
    {
        $this->createContext(price: 1, mpesaEnabled: true);
        $this->configureMpesaFakes();
        $chat = app(BookingChatService::class);
        $chat->handle(
            'state-payment-pending',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );
        $chat->handle('state-payment-pending', 'yes', 'web');
        $paymentStarted = $chat->handle('state-payment-pending', 'Pay now', 'web');

        $waiting = $chat->handle('state-payment-pending', 'hello', 'web');
        $payment = MpesaPayment::query()
            ->where('appointment_request_id', $paymentStarted->appointmentId)
            ->firstOrFail();
        Queue::fake([SendPaymentNotification::class]);
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'test-access-token',
            ]),
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'CheckoutRequestID' => $payment->checkout_request_id,
                'ResultCode' => '0',
            ]),
        ]);
        $callbackPayment = app(MpesaService::class)->handleCallback([
            'Body' => [
                'stkCallback' => [
                    'MerchantRequestID' => $payment->merchant_request_id,
                    'CheckoutRequestID' => $payment->checkout_request_id,
                    'ResultCode' => 0,
                    'ResultDesc' => 'The service request is processed successfully.',
                    'CallbackMetadata' => [
                        'Item' => [
                            ['Name' => 'Amount', 'Value' => 1],
                            ['Name' => 'MpesaReceiptNumber', 'Value' => 'CHATTEST001'],
                            ['Name' => 'PhoneNumber', 'Value' => 254748249882],
                        ],
                    ],
                ],
            ],
        ]);
        $this->assertNotNull($callbackPayment);
        $this->assertSame('completed', $payment->fresh()->status);
        $this->assertSame('paid', $payment->appointment->fresh()->payment_status);
        $completed = $chat->handle('state-payment-pending', 'status', 'web');

        $this->assertStringContainsString('waiting for the M-Pesa payment callback', $waiting->message);
        $this->assertSame('COMPLETED', $completed->state);
        $this->assertStringContainsString('Payment received', $completed->message);
    }

    public function test_completed_booking_resets_to_idle_on_the_next_message(): void
    {
        $this->createContext(price: 0);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Hello.']]],
            ]),
        ]);
        $chat = app(BookingChatService::class);
        $chat->handle(
            'state-completed-reset',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );
        $completed = $chat->handle('state-completed-reset', 'yes', 'web');

        $this->assertSame('COMPLETED', $completed->state);
        $nextMessage = $chat->handle('state-completed-reset', 'hello', 'web');
        $this->assertSame('IDLE', $nextMessage->state);
    }

    public function test_reset_clears_the_persisted_booking_state(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('state-reset', 'Book Dental Cleaning', 'web');

        $chat->reset('state-reset', 'web');

        $this->assertSame('IDLE', $chat->getState('state-reset')['state']);
        $this->assertNull($chat->getState('state-reset')['service_id']);
    }

    public function test_full_sentence_booking_confirms_without_additional_questions(): void
    {
        [, , $doctors] = $this->createContext(doctorNames: ['Dr. Amina Njeri', 'Dr. Test Live']);

        $response = app(BookingChatService::class)->handle(
            'natural-full-sentence',
            'Book a dental cleaning with Dr. Amina tomorrow at 9am. My name is Test Patient, phone 254748249882, email patient@test.com',
            'web',
        );

        $this->assertSame('CONFIRMING', $response->state);
        $this->assertSame($doctors[0]->id, $response->collectedFields['doctor_id']);
        $this->assertStringContainsString('Reply YES to confirm', $response->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_partial_booking_message_asks_for_service_first(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle(
            'natural-partial',
            'I want to book an appointment',
            'web',
        );

        $this->assertStringContainsString('Which service do you need?', $response->message);
        $this->assertSame('COLLECTING', $response->state);
    }

    public function test_chat_matches_a_doctor_from_a_partial_name(): void
    {
        [, , $doctors] = $this->createContext(doctorNames: ['Dr. Amina Njeri', 'Dr. Brian Otieno']);

        $response = app(BookingChatService::class)->handle(
            'partial-doctor-name',
            'Book Dental Cleaning with Dr. Amina',
            'web',
        );

        $this->assertSame($doctors[0]->id, $response->collectedFields['doctor_id']);
    }

    public function test_chat_requests_missing_booking_fields_one_at_a_time(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);

        $service = $chat->handle('fields-one-at-a-time', 'I want to book an appointment', 'web');
        $date = $chat->handle('fields-one-at-a-time', 'Dental Cleaning', 'web');
        $name = $chat->handle('fields-one-at-a-time', 'tomorrow', 'web');
        $phone = $chat->handle('fields-one-at-a-time', 'Test Patient', 'web');
        $time = $chat->handle('fields-one-at-a-time', '254748249882', 'web');
        $confirmation = $chat->handle('fields-one-at-a-time', '9am', 'web');

        $this->assertStringContainsString('Which service do you need?', $service->message);
        $this->assertStringContainsString('What date', $date->message);
        $this->assertStringContainsString('available times', mb_strtolower($name->message));
        $this->assertSame(['09:00', '09:30'], array_column($name->quickReplies, 'value'));
        $this->assertStringContainsString('available times', mb_strtolower($time->message));
        $this->assertStringContainsString('mobile number', $phone->message);
        $this->assertSame('CONFIRMING', $confirmation->state);
        $this->assertStringNotContainsString('email', mb_strtolower($confirmation->message));
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_chat_greeting_uses_the_hospital_chatbot_name_without_ai(): void
    {
        [$hospital] = $this->createContext();
        $hospital->forceFill(['chatbot_name' => 'Pearlie'])->save();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle('configured-greeting', 'Hello!', 'web');

        $this->assertStringContainsString("I'm Pearlie", $response->message);
        $this->assertStringContainsString('Booking Chat Hospital', $response->message);
        $this->assertSame('IDLE', $response->state);
    }

    public function test_swahili_greeting_and_ambiguous_follow_up_keep_the_session_language(): void
    {
        $this->createContext();
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);

        $greeting = $chat->handle('swahili-language-session', 'Habari yako', 'web');
        $followUp = $chat->handle('swahili-language-session', 'yes', 'web');

        $this->assertStringContainsString('Habari!', $greeting->message);
        $this->assertSame('sw', $greeting->collectedFields['language']);
        $this->assertStringContainsString('Ungependa kuweka miadi ya huduma gani?', $followUp->message);
        $this->assertSame('COLLECTING', $followUp->state);
        $this->assertSame('sw', $followUp->collectedFields['language']);
        $this->assertSame('sw', $chat->getState('swahili-language-session')['language']);
    }

    public function test_swahili_help_services_location_and_thanks_intents_use_swahili_replies(): void
    {
        [$hospital] = $this->createContext();
        $hospital->forceFill(['address' => '12 Hospital Road'])->save();
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);

        $help = $chat->handle('swahili-help', 'Nisaidie', 'web');
        $services = $chat->handle('swahili-services', 'Mnatoa huduma gani', 'web');
        $location = $chat->handle('swahili-location', 'Mko wapi', 'web');
        $thanks = $chat->handle('swahili-thanks', 'Asante', 'web');

        $this->assertStringContainsString('Naweza kukusaidia', $help->message);
        $this->assertStringContainsString('Huduma zinazopatikana', $services->message);
        $this->assertStringContainsString('iko katika 12 Hospital Road', $location->message);
        $this->assertStringContainsString('Karibu!', $thanks->message);
        $this->assertSame('sw', $chat->getState('swahili-services')['language']);
    }

    public function test_swahili_booking_intent_uses_swahili_collection_prompts(): void
    {
        $this->createContext();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'swahili-booking-language',
            'Nataka kuweka miadi',
            'web',
        );

        $this->assertSame('COLLECTING', $response->state);
        $this->assertStringStartsWith('Sawa, naweza kukusaidia kupanga miadi', $response->message);
        $this->assertStringContainsString('Unahitaji huduma gani?', $response->message);
        $this->assertStringNotContainsString('Sikuweza kutambua huduma hiyo.', $response->message);
        $this->assertSame('sw', $response->collectedFields['language']);
    }

    public function test_swahili_chat_cancels_booking_and_releases_its_slot_when_mpesa_credentials_are_missing(): void
    {
        $this->createContext(mpesaEnabled: true);
        config(['integrations.allow_global_fallback' => false]);
        Http::preventStrayRequests();

        $chat = app(BookingChatService::class);
        $sessionId = 'swahili-missing-mpesa-credentials';
        $chat->handle($sessionId, 'Nataka kuweka miadi', 'web');
        $chat->handle($sessionId, 'Dental Cleaning', 'web');
        $chat->handle($sessionId, 'kesho', 'web');
        $chat->handle($sessionId, 'Test Patient', 'web');
        $chat->handle($sessionId, '0748249882', 'web');
        $chat->handle($sessionId, '9 asubuhi', 'web');
        $chat->handle($sessionId, 'ndiyo', 'web');
        $response = $chat->handle($sessionId, 'M-Pesa', 'web');
        $appointment = AppointmentRequest::withoutGlobalScopes()
            ->where('session_id', $sessionId)
            ->first();

        $this->assertSame('CANCELLED', $response->state);
        $this->assertStringContainsString('M-Pesa haijasanidiwa', $response->message);
        $this->assertNotNull($appointment);
        $this->assertSame(AppointmentRequest::STATUS_CANCELLED, $appointment->status);
        $this->assertDatabaseMissing('slot_holds', [
            'appointment_request_id' => $appointment->id,
        ]);
        $this->assertDatabaseMissing('mpesa_payments', [
            'appointment_request_id' => $appointment->id,
        ]);
        Http::assertNothingSent();
    }

    public function test_chat_keeps_general_knowledge_questions_in_hospital_scope(): void
    {
        $this->createContext();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'out-of-scope-question',
            'What is the capital of France?',
            'web',
        );

        $this->assertStringContainsString('services, appointments, and hospital information', $response->message);
        $this->assertStringNotContainsString('Paris', $response->message);
    }

    public function test_chat_help_keeps_an_in_progress_booking_intact(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $bookingPrompt = $chat->handle('help-preserves-booking', 'Book Dental Cleaning', 'web');
        Http::preventStrayRequests();

        $help = $chat->handle('help-preserves-booking', 'help', 'web');

        $this->assertStringContainsString('appointment bookings', $help->message);
        $this->assertSame('COLLECTING', $help->state);
        $this->assertSame($bookingPrompt->collectedFields['service_id'], $help->collectedFields['service_id']);
    }

    public function test_chat_start_over_clears_a_booking_in_progress(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('start-over-booking', 'Book Dental Cleaning', 'web');

        $response = $chat->handle('start-over-booking', 'start over', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertSame('booking_reset', $response->source);
        $this->assertNull($chat->getState('start-over-booking')['service_id']);
    }

    public function test_valid_chat_state_is_persisted_and_returned(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle(
            'valid-chat-state',
            'Book Dental Cleaning',
            'web',
        );

        $this->assertSame('COLLECTING', $response->state);
        $this->assertIsInt($response->collectedFields['service_id']);
        $this->assertDatabaseHas('conversations', [
            'session_id' => 'valid-chat-state',
            'chat_state->state' => 'COLLECTING',
        ]);
    }

    public function test_unknown_chat_state_keys_are_logged_and_reset(): void
    {
        $this->createContext();
        $this->storeChatState('unknown-state-key', [
            'state' => 'COLLECTING',
            'unknown_field' => 'unexpected',
        ]);
        Log::spy();

        $response = app(BookingChatService::class)->handle('unknown-state-key', 'reset', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertDatabaseHas('conversations', [
            'session_id' => 'unknown-state-key',
            'user_message' => 'reset',
            'chat_state->state' => 'IDLE',
        ]);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context = []): bool => (
                $message === 'Invalid booking chat state was reset.'
                && $context['channel'] === 'web'
                && isset($context['session_hash'])
                && $context['unknown_keys'] === ['unknown_field']
            ));
    }

    public function test_past_chat_state_dates_are_logged_and_reset(): void
    {
        $this->createContext();
        $this->storeChatState('past-chat-state-date', [
            'state' => 'COLLECTING',
            'date' => '2026-10-01',
        ]);
        Log::spy();

        $response = app(BookingChatService::class)->handle('past-chat-state-date', 'reset', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertDatabaseHas('conversations', [
            'session_id' => 'past-chat-state-date',
            'user_message' => 'reset',
            'chat_state->state' => 'IDLE',
        ]);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message): bool => $message === 'Invalid booking chat state was reset.');
    }

    public function test_non_integer_chat_state_service_ids_are_logged_and_reset(): void
    {
        $this->createContext();
        $this->storeChatState('invalid-chat-state-service-id', [
            'state' => 'COLLECTING',
            'service_id' => '1',
        ]);
        Log::spy();

        $response = app(BookingChatService::class)->handle('invalid-chat-state-service-id', 'reset', 'web');

        $this->assertSame('IDLE', $response->state);
        $this->assertDatabaseHas('conversations', [
            'session_id' => 'invalid-chat-state-service-id',
            'user_message' => 'reset',
            'chat_state->state' => 'IDLE',
        ]);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message): bool => $message === 'Invalid booking chat state was reset.');
    }

    public function test_thank_you_does_not_become_the_patient_name_during_booking(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('thanks-during-booking', 'Book Dental Cleaning', 'web');
        $chat->handle('thanks-during-booking', 'tomorrow at 9am', 'web');
        $chat->handle('thanks-during-booking', '254748249882', 'web');

        $response = $chat->handle('thanks-during-booking', 'Thank you', 'web');
        $state = $chat->getState('thanks-during-booking');

        $this->assertStringContainsString("You're welcome", $response->message);
        $this->assertSame('COLLECTING', $response->state);
        $this->assertNull($state['patient_name']);
        $this->assertSame('254748249882', $state['patient_phone']);
    }

    public function test_services_overview_uses_only_the_hospital_active_catalog(): void
    {
        [$hospital, $services] = $this->createContext(['Dental Cleaning', 'General Consultation']);
        $hospital->services()->create([
            'name' => 'Retired Service',
            'price' => 100,
            'duration_minutes' => 30,
            'category' => 'Other',
            'is_active' => false,
        ]);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'dynamic-services-overview',
            'What services do you offer?',
            'web',
        );

        $this->assertStringContainsString($services[0]->name, $response->message);
        $this->assertStringContainsString($services[1]->name, $response->message);
        $this->assertStringNotContainsString('Retired Service', $response->message);
        $this->assertSame('hospital_services', $response->source);
    }

    public function test_doctor_availability_question_uses_active_hospital_doctors(): void
    {
        [, , $doctors] = $this->createContext(doctorNames: ['Dr. Amina Njeri', 'Dr. Brian Otieno']);
        $doctors[0]->update(['specialization' => 'Dentist']);
        $doctors[1]->update(['specialization' => 'General Practitioner']);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'dynamic-doctor-question',
            'Do you have a dentist?',
            'web',
        );

        $this->assertStringContainsString('Dr. Amina Njeri', $response->message);
        $this->assertStringNotContainsString('Dr. Brian Otieno', $response->message);
        $this->assertSame('IDLE', $response->state);
        $this->assertSame('hospital_doctors', $response->source);
    }

    public function test_dentist_question_discloses_listed_general_doctors_without_claiming_they_are_dentists(): void
    {
        [$hospital, , $doctors] = $this->createContext(doctorNames: ['Dr. Pearl Consultant']);
        $doctors[0]->update(['specialization' => 'Consultation']);
        $otherHospital = Hospital::factory()->create(['name' => 'Demo Hospital']);
        app()->instance('currentHospital', $otherHospital);
        User::factory()->for($otherHospital, 'hospital')->create([
            'name' => 'Dr. Demo Dentist',
            'is_doctor' => true,
            'is_active' => true,
            'role' => 'doctor',
            'specialization' => 'Dentist',
        ]);
        app()->instance('currentHospital', $hospital);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'dentist-question-with-general-provider',
            'Do you have a dentist?',
            'web',
        );

        $this->assertStringContainsString('Dr. Pearl Consultant', $response->message);
        $this->assertStringContainsString('Consultation', $response->message);
        $this->assertStringNotContainsString('Dr. Demo Dentist', $response->message);
        $this->assertStringNotContainsString('doctor in that specialty listed', mb_strtolower($response->message));
        $this->assertSame('hospital_doctors', $response->source);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_unqualified_tomorrow_availability_question_returns_only_tenant_doctors_with_open_slots(): void
    {
        [$hospital, , $doctors] = $this->createContext(doctorNames: ['Dr. Pearl Available']);
        $otherHospital = Hospital::factory()->create(['name' => 'Demo Hospital']);
        app()->instance('currentHospital', $otherHospital);
        $demoDoctor = User::factory()->for($otherHospital, 'hospital')->create([
            'name' => 'Dr. Demo Available',
            'is_doctor' => true,
            'is_active' => true,
            'role' => 'doctor',
        ]);
        DoctorAvailability::query()->create([
            'doctor_id' => $demoDoctor->id,
            'day_of_week' => CarbonImmutable::tomorrow()->dayOfWeek,
            'start_time' => '09:00',
            'end_time' => '10:00',
            'slot_duration_minutes' => 30,
            'max_patients_per_slot' => 1,
            'is_active' => true,
        ]);
        app()->instance('currentHospital', $hospital);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'doctor-availability-tomorrow-question',
            'who is available tomorrow',
            'web',
        );

        $this->assertStringContainsString('Dr. Pearl Available', $response->message);
        $this->assertStringContainsString('09:00', $response->message);
        $this->assertStringNotContainsString('Dr. Demo Available', $response->message);
        $this->assertSame('hospital_doctor_availability', $response->source);
        $this->assertDatabaseCount('escalations', 0);
    }

    public function test_swahili_dental_doctor_question_only_returns_dental_specialists(): void
    {
        [, , $doctors] = $this->createContext(doctorNames: ['Dr. Amina Njeri', 'Dr. Brian Otieno']);
        $doctors[0]->update(['specialization' => 'Dentist']);
        $doctors[1]->update(['specialization' => 'General Practitioner']);
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'dynamic-swahili-dentist-question',
            'Mna daktari wa meno?',
            'web',
        );

        $this->assertStringContainsString('Dr. Amina Njeri', $response->message);
        $this->assertStringNotContainsString('Dr. Brian Otieno', $response->message);
        $this->assertSame('IDLE', $response->state);
        $this->assertSame('hospital_doctors', $response->source);
    }

    public function test_hospital_location_answer_uses_current_hospital_settings(): void
    {
        [$hospital] = $this->createContext();
        $hospital->forceFill(['address' => 'Updated clinic address, Nyahururu'])->save();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'dynamic-hospital-location',
            'Where is the hospital located?',
            'web',
        );

        $this->assertStringContainsString('Updated clinic address, Nyahururu', $response->message);
        $this->assertSame('hospital_information', $response->source);
    }

    public function test_hospital_hours_answer_uses_current_hospital_settings(): void
    {
        [$hospital] = $this->createContext();
        $hospital->forceFill([
            'business_hours' => [
                'monday' => ['open' => '07:30', 'close' => '17:30', 'closed' => false],
                'sunday' => ['open' => '09:00', 'close' => '12:00', 'closed' => true],
            ],
            'hours_emergency' => '24/7',
        ])->save();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'dynamic-hospital-hours',
            'What are your opening hours?',
            'web',
        );

        $this->assertStringContainsString('Monday: 07:30-17:30', $response->message);
        $this->assertStringContainsString('Sunday: closed', $response->message);
        $this->assertStringContainsString('24/7', $response->message);
    }

    public function test_hospital_contact_answer_uses_current_phone_and_email(): void
    {
        [$hospital] = $this->createContext();
        $hospital->forceFill([
            'phone' => '0700123456',
            'email' => 'updated@example.test',
        ])->save();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'dynamic-hospital-contact',
            'How can I contact the hospital?',
            'web',
        );

        $this->assertStringContainsString('0700123456', $response->message);
        $this->assertStringContainsString('updated@example.test', $response->message);
    }

    public function test_status_question_without_an_appointment_gives_a_local_answer(): void
    {
        $this->createContext();
        Http::preventStrayRequests();

        $response = app(BookingChatService::class)->handle(
            'missing-appointment-status',
            'What is my booking status?',
            'web',
        );

        $this->assertStringContainsString('could not find an appointment request', $response->message);
        $this->assertSame('appointment_status', $response->source);
    }

    public function test_chat_omits_the_price_when_mpesa_is_disabled(): void
    {
        $this->createContext(price: 1500);
        $chat = app(BookingChatService::class);
        Http::preventStrayRequests();

        $priceQuestion = $chat->handle('chat-price-visibility', 'How much does the service cost?', 'web');
        $confirmation = $chat->handle(
            'chat-price-visibility',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882, email patient@test.com.',
            'web',
        );

        $this->assertStringContainsString('contact Booking Chat Hospital', $priceQuestion->message);
        $this->assertStringNotContainsString('KSh', $priceQuestion->message);
        $this->assertSame('CONFIRMING', $confirmation->state);
        $this->assertStringNotContainsString('KSh', $confirmation->message);
        $this->assertDatabaseCount('appointment_requests', 0);
    }

    public function test_tenant_chat_does_not_show_service_selector_or_prices(): void
    {
        [$hospital] = $this->createContext(price: 1500);

        $this->withoutVite()
            ->get('/h/'.$hospital->slug.'/chat')
            ->assertDontSee('Choose a service')
            ->assertDontSee('data-price="1500.00"', false)
            ->assertDontSee('Dental Cleaning — KSh 1,500.00 (30 min)', false);
    }

    public function test_multi_message_booking_collects_fields_in_order(): void
    {
        $this->createContext(doctorNames: ['Dr. Amina Njeri', 'Dr. Test Live']);
        $chat = app(BookingChatService::class);
        $doctorPrompt = $chat->handle('natural-multi', 'Book Dental Cleaning', 'web');
        $datePrompt = $chat->handle('natural-multi', 'Dr. Amina Njeri', 'web');
        $timePrompt = $chat->handle('natural-multi', 'tomorrow', 'web');
        $namePrompt = $chat->handle('natural-multi', '09:00', 'web');
        $phonePrompt = $chat->handle('natural-multi', 'E2E Test Patient', 'web');
        $confirmation = $chat->handle('natural-multi', '254748249882', 'web');

        $this->assertStringContainsString('Which doctor', $doctorPrompt->message);
        $this->assertStringContainsString('What date would you prefer', $datePrompt->message);
        $this->assertStringContainsString('available times', mb_strtolower($timePrompt->message));
        $this->assertSame(['09:00', '09:30'], array_column($timePrompt->quickReplies, 'value'));
        $this->assertStringContainsString('full name', mb_strtolower($namePrompt->message));
        $this->assertStringContainsString('mobile number', mb_strtolower($phonePrompt->message));
        $this->assertSame('E2E Test Patient', $phonePrompt->collectedFields['patient_name']);
        $this->assertSame('CONFIRMING', $confirmation->state);
    }

    public function test_typo_tolerant_service_matching_finds_dental_cleaning(): void
    {
        [$hospital, $services] = $this->createContext();

        app(BookingChatService::class)->handle('natural-typo', 'Book dantel cleening', 'web');

        $this->assertSame($services[0]->id, $this->state('natural-typo')['service_id']);
    }

    public function test_confirmation_summary_omits_optional_email(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle(
            'natural-missing-email',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882',
            'web',
        );

        $this->assertSame('CONFIRMING', $response->state);
        $this->assertStringContainsString('phone 254748249882', $response->message);
        $this->assertStringNotContainsString('email', mb_strtolower($response->message));
        $this->assertStringNotContainsString('KSh', $response->message);
    }

    public function test_chat_does_not_require_email_for_booking(): void
    {
        $this->createContext(price: 0);
        $chat = app(BookingChatService::class);
        $summary = $chat->handle(
            'booking-without-email',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882',
            'web',
        );

        $response = $chat->handle('booking-without-email', 'yes', 'web');
        $appointment = AppointmentRequest::query()->findOrFail($response->appointmentId);

        $this->assertSame('CONFIRMING', $summary->state);
        $this->assertStringContainsString('Dental Cleaning', $summary->message);
        $this->assertStringContainsString('Dr. Amina Njeri', $summary->message);
        $this->assertStringContainsString('phone 254748249882', $summary->message);
        $this->assertStringNotContainsString('email', mb_strtolower($summary->message));
        $this->assertStringNotContainsString('KSh', $summary->message);
        $this->assertSame('COMPLETED', $response->state);
        $this->assertSame(null, $appointment->email);
    }

    public function test_chat_never_asks_for_email(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle(
            'booking-asks-for-phone-not-email',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient',
            'web',
        );

        $this->assertStringContainsString('mobile number', $response->message);
        $this->assertStringNotContainsString('email', mb_strtolower($response->message));
        $this->assertSame('COLLECTING', $response->state);
    }

    public function test_chat_captures_email_when_provided(): void
    {
        $this->createContext(price: 0);
        $chat = app(BookingChatService::class);
        $summary = $chat->handle(
            'booking-with-email',
            'Book Dental Cleaning with Dr. Amina Njeri tomorrow at 9am. My name is Test Patient, phone 254748249882. My email is patient@test.com.',
            'web',
        );

        $response = $chat->handle('booking-with-email', 'yes', 'web');
        $appointment = AppointmentRequest::query()->findOrFail($response->appointmentId);

        $this->assertSame('CONFIRMING', $summary->state);
        $this->assertSame('patient@test.com', $summary->collectedFields['patient_email']);
        $this->assertStringNotContainsString('patient@test.com', $summary->message);
        $this->assertSame('COMPLETED', $response->state);
        $this->assertSame('patient@test.com', $appointment->email);
    }

    public function test_web_channel_booking_flow_uses_persisted_state(): void
    {
        $this->createContext();

        $response = app(BookingChatService::class)->handle('channel-web', 'Book Dental Cleaning', 'web');

        $this->assertSame('COLLECTING', $response->state);
        $this->assertSame('web', Conversation::query()->where('session_id', 'channel-web')->latest('id')->value('channel'));
    }

    public function test_whatsapp_channel_uses_the_same_booking_state_machine(): void
    {
        [$hospital] = $this->createContext();

        $response = app(BookingChatService::class)->handle('254748249882', 'Book Dental Cleaning', 'whatsapp');

        $this->assertSame('COLLECTING', $response->state);
        $this->assertSame(
            '254748249882',
            $this->state('254748249882', 'whatsapp')['patient_phone'],
        );
        $this->assertSame(
            'COLLECTING',
            Conversation::query()
                ->where('session_id', 'whatsapp:254748249882')
                ->latest('id')
                ->firstOrFail()
                ->chat_state['state'],
        );
        $this->assertDatabaseHas('conversations', [
            'session_id' => 'whatsapp:254748249882',
            'channel' => 'whatsapp',
        ]);
    }

    public function test_booking_state_persists_across_service_instances(): void
    {
        $this->createContext();
        app(BookingChatService::class)->handle('persistence-instance', 'Book Dental Cleaning', 'web');

        $state = app(BookingChatService::class)->getState('persistence-instance');

        $this->assertSame('COLLECTING', $state['state']);
        $this->assertNotNull($state['service_id']);
    }

    public function test_booking_state_is_isolated_between_sessions(): void
    {
        $this->createContext();
        $chat = app(BookingChatService::class);
        $chat->handle('persistence-first', 'Book Dental Cleaning', 'web');

        $this->assertSame('COLLECTING', $chat->getState('persistence-first')['state']);
        $this->assertSame('IDLE', $chat->getState('persistence-second')['state']);
    }

    public function test_concurrent_messages_wait_for_the_same_session_lock(): void
    {
        [$hospital] = $this->createContext();
        $this->travelBack();
        $sessionId = 'concurrent-booking-session';
        $lockKey = 'booking-chat-state:'.hash('sha256', implode(':', [
            $hospital->id,
            'web',
            $sessionId,
        ]));
        $lock = Cache::lock($lockKey, 120);
        $this->assertTrue($lock->get());
        $this->assertFalse(Cache::lock($lockKey, 120)->get());

        try {
            $exception = null;

            try {
                app(BookingChatService::class)->handle($sessionId, 'Book Dental Cleaning', 'web');
            } catch (LockTimeoutException $lockTimeoutException) {
                $exception = $lockTimeoutException;
            }

            $this->assertInstanceOf(LockTimeoutException::class, $exception);
            $this->assertDatabaseMissing('conversations', ['session_id' => $sessionId]);
        } finally {
            $lock->release();
        }

        $response = app(BookingChatService::class)->handle($sessionId, 'Book Dental Cleaning', 'web');

        $this->assertSame('COLLECTING', $response->state);
        $this->assertNotNull($response->collectedFields['service_id']);
    }

    private function createWhatsAppReminder(Hospital $hospital, string $phone): AppointmentRequest
    {
        $appointment = AppointmentRequest::factory()->create([
            'hospital_id' => $hospital->id,
            'session_id' => 'admin-created-reminder-appointment',
            'phone' => '0712 345 678',
            'preferred_date' => today()->addDays(3),
            'slot_start_time' => '10:00:00',
            'status' => AppointmentRequest::STATUS_CONFIRMED,
        ]);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'is_admin' => true,
            'role' => 'hospital_admin',
        ]);
        $announcement = Announcement::query()->create([
            'hospital_id' => $hospital->id,
            'sent_by_user_id' => $admin->id,
            'reminder_appointment_id' => $appointment->id,
            'type' => 'reminder',
            'message' => 'Your appointment is coming up. Reply 1 to confirm, 2 to reschedule.',
            'audience_filter' => ['appointment_date' => $appointment->preferred_date->toDateString()],
            'channel' => 'whatsapp',
            'sent_at' => now(),
            'status' => 'sent',
        ]);
        AnnouncementRecipient::query()->create([
            'announcement_id' => $announcement->id,
            'appointment_request_id' => $appointment->id,
            'recipient_name' => $appointment->name,
            'recipient_phone' => $phone,
            'rendered_message' => $announcement->message,
            'sent_at' => now(),
            'delivery_status' => 'sent',
        ]);

        return $appointment;
    }

    /**
     * @param  array<int, string>  $serviceNames
     * @param  array<int, string>  $doctorNames
     * @return array{0: Hospital, 1: array<int, Service>, 2: array<int, User>}
     */
    private function createContext(
        array $serviceNames = ['Dental Cleaning'],
        array $doctorNames = ['Dr. Amina Njeri'],
        float $price = 1,
        bool $mpesaEnabled = false,
        string $bookingPaymentMode = Hospital::BOOKING_PAYMENT_MODE_MPESA,
    ): array {
        $this->travelTo(CarbonImmutable::parse('2026-10-02 08:00:00'));
        $hospital = Hospital::query()->create([
            'name' => 'Booking Chat Hospital',
            'slug' => 'booking-chat-'.fake()->unique()->slug(2),
            'subscription_plan' => $mpesaEnabled ? 'enterprise' : 'professional',
            'subscription_status' => 'active',
            'is_active' => true,
            'deposit_amount' => 500,
            'slot_duration_minutes' => 30,
            'no_show_grace_minutes' => 30,
            'default_language' => 'en',
            'supported_languages' => ['en', 'sw'],
            'booking_payment_mode' => $bookingPaymentMode,
        ]);
        app()->instance('currentHospital', $hospital);

        $services = [];
        foreach ($serviceNames as $serviceName) {
            $services[] = $hospital->services()->create([
                'name' => $serviceName,
                'price' => $price,
                'duration_minutes' => 30,
                'category' => 'Dental',
                'is_active' => true,
            ]);
        }

        $doctors = [];
        foreach ($doctorNames as $doctorName) {
            $doctor = User::factory()->create([
                'hospital_id' => $hospital->id,
                'name' => $doctorName,
                'is_doctor' => true,
                'role' => 'doctor',
                'is_active' => true,
            ]);
            foreach (range(0, 6) as $dayOfWeek) {
                DoctorAvailability::query()->create([
                    'doctor_id' => $doctor->id,
                    'day_of_week' => $dayOfWeek,
                    'start_time' => '09:00',
                    'end_time' => '10:00',
                    'slot_duration_minutes' => 30,
                    'max_patients_per_slot' => 1,
                    'is_active' => true,
                ]);
            }
            $doctors[] = $doctor;
        }

        return [$hospital, $services, $doctors];
    }

    /**
     * @return array{Hospital, array<int, Service>, User, BookingChatService, string, ChatResponse, ChatResponse, ChatResponse, ChatResponse}
     */
    private function advanceToSwahiliBookingTimeStep(): array
    {
        [$hospital, $services, $doctors] = $this->createContext();
        Http::preventStrayRequests();
        $chat = app(BookingChatService::class);
        $sessionId = 'swahili-booking-natural-time';

        $chat->handle($sessionId, 'Nataka kuweka miadi', 'web');
        $datePrompt = $chat->handle($sessionId, 'Dental Cleaning', 'web');
        $namePrompt = $chat->handle($sessionId, 'kesho', 'web');
        $phonePrompt = $chat->handle($sessionId, 'Jina langu ni Juma', 'web');
        $timePrompt = $chat->handle($sessionId, '0712345678', 'web');

        return [
            $hospital,
            $services,
            $doctors[0],
            $chat,
            $sessionId,
            $datePrompt,
            $namePrompt,
            $phonePrompt,
            $timePrompt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $channelId, string $channel = 'web'): array
    {
        return app(BookingChatService::class)->getState($channelId, $channel);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function storeChatState(string $sessionId, array $state): void
    {
        Conversation::query()->create([
            'session_id' => $sessionId,
            'user_message' => 'stored state',
            'ai_response' => 'stored response',
            'confidence_score' => 1,
            'channel' => 'web',
            'escalated' => false,
            'chat_state' => $state,
            'chat_state_updated_at' => now(),
        ]);
    }

    private function configureMpesaFakes(): void
    {
        config([
            'mpesa.environment' => 'sandbox',
            'mpesa.consumer_key' => 'test-consumer',
            'mpesa.consumer_secret' => 'test-secret',
            'mpesa.passkey' => 'test-passkey',
            'mpesa.shortcode' => '174379',
            'mpesa.callback_url' => 'https://example.test/api/mpesa/callback',
            'mpesa.timeout' => 5,
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response([
                'access_token' => 'test-access-token',
            ]),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
                'ResponseCode' => '0',
                'ResponseDescription' => 'Success.',
                'MerchantRequestID' => 'merchant-booking-chat',
                'CheckoutRequestID' => 'checkout-booking-chat',
            ]),
        ]);
    }
}
