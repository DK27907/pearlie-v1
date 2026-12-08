<?php

use App\Http\Controllers\Admin\AnnouncementController;
use App\Http\Controllers\Admin\AppointmentLifecycleController as AdminAppointmentLifecycleController;
use App\Http\Controllers\Admin\BillingController;
use App\Http\Controllers\Admin\DoctorController;
use App\Http\Controllers\Admin\ReceiptSettingsController;
use App\Http\Controllers\Admin\ServiceController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WalkInBookingController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\DoctorSetupController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\Doctor;
use App\Http\Controllers\Doctor\AppointmentLifecycleController as DoctorAppointmentLifecycleController;
use App\Http\Controllers\Doctor\EscalationController as DoctorEscalationController;
use App\Http\Controllers\HospitalInvitationController;
use App\Http\Controllers\HospitalOnboardingController;
use App\Http\Controllers\IntakeFormController;
use App\Http\Controllers\InvoicePaymentController;
use App\Http\Controllers\MarketingDemoController;
use App\Http\Controllers\MarketingHomeController;
use App\Http\Controllers\Patient\AppointmentCancelController;
use App\Http\Controllers\Patient\AppointmentController as PatientAppointmentController;
use App\Http\Controllers\Patient\AppointmentRescheduleController;
use App\Http\Controllers\PatientPortalController;
use App\Http\Controllers\PaymentStatusController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\SuperAdmin\DashboardController as SuperAdminDashboardController;
use App\Http\Controllers\SuperAdmin\HospitalController as SuperAdminHospitalController;
use App\Http\Controllers\SuperAdmin\InvoiceController as SuperAdminInvoiceController;
use App\Http\Controllers\SuperAdmin\UserController as SuperAdminUserController;
use App\Http\Controllers\TenantHomeController;
use App\Http\Middleware\ResolveHospital;
use Illuminate\Support\Facades\Route;

Route::view('/privacy', 'legal.privacy')->name('legal.privacy');
Route::view('/terms', 'legal.terms')->name('legal.terms');
Route::view('/data-deletion', 'legal.data-deletion')->name('legal.data-deletion');

Route::get('/', [MarketingHomeController::class, 'index'])->name('home');
Route::post('/demo-requests', [MarketingDemoController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('marketing.demo.store');

Route::get('/pearlie', [ChatController::class, 'index'])->name('pearlie.index');
Route::post('/pearlie/chat', [ChatController::class, 'chat'])
    ->middleware('throttle:tenant-chat')
    ->name('pearlie.chat');
Route::get('/h/{slug}', [TenantHomeController::class, 'index'])->name('tenant.home');
Route::prefix('h/{hospital:slug}')->name('tenant.')->group(function (): void {
    Route::middleware('guest')->group(function (): void {
        Route::get('/login', [AuthenticatedSessionController::class, 'createTenant'])->name('login');
        Route::post('/login', [AuthenticatedSessionController::class, 'storeForTenant'])
            ->middleware('throttle:6,1')
            ->name('login.store');
        Route::get('/password/forgot', [PasswordResetLinkController::class, 'create'])->name('password.request');
        Route::post('/password/email', [PasswordResetLinkController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('password.email');
    });

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth')
        ->name('logout');
});
Route::get('/h/{slug}/chat', [ChatController::class, 'index'])->name('tenant.chat.page');
Route::post('/h/{slug}/chat', [ChatController::class, 'chat'])
    ->middleware('throttle:tenant-chat')
    ->name('tenant.chat.post');
Route::get('/h/{slug}/chat/messages', [ChatController::class, 'messages'])
    ->middleware('throttle:tenant-chat-poll')
    ->name('tenant.chat.messages');
Route::post('/h/{slug}/chat/reset', [ChatController::class, 'reset'])
    ->middleware('throttle:tenant-chat-reset')
    ->name('tenant.chat.reset');
Route::get('/chat/{slug}', [ChatController::class, 'index'])->name('tenant.chat.legacy-page');
Route::post('/chat/{slug}', [ChatController::class, 'chat'])
    ->middleware('throttle:tenant-chat')
    ->name('tenant.chat.short');
Route::get('/hospital/{slug}/invitation/{token}', [HospitalInvitationController::class, 'show'])
    ->middleware('signed')
    ->name('hospital.invitation.setup');
Route::post('/hospital/{slug}/invitation/{token}', [HospitalInvitationController::class, 'store'])
    ->middleware(['signed', 'throttle:6,1'])
    ->name('hospital.invitation.store');
Route::get('/receipts/{receipt}', [ReceiptController::class, 'download'])
    ->whereNumber('receipt')
    ->middleware('signed')
    ->name('receipts.download');
Route::get('/receipts/{receipt}/print', [ReceiptController::class, 'print'])
    ->whereNumber('receipt')
    ->middleware('signed')
    ->name('receipts.print');

Route::get('/billing/invoices/{invoice}/payment', [InvoicePaymentController::class, 'show'])
    ->whereNumber('invoice')
    ->middleware('signed')
    ->name('billing.invoices.payment');

Route::get('/p/{appointment}', [PatientPortalController::class, 'show'])
    ->whereNumber('appointment')
    ->middleware('signed')
    ->name('patient-portal.show');
Route::get('/p/{appointment}/reschedule', [
    PatientPortalController::class,
    'rescheduleForm',
])->whereNumber('appointment')
    ->middleware('signed')
    ->name('patient-portal.reschedule.form');
Route::post('/p/{appointment}/reschedule', [PatientPortalController::class, 'reschedule'])
    ->whereNumber('appointment')
    ->middleware('signed')
    ->name('patient-portal.reschedule');
Route::post('/p/{appointment}/cancel', [PatientPortalController::class, 'cancel'])
    ->whereNumber('appointment')
    ->middleware('signed')
    ->name('patient-portal.cancel');
Route::get('/p/{appointment}/calendar', [PatientPortalController::class, 'calendar'])
    ->whereNumber('appointment')
    ->middleware('signed')
    ->name('patient-portal.calendar');
Route::get('/p/{appointment}/feedback', [PatientPortalController::class, 'feedback'])
    ->whereNumber('appointment')
    ->middleware(['signed', 'throttle:30,1'])
    ->name('patient-portal.feedback');
Route::post('/p/{appointment}/feedback', [PatientPortalController::class, 'submitFeedback'])
    ->whereNumber('appointment')
    ->middleware(['signed', 'throttle:10,1'])
    ->name('patient-portal.feedback.submit');
Route::get('/intake/thank-you/{appointment}', [IntakeFormController::class, 'thankYou'])
    ->whereNumber('appointment')
    ->name('intake.thank-you');
Route::get('/intake/{token}', [IntakeFormController::class, 'show'])
    ->where('token', '[1-9][0-9]*-[A-Za-z0-9]{48}')
    ->middleware('throttle:30,1')
    ->name('intake.show');
Route::post('/intake/{token}', [IntakeFormController::class, 'submit'])
    ->where('token', '[1-9][0-9]*-[A-Za-z0-9]{48}')
    ->middleware('throttle:10,1')
    ->name('intake.submit');

Route::middleware('guest')->group(function (): void {
    Route::get('/doctor/setup/{token}', [DoctorSetupController::class, 'show'])
        ->middleware('signed')
        ->name('doctor.setup');
    Route::post('/doctor/setup/{token}', [DoctorSetupController::class, 'store'])
        ->middleware(['signed', 'throttle:6,1'])
        ->name('doctor.setup.store');
});

Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth', 'verified', 'patient'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::get('/settings/profile', [ProfileController::class, 'edit'])->name('settings.profile');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'verified', 'patient'])->group(function (): void {
    Route::get('/appointments', [PatientAppointmentController::class, 'index'])->name('appointments.index');
    Route::get('/appointments/{appointment}', [PatientAppointmentController::class, 'show'])->name('appointments.show');
    Route::post('/appointments/{id}/cancel', [AppointmentCancelController::class, 'store'])
        ->whereNumber('id')
        ->name('appointments.cancel');
    Route::get('/appointments/{id}/reschedule', [AppointmentRescheduleController::class, 'create'])
        ->whereNumber('id')
        ->name('appointments.reschedule.create');
    Route::post('/appointments/{id}/reschedule', [AppointmentRescheduleController::class, 'store'])
        ->whereNumber('id')
        ->name('appointments.reschedule.store');
});

Route::middleware(['auth', 'doctor', 'feature:doctors', 'password.changed'])
    ->prefix('doctor')
    ->name('doctor.')
    ->group(function () {
        Route::get('/dashboard', [Doctor\DashboardController::class, 'index'])->name('dashboard');
        Route::get('/profile', [ProfileController::class, 'edit'])->name('profile');
        Route::get('/appointments', [Doctor\DashboardController::class, 'appointments'])->name('appointments');
        Route::get('/patients', [Doctor\PatientController::class, 'index'])->name('patients.index');
        Route::get('/appointments/{id}', [Doctor\DashboardController::class, 'appointmentDetails'])->name('appointments.show');
        Route::post('/appointments/{id}/confirm', [Doctor\DashboardController::class, 'confirmAppointment'])->name('appointments.confirm');
        Route::post('/appointments/{id}/complete', [Doctor\DashboardController::class, 'completeAppointment'])->name('appointments.complete');
        Route::post('/appointments/{id}/no-show', [Doctor\DashboardController::class, 'markNoShow'])->name('appointments.no-show');
        Route::post('/appointments/{id}/cancel', [DoctorAppointmentLifecycleController::class, 'cancel'])->whereNumber('id')->name('appointments.cancel');
        Route::post('/appointments/{id}/reschedule', [DoctorAppointmentLifecycleController::class, 'reschedule'])->whereNumber('id')->name('appointments.reschedule');
        Route::get('/availability', [Doctor\DashboardController::class, 'availability'])->name('availability');
        Route::post('/availability', [Doctor\DashboardController::class, 'updateAvailability'])->name('availability.update');
        Route::post('/unavailable', [Doctor\DashboardController::class, 'markUnavailable'])->name('unavailable.store');
        Route::delete('/unavailable/{id}', [Doctor\DashboardController::class, 'removeUnavailable'])->name('unavailable.destroy');
        Route::get('/escalations', [DoctorEscalationController::class, 'index'])->middleware('feature:escalation')->name('escalations.index');
        Route::get('/escalations/{id}', [DoctorEscalationController::class, 'show'])->middleware('feature:escalation')->name('escalations.show');
        Route::post('/escalations/{id}/claim', [DoctorEscalationController::class, 'claim'])->middleware('feature:escalation')->name('escalations.claim');
        Route::post('/escalations/{id}/resolve', [DoctorEscalationController::class, 'resolve'])->middleware('feature:escalation')->name('escalations.resolve');
        Route::post('/escalations/{id}/reply', [DoctorEscalationController::class, 'reply'])->middleware('feature:escalation')->name('escalations.reply');
    });

Route::middleware(['auth', 'hospital.admin', 'password.changed'])
    ->prefix('hospital')
    ->name('hospital.')
    ->group(function (): void {
        Route::get('/onboarding', [HospitalOnboardingController::class, 'show'])->name('onboarding');
        Route::put('/onboarding', [HospitalOnboardingController::class, 'update'])->name('onboarding.update');
    });

Route::get('/api/payments/{paymentId}/status', [PaymentStatusController::class, 'show'])
    ->whereNumber('paymentId')
    ->middleware(['auth', 'hospital.admin', 'throttle:30,1', 'feature:mpesa'])
    ->name('payments.status');

Route::middleware(['auth', 'superadmin', 'password.changed'])
    ->prefix('superadmin')
    ->name('superadmin.')
    ->group(function (): void {
        Route::get('/', fn () => redirect()->route('superadmin.dashboard'))->name('home');
        Route::get('/dashboard', [SuperAdminDashboardController::class, 'index'])->name('dashboard');
        Route::resource('hospitals', SuperAdminHospitalController::class);
        Route::post('hospitals/{hospital}/invoices', [SuperAdminInvoiceController::class, 'store'])
            ->name('hospitals.invoices.store');
        Route::patch('invoices/{invoice}/status', [SuperAdminInvoiceController::class, 'updateStatus'])
            ->whereNumber('invoice')
            ->name('invoices.status.update');
        Route::get('/users', [SuperAdminUserController::class, 'index'])->name('users.index');
        Route::get('/users/{user}/edit', [SuperAdminUserController::class, 'edit'])->whereNumber('user')->name('users.edit');
        Route::put('/users/{user}', [SuperAdminUserController::class, 'update'])->whereNumber('user')->name('users.update');
        Route::patch('/users/{user}/activation', [SuperAdminUserController::class, 'updateActivation'])
            ->whereNumber('user')
            ->name('users.activation');
        Route::post('hospitals/{hospital}/suspend', [SuperAdminHospitalController::class, 'suspend'])
            ->name('hospitals.suspend');
        Route::post('hospitals/{hospital}/activate', [SuperAdminHospitalController::class, 'activate'])
            ->name('hospitals.activate');
        Route::post('hospitals/{hospital}/invite-admin', [SuperAdminHospitalController::class, 'inviteAdmin'])
            ->name('hospitals.invite-admin');
        Route::post('hospitals/{hospital}/impersonate', [SuperAdminHospitalController::class, 'impersonate'])
            ->name('hospitals.impersonate');
        Route::post('stop-impersonating', [SuperAdminHospitalController::class, 'stopImpersonating'])
            ->name('stop-impersonating');
    });

require __DIR__.'/auth.php';

use App\Http\Controllers\Admin\AppointmentController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\BroadcastController;
use App\Http\Controllers\Admin\ConversationController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\EscalationController;
use App\Http\Controllers\Admin\IntegrationController;
use App\Http\Controllers\Admin\InviteController;
use App\Http\Controllers\Admin\KnowledgeBaseController;
use App\Http\Controllers\Admin\NotificationLogController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\PermissionController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\MpesaCallbackController;
use App\Http\Controllers\WhatsAppWebhookController;

// Provider callbacks are also available without the /api prefix for deployments
// that expose web routes directly to external providers.
Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
    ->middleware('throttle:60,1')
    ->withoutMiddleware(ResolveHospital::class);
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])
    ->middleware('throttle:60,1')
    ->withoutMiddleware(ResolveHospital::class);
Route::post('/mpesa/callback', [MpesaCallbackController::class, 'handleConfirmation'])
    ->middleware(['safaricom.ip', 'throttle:120,1'])
    ->withoutMiddleware(ResolveHospital::class)
    ->name('mpesa.callback.legacy');

// Admin routes - protected by auth and is_admin middleware
Route::middleware(['auth', 'hospital.admin', 'password.changed'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
        Route::get('/billing/invoices/{invoice}/print', [BillingController::class, 'print'])
            ->whereNumber('invoice')
            ->name('billing.invoices.print');
        Route::get('/integrations', [IntegrationController::class, 'index'])->name('integrations.index');
        Route::post('/integrations/tokens', [IntegrationController::class, 'storeToken'])->name('integrations.tokens.store');
        Route::delete('/integrations/tokens/{tokenId}', [IntegrationController::class, 'destroyToken'])
            ->whereNumber('tokenId')
            ->name('integrations.tokens.destroy');
        Route::post('/integrations/webhooks', [IntegrationController::class, 'storeWebhook'])->name('integrations.webhooks.store');
        Route::delete('/integrations/webhooks/{subscriptionId}', [IntegrationController::class, 'destroyWebhook'])
            ->whereNumber('subscriptionId')
            ->name('integrations.webhooks.destroy');
        Route::get('/audit', [AuditController::class, 'index'])->name('audit.index');
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->whereNumber('user')->name('users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->whereNumber('user')->name('users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->whereNumber('user')->name('users.destroy');
        Route::resource('doctors', DoctorController::class)->except('show')->middleware('feature:doctors');
        Route::post('doctors/{doctor}/invite', [DoctorController::class, 'invite'])
            ->name('doctors.invite');
        Route::get('knowledge-services', [KnowledgeBaseController::class, 'services'])->name('knowledge-services.index');
        Route::get('knowledge-services/create', [KnowledgeBaseController::class, 'serviceCreate'])->name('knowledge-services.create');
        Route::post('knowledge-services', [KnowledgeBaseController::class, 'serviceStore'])->name('knowledge-services.store');
        Route::get('knowledge-services/{knowledgeBase}/edit', [KnowledgeBaseController::class, 'serviceEdit'])->name('knowledge-services.edit');
        Route::put('knowledge-services/{knowledgeBase}', [KnowledgeBaseController::class, 'serviceUpdate'])->name('knowledge-services.update');
        Route::patch('knowledge-services/{knowledgeBase}', [KnowledgeBaseController::class, 'serviceUpdate']);
        Route::delete('knowledge-services/{knowledgeBase}', [KnowledgeBaseController::class, 'serviceDestroy'])->name('knowledge-services.destroy');
        Route::patch('services/{service}/toggle-active', [ServiceController::class, 'toggleActive'])->name('services.toggle-active');
        Route::post('services/mark-reviewed', [ServiceController::class, 'markReviewed'])->name('services.mark-reviewed');
        Route::resource('services', ServiceController::class)->except(['show']);
        Route::get('knowledge-base', [KnowledgeBaseController::class, 'index'])->name('knowledge-base.index');
        Route::get('knowledge-base/create', [KnowledgeBaseController::class, 'create'])->name('knowledge-base.create');
        Route::post('knowledge-base', [KnowledgeBaseController::class, 'store'])->name('knowledge-base.store');
        Route::get('knowledge-base/{knowledgeBase}/edit', [KnowledgeBaseController::class, 'edit'])->name('knowledge-base.edit');
        Route::put('knowledge-base/{knowledgeBase}', [KnowledgeBaseController::class, 'update'])->name('knowledge-base.update');
        Route::patch('knowledge-base/{knowledgeBase}', [KnowledgeBaseController::class, 'update']);
        Route::delete('knowledge-base/{knowledgeBase}', [KnowledgeBaseController::class, 'destroy'])->name('knowledge-base.destroy');
        Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
        Route::get('conversations/{conversation}', [ConversationController::class, 'show'])->name('conversations.show');
        Route::get('payments', [PaymentController::class, 'index'])->name('payments.index');
        Route::get('broadcast', [BroadcastController::class, 'index'])->middleware('feature:booking')->name('broadcast.index');
        Route::post('broadcast', [BroadcastController::class, 'send'])
            ->middleware(['feature:booking', 'throttle:10,1'])
            ->name('broadcast.send');
        Route::get('notification-logs', [NotificationLogController::class, 'index'])->name('notification-logs.index');
        Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('reports/export', [ReportController::class, 'exportCsv'])->name('reports.export');
        Route::get('settings', [HospitalOnboardingController::class, 'adminSettings'])->name('settings');
        Route::put('settings', [HospitalOnboardingController::class, 'update'])->name('settings.update');
        Route::prefix('integration-settings')->name('integration-settings.')->group(function (): void {
            Route::get('/', [SettingsController::class, 'edit'])->name('edit');
            Route::put('/receipts', [ReceiptSettingsController::class, 'update'])->name('receipts.update');
            Route::get('/receipt-assets/{kind}', [ReceiptSettingsController::class, 'asset'])->name('receipts.asset');
            Route::put('/general', [SettingsController::class, 'updateGeneral'])->name('general.update');
            Route::post('/reminders/test', [SettingsController::class, 'testReminder'])
                ->middleware('throttle:3,1')
                ->name('reminders.test');
            Route::put('/mpesa', [SettingsController::class, 'updateMpesa'])->name('mpesa.update');
            Route::put('/whatsapp', [SettingsController::class, 'updateWhatsApp'])->name('whatsapp.update');
            Route::put('/sms', [SettingsController::class, 'updateSms'])->name('sms.update');
            Route::put('/email', [SettingsController::class, 'updateEmail'])->name('email.update');
            Route::put('/groq', [SettingsController::class, 'updateGroq'])->name('groq.update');
            Route::put('/branding', [SettingsController::class, 'updateBranding'])->name('branding.update');
            Route::delete('/credentials/{provider}', [SettingsController::class, 'clearCredential'])->name('credentials.clear');
        });
        Route::get('announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
        Route::get('announcements/create', [AnnouncementController::class, 'create'])->name('announcements.create');
        Route::post('announcements/preview', [AnnouncementController::class, 'preview'])
            ->middleware('throttle:10,1')
            ->name('announcements.preview');
        Route::post('announcements', [AnnouncementController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('announcements.store');
        Route::get('announcements/{announcement}', [AnnouncementController::class, 'show'])->name('announcements.show');

        // Escalations
        Route::get('escalations', [EscalationController::class, 'index'])->middleware('feature:escalation')->name('escalations.index');
        Route::get('escalations/export', [EscalationController::class, 'exportCsv'])->middleware('feature:escalation')->name('escalations.exportCsv');
        Route::post('escalations/{id}/claim', [EscalationController::class, 'claim'])->middleware('feature:escalation')->name('escalations.claim');
        Route::post('escalations/{id}/resolve', [EscalationController::class, 'resolve'])->middleware('feature:escalation')->name('escalations.resolve');
        Route::post('escalations/{id}/reply', [EscalationController::class, 'reply'])->middleware('feature:escalation')->name('escalations.reply');
        Route::post('escalation-replies/{replyId}/retry', [EscalationController::class, 'retryReply'])->middleware('feature:escalation')->name('escalation-replies.retry');
        Route::get('escalations/{id}', [EscalationController::class, 'show'])->middleware('feature:escalation')->name('escalations.show');
        Route::post('escalations/{escalation}/assign', [EscalationController::class, 'assign'])->middleware('feature:escalation')->name('escalations.assign');
        Route::post('escalations/{id}/status', [EscalationController::class, 'updateStatus'])->middleware('feature:escalation')->name('escalations.updateStatus');
        Route::post('escalations/{id}/resend', [EscalationController::class, 'resend'])->middleware('feature:escalation')->name('escalations.resend');
        Route::post('escalations/bulk', [EscalationController::class, 'bulkAction'])->middleware('feature:escalation')->name('escalations.bulk');

        // Roles
        Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
        Route::post('roles/assign', [RoleController::class, 'assign'])->name('roles.assign');
        Route::post('roles/remove', [RoleController::class, 'remove'])->name('roles.remove');

        // Permissions
        Route::get('permissions', [PermissionController::class, 'index'])->name('permissions.index');
        Route::post('permissions', [PermissionController::class, 'store'])->name('permissions.store');
        Route::delete('permissions/{name}', [PermissionController::class, 'destroy'])->name('permissions.destroy');
        Route::post('permissions/assign', [PermissionController::class, 'assign'])->name('permissions.assign');
        Route::post('permissions/revoke', [PermissionController::class, 'revoke'])->name('permissions.revoke');

        // Invites
        Route::get('invites', [InviteController::class, 'index'])->name('invites.index');
        Route::post('invites', [InviteController::class, 'store'])->name('invites.store');
        Route::patch('invites/{id}/revoke', [InviteController::class, 'revoke'])->name('invites.revoke');
        Route::delete('invites/{id}', [InviteController::class, 'destroy'])->name('invites.destroy');

        // Appointments
        Route::get('walk-in/create', [WalkInBookingController::class, 'create'])
            ->middleware('feature:booking')
            ->name('walk-in.create');
        Route::get('walk-in/doctors', [WalkInBookingController::class, 'doctors'])
            ->middleware('feature:booking')
            ->name('walk-in.doctors');
        Route::get('walk-in/slots', [WalkInBookingController::class, 'slots'])
            ->middleware('feature:booking')
            ->name('walk-in.slots');
        Route::post('walk-in', [WalkInBookingController::class, 'store'])
            ->middleware('feature:booking')
            ->name('walk-in.store');
        Route::get('walk-in/{appointment}/confirmation', [WalkInBookingController::class, 'confirmation'])
            ->middleware('feature:booking')
            ->name('walk-in.confirmation');
        Route::post('walk-in/{appointment}/mark-paid', [WalkInBookingController::class, 'markPaidOnArrival'])
            ->middleware('feature:booking')
            ->name('walk-in.mark-paid');
        Route::get('appointments', [AppointmentController::class, 'index'])->middleware('feature:booking')->name('appointments.index');
        Route::get('appointments/export', [AppointmentController::class, 'exportCsv'])->middleware('feature:booking')->name('appointments.exportCsv');
        Route::get('appointments/{id}', [AppointmentController::class, 'show'])->middleware('feature:booking')->name('appointments.show');
        Route::post('appointments/{id}/status', [AppointmentController::class, 'updateStatus'])->middleware('feature:booking')->name('appointments.updateStatus');
        Route::post('appointments/{id}/resend-notification', [AppointmentController::class, 'resendNotification'])
            ->whereNumber('id')
            ->middleware(['feature:booking', 'throttle:10,1'])
            ->name('appointments.resend-notification');
        Route::post('appointments/{id}/confirm', [AppointmentController::class, 'confirm'])->middleware('feature:booking')->name('appointments.confirm');
        Route::post('appointments/{id}/mark-paid', [AppointmentController::class, 'markPaid'])->middleware('feature:booking')->name('appointments.mark-paid');
        Route::post('appointments/{id}/no-show', [AppointmentController::class, 'markNoShow'])->middleware('feature:booking')->name('appointments.no-show');
        Route::post('appointments/{id}/cancel', [AdminAppointmentLifecycleController::class, 'cancel'])->whereNumber('id')->middleware('feature:booking')->name('appointments.cancel');
        Route::post('appointments/{id}/reschedule', [AdminAppointmentLifecycleController::class, 'reschedule'])->whereNumber('id')->middleware('feature:booking')->name('appointments.reschedule');
        Route::post('appointments/bulk', [AppointmentController::class, 'bulkAction'])->middleware('feature:booking')->name('appointments.bulk');
    });
