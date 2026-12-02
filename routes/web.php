<?php

use App\Http\Controllers\Admin\AboutController;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\AnnouncementController;
use App\Http\Controllers\Admin\BillingController;
use App\Http\Controllers\Admin\BillingController as AdminBillingController;
use App\Http\Controllers\Admin\BirFormsController as AdminBirFormsController;
use App\Http\Controllers\Admin\BirFormTypeController;
use App\Http\Controllers\Admin\CashDailyPositionController as AdminCashDailyPositionController;
use App\Http\Controllers\Admin\ChatbotController as AdminChatbotController;
use App\Http\Controllers\Admin\ClientDisconnectionController;
use App\Http\Controllers\Admin\ClientController as AdminClientController;
use App\Http\Controllers\Admin\CollectionController as AdminCollectionController;
use App\Http\Controllers\Admin\ConfidentialityController as AdminConfidentialityController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\DistributionController as AdminDistributionController;
use App\Http\Controllers\Admin\ImpersonateController;
use App\Http\Controllers\Admin\KaizenConcernController;
use App\Http\Controllers\Admin\DailyGoalController;
use App\Http\Controllers\Admin\WorkPlanController;
use App\Http\Controllers\Admin\WorkPlanLegendController;
use App\Http\Controllers\WorkPlanAccomplishmentController;
use App\Http\Controllers\Admin\MonthlyBookkeepingController as AdminMonthlyBookkeepingController;
use App\Http\Controllers\Admin\OtherServiceController as AdminOtherServiceController;
use App\Http\Controllers\Admin\PriorityItemController;
use App\Http\Controllers\Admin\ProfileController as AdminProfileController;
use App\Http\Controllers\Admin\QuarterlyBookkeepingController as AdminQuarterlyBookkeepingController;
use App\Http\Controllers\Admin\ServiceTrackerController as AdminServiceTrackerController;
use App\Http\Controllers\Admin\StaffPerformanceController;
use App\Http\Controllers\Admin\SurveyController as AdminSurveyController;
use App\Http\Controllers\Admin\TechnicalIssueController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WeeklyBookkeepingController as AdminWeeklyBookkeepingController;
use App\Http\Controllers\Admin\WeeklyTrackerController as AdminWeeklyTrackerController;
use App\Http\Controllers\Auth\SecurityController;
use App\Http\Controllers\Auth\WebauthnController;
use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\Client\ApprovalController as ClientApprovalController;
use App\Http\Controllers\Client\BillingController as ClientBillingController;
use App\Http\Controllers\Client\CollectionController as ClientCollectionController;
use App\Http\Controllers\Client\DashboardController as ClientDashboardController;
use App\Http\Controllers\Client\DistributionController as ClientDistributionController;
use App\Http\Controllers\Client\GeocodeController as ClientGeocodeController;
use App\Http\Controllers\Client\OtherServiceController as ClientOtherServiceController;
use App\Http\Controllers\Client\ProfileController as ClientProfileController;
use App\Http\Controllers\Client\ServiceTrackerController as ClientServiceTrackerController;
use App\Http\Controllers\Client\SurveyController as ClientSurveyController;
use App\Http\Controllers\DailyJournalController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\TermsController;
use App\Models\AboutContent;
use App\Models\Announcement;
use App\Models\CompanyCertificate;
use App\Models\CoreValue;
use App\Models\CorViewLog;
use App\Models\Document;
use App\Models\TeamMember;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', HomeController::class)->name('home');

Route::get('/chatbot/config', [ChatbotController::class, 'config'])->name('chatbot.config');

require __DIR__.'/auth.php';

Route::get('/terms', [TermsController::class, 'show'])->name('terms');

Route::middleware('auth')->post('/terms/acknowledge', [AdminConfidentialityController::class, 'acknowledge'])
    ->name('terms.acknowledge.store');

Route::view('/help', 'help')->name('help');

Route::get('/about', function () {
    $about = AboutContent::instance();
    $coreValues = CoreValue::ordered()->get();
    $certificates = CompanyCertificate::ordered()->get();
    $teamMembers = TeamMember::ordered()->get();

    return view('about', compact('about', 'coreValues', 'certificates', 'teamMembers'));
})->name('about.public');

Route::get('/certificates/{certificate}/file', function (CompanyCertificate $certificate) {
    abort_unless(Storage::disk('supabase')->exists($certificate->file_path), 404);
    $temporaryUrl = Storage::disk('supabase')->temporaryUrl($certificate->file_path, now()->addHours(1));

    return redirect($temporaryUrl)->header('Cache-Control', 'public, max-age=86400');
})->name('certificates.file');

Route::get('/announcements/{announcement}/image', function (Announcement $announcement) {
    abort_unless($announcement->hasImage(), 404);
    $temporaryUrl = Storage::disk('supabase')->temporaryUrl($announcement->image_path, now()->addHour());

    return redirect($temporaryUrl)->header('Cache-Control', 'public, max-age=86400');
})->name('announcements.image');

Route::middleware(['auth', 'client.disconnected', 'client.approved', 'client.survey'])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
});

Route::middleware(['auth', 'client.disconnected', 'client.survey'])->group(function () {
    Route::get('/security', [SecurityController::class, 'index'])->name('security.index');
    Route::post('/security/pin', [SecurityController::class, 'setPin'])->name('security.pin');

    Route::get('/webauthn/register/options', [WebauthnController::class, 'options'])->name('webauthn.register.options');
    Route::post('/webauthn/register/verify', [WebauthnController::class, 'verify'])->name('webauthn.register.verify');
    Route::post('/webauthn/test/options', [WebauthnController::class, 'testOptions'])->name('webauthn.test.options');
    Route::post('/webauthn/test/verify', [WebauthnController::class, 'testVerify'])->name('webauthn.test.verify');
    Route::delete('/webauthn/credentials/{credential}', [WebauthnController::class, 'destroy'])->name('webauthn.credentials.destroy');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/{notification}/open', [NotificationController::class, 'open'])->name('notifications.open');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');

    Route::post('/push/subscribe', [PushSubscriptionController::class, 'subscribe'])->name('push.subscribe');
    Route::post('/push/unsubscribe', [PushSubscriptionController::class, 'unsubscribe'])->name('push.unsubscribe');
    Route::get('/push/vapid-key', [PushSubscriptionController::class, 'vapidKey'])->name('push.vapid-key');
    Route::post('/push/test', [PushSubscriptionController::class, 'test'])->name('push.test');

    Route::get('/payment-image/{type}/{index?}', [BillingController::class, 'paymentImage'])->name('payment.image');

    Route::get('/documents/{document}/view', function (Document $document, Request $request) {
        $user = $request->user();
        abort_unless($document->client_id === $user->id || $user->isStaffOrAdmin(), 403);
        abort_unless(Storage::disk('supabase')->exists($document->path), 404);

        CorViewLog::create([
            'document_id' => $document->id,
            'viewed_by' => $user->id,
            'viewed_at' => now(),
        ]);

        return view('document-viewer', [
            'document' => $document,
            'viewerName' => $user->name,
            'viewedAt' => now(),
        ]);
    })->name('documents.view');

    Route::get('/documents/{document}/file', function (Document $document, Request $request) {
        $user = $request->user();
        abort_unless($document->client_id === $user->id || $user->isStaffOrAdmin(), 403);
        abort_unless(Storage::disk('supabase')->exists($document->path), 404);

        CorViewLog::create([
            'document_id' => $document->id,
            'viewed_by' => $user->id,
            'viewed_at' => now(),
        ]);

        $temporaryUrl = Storage::disk('supabase')->temporaryUrl($document->path, now()->addMinutes(30));

        return redirect($temporaryUrl)->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    })->name('documents.file');
});

Route::middleware(['auth', 'role:admin,staff,supervisor', 'admin.confidentiality'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/users/{user}/photo', [UserController::class, 'photo'])
        ->name('users.photo');
});

// Each authenticated user may review only their own signature image.
Route::middleware('auth')->get('/confidentiality/signatures/{signature}/image', [AdminConfidentialityController::class, 'signatureImage'])
    ->name('confidentiality.signature.image');

Route::middleware(['auth', 'role:admin,staff,supervisor', 'admin.confidentiality'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/dashboard', AdminDashboardController::class)->name('dashboard');

    Route::get('/surveys', [AdminSurveyController::class, 'index'])->name('surveys.index');

    Route::get('/profile', [AdminProfileController::class, 'index'])->name('profile.index');
    Route::patch('/profile', [AdminProfileController::class, 'update'])->name('profile.update');

    Route::get('/announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
    Route::post('/announcements', [AnnouncementController::class, 'store'])->name('announcements.store');
    Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy'])->name('announcements.destroy');

    Route::get('/chatbot', [AdminChatbotController::class, 'edit'])->name('chatbot');
    Route::post('/chatbot', [AdminChatbotController::class, 'update'])->name('chatbot.update');

    Route::get('/about', [AboutController::class, 'edit'])->name('about');
    Route::post('/about', [AboutController::class, 'update'])->name('about.update');
    Route::post('/about/certificate', [AboutController::class, 'uploadCertificate'])->name('about.certificate.upload');
    Route::delete('/about/certificate/{certificate}', [AboutController::class, 'destroyCertificate'])->name('about.certificate.destroy');

    Route::middleware('role:admin,supervisor')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');

        Route::post('/clients/{client}/certificate-of-registration', [AdminClientController::class, 'uploadCertificateOfRegistration'])
            ->name('clients.cor.upload');
        Route::get('/clients/{client}/certificate-of-registration/view', [AdminClientController::class, 'viewCertificateOfRegistration'])
            ->name('clients.cor.view');
        Route::get('/clients/{client}/certificate-of-registration/download', [AdminClientController::class, 'downloadCertificateOfRegistration'])
            ->name('clients.cor.download');
    });
    Route::middleware('role:admin')->group(function () {
        Route::get('/activity-logs', [ActivityLogController::class, 'index'])->name('activity-logs');

        Route::get('/confidentiality/policy', [AdminConfidentialityController::class, 'policy'])->name('confidentiality.policy');

        Route::get('/clients/pending', [AdminClientController::class, 'pending'])->name('clients.pending');
        Route::post('/clients/{client}/approve', [AdminClientController::class, 'approve'])->name('clients.approve');
        Route::post('/clients/{client}/reject', [AdminClientController::class, 'reject'])->name('clients.reject');
    });

    Route::get('/billings', [AdminBillingController::class, 'index'])->name('billing.index');
    Route::get('/billings/print-batch', [AdminBillingController::class, 'printBatch'])->name('billing.printBatch');
    Route::get('/billings/applicable-forms', [AdminBillingController::class, 'applicableForms'])->name('billing.applicableForms');
    Route::get('/billings/last-billing', [AdminBillingController::class, 'lastBilling'])->name('billing.lastBilling');
    Route::get('/billings/settings', [AdminBillingController::class, 'settings'])->name('billing.settings');
    Route::post('/billings/settings', [AdminBillingController::class, 'updateSettings'])->name('billing.settings.update');
    Route::get('/billings/payment-settings', [AdminBillingController::class, 'paymentSettings'])->name('billing.paymentSettings');
    Route::post('/billings/payment-settings', [AdminBillingController::class, 'updatePaymentSettings'])->name('billing.paymentSettings.update');
    Route::post('/billings/fee-rates', [AdminBillingController::class, 'storeFeeRate'])->name('billing.feeRates.store');
    Route::delete('/billings/fee-rates/{feeRate}', [AdminBillingController::class, 'destroyFeeRate'])->name('billing.feeRates.destroy');
    Route::get('/billings/create', [AdminBillingController::class, 'create'])->name('billing.create');
    Route::post('/billings', [AdminBillingController::class, 'store'])->name('billing.store');
    Route::get('/billings/{billing}/edit', [AdminBillingController::class, 'edit'])->name('billing.edit');
    Route::put('/billings/{billing}', [AdminBillingController::class, 'update'])->name('billing.update');
    Route::post('/billings/{billing}/pay', [AdminBillingController::class, 'pay'])->name('billing.pay');
    Route::post('/billings/{billing}/finalize', [AdminBillingController::class, 'finalize'])->name('billing.finalize');
    Route::post('/billings/{billing}/send-email', [AdminBillingController::class, 'sendEmail'])->name('billing.sendEmail');
    Route::get('/billings/{billing}/receipt', [AdminBillingController::class, 'receipt'])->name('billing.receipt');
    Route::get('/billings/{billing}/csv', [AdminBillingController::class, 'csv'])->name('billing.csv');
    Route::get('/billings/{client}/export', [AdminBillingController::class, 'clientCsv'])->name('billing.clientCsv');
    Route::get('/billings/export/xlsx', [AdminBillingController::class, 'exportSummaryXlsx'])->name('billing.exportSummaryXlsx');
    Route::get('/billings/export/pdf', [AdminBillingController::class, 'exportSummaryPdf'])->name('billing.exportSummaryPdf');
    Route::get('/billings/years', [AdminBillingController::class, 'availableYears'])->name('billing.years');
    Route::get('/billings/{client}', [AdminBillingController::class, 'show'])->name('billing.show');
    Route::delete('/billings/{billing}', [AdminBillingController::class, 'destroy'])->name('billing.destroy');

    Route::get('/clients', [AdminClientController::class, 'index'])->name('clients.index');
    Route::get('/disconnected-clients', [ClientDisconnectionController::class, 'index'])->name('clients.disconnected');
    Route::get('/clients/export/xlsx', [AdminClientController::class, 'exportXlsx'])->name('clients.exportXlsx');
    Route::get('/clients/export/pdf', [AdminClientController::class, 'exportPdf'])->name('clients.exportPdf');
    Route::get('/clients/{client}/requirements/{document}', [AdminClientController::class, 'requirementDocument'])
        ->middleware('signed')
        ->name('clients.requirements.show');

    Route::middleware('role:admin,staff,supervisor')->group(function () {
        Route::get('/clients/create', [AdminClientController::class, 'create'])->name('clients.create');
        Route::post('/clients', [AdminClientController::class, 'store'])->name('clients.store');
        Route::get('/clients/{client}/edit', [AdminClientController::class, 'edit'])->name('clients.edit');
        Route::put('/clients/{client}', [AdminClientController::class, 'update'])->name('clients.update');
        Route::post('/clients/{client}/companies', [AdminClientController::class, 'storeCompany'])->name('clients.companies.store');
        Route::put('/clients/{client}/companies/{company}', [AdminClientController::class, 'updateCompany'])->name('clients.companies.update');
        Route::delete('/clients/{client}', [AdminClientController::class, 'destroy'])->name('clients.destroy');
        Route::post('/clients/{client}/disconnect', [ClientDisconnectionController::class, 'store'])->whereNumber('client')->name('clients.disconnect');
        Route::post('/clients/{client}/reconnect', [ClientDisconnectionController::class, 'reconnect'])->whereNumber('client')->name('clients.reconnect');
        Route::post('/clients/{client}/info-entries', [AdminClientController::class, 'storeInfoEntry'])->name('clients.storeInfoEntry');
        Route::put('/clients/{client}/info-entries/{entry}', [AdminClientController::class, 'updateInfoEntry'])->name('clients.updateInfoEntry');
        Route::delete('/clients/{client}/info-entries/{entry}', [AdminClientController::class, 'destroyInfoEntry'])->name('clients.destroyInfoEntry');
        Route::post('/clients/{client}/impersonate', [ImpersonateController::class, 'start'])->name('clients.impersonate');
    });

    Route::get('/clients/{client}', [AdminClientController::class, 'show'])->name('clients.show');

    Route::get('/collections', [AdminCollectionController::class, 'index'])->name('collections.index');
    Route::post('/collections/{billing}/remind', [AdminCollectionController::class, 'remind'])->name('collections.remind');

    Route::get('/other-services', [AdminOtherServiceController::class, 'billing'])->name('other-services.billing');
    Route::get('/other-services/fill-up', [AdminOtherServiceController::class, 'fillUp'])->name('other-services.fill-up');
    Route::post('/other-services', [AdminOtherServiceController::class, 'store'])->name('other-services.store');
    Route::get('/other-services/collections', [AdminOtherServiceController::class, 'collections'])->name('other-services.collections');
    Route::post('/other-services/{otherService}/pay', [AdminOtherServiceController::class, 'pay'])->name('other-services.pay');
    Route::get('/other-services/{otherService}/receipt', [AdminOtherServiceController::class, 'receipt'])->name('other-services.receipt');
    Route::delete('/other-services/{otherService}', [AdminOtherServiceController::class, 'destroy'])->name('other-services.destroy');
    Route::get('/other-services/settings', [AdminOtherServiceController::class, 'settings'])->name('other-services.settings');
    Route::post('/other-services/service-types', [AdminOtherServiceController::class, 'storeServiceType'])->name('other-services.service-types.store');
    Route::delete('/other-services/service-types/{serviceType}', [AdminOtherServiceController::class, 'destroyServiceType'])->name('other-services.service-types.destroy');
    Route::get('/other-services/clients-json', [AdminOtherServiceController::class, 'clientsJson'])->name('other-services.clientsJson');

    Route::get('/service-tracker', [AdminServiceTrackerController::class, 'index'])->name('service-tracker.index');
    Route::get('/service-tracker/create', [AdminServiceTrackerController::class, 'create'])->name('service-tracker.create');
    Route::post('/service-tracker', [AdminServiceTrackerController::class, 'store'])->name('service-tracker.store');
    Route::post('/service-tracker/assignment/{assignment}/toggle', [AdminServiceTrackerController::class, 'toggleAssignment'])->name('service-tracker.toggle-assignment');
    Route::put('/service-tracker/{instance}/assignment', [AdminServiceTrackerController::class, 'updateAssignment'])->name('service-tracker.update-assignment');
    Route::post('/service-tracker/{instance}/start', [AdminServiceTrackerController::class, 'start'])->name('service-tracker.start');
    Route::post('/service-tracker/{instance}/hold', [AdminServiceTrackerController::class, 'hold'])->name('service-tracker.hold');
    Route::post('/service-tracker/{instance}/resume', [AdminServiceTrackerController::class, 'resume'])->name('service-tracker.resume');
    Route::post('/service-tracker/{instance}/complete', [AdminServiceTrackerController::class, 'complete'])->name('service-tracker.complete');
    Route::get('/service-tracker/{instance}/history', [AdminServiceTrackerController::class, 'show'])->name('service-tracker.show');
    Route::get('/service-tracker/summary', [AdminServiceTrackerController::class, 'summary'])->name('service-tracker.summary');
    Route::get('/service-tracker/concerns', [AdminServiceTrackerController::class, 'concerns'])->name('service-tracker.concerns');
    Route::post('/service-tracker/concerns', [AdminServiceTrackerController::class, 'storeConcern'])->name('service-tracker.concerns.store');
    Route::delete('/service-tracker/concerns/{concern}', [AdminServiceTrackerController::class, 'destroyConcern'])->name('service-tracker.concerns.destroy');
    Route::put('/service-tracker/concerns/{concern}', [AdminServiceTrackerController::class, 'updateConcern'])->name('service-tracker.concerns.update');
    Route::post('/service-tracker/concerns/{concern}/review', [AdminServiceTrackerController::class, 'markReviewed'])->name('service-tracker.concerns.review');
    Route::get('/service-tracker/clients-json', [AdminServiceTrackerController::class, 'clientsJson'])->name('service-tracker.clientsJson');

    Route::get('/weekly-bookkeeping', [AdminWeeklyBookkeepingController::class, 'index'])->name('weekly-bookkeeping.index');
    Route::get('/weekly-bookkeeping/create', [AdminWeeklyBookkeepingController::class, 'create'])->name('weekly-bookkeeping.create');
    Route::get('/weekly-bookkeeping-report', [AdminWeeklyBookkeepingController::class, 'report'])->name('weekly-bookkeeping.report');
    Route::post('/weekly-bookkeeping', [AdminWeeklyBookkeepingController::class, 'store'])->name('weekly-bookkeeping.store');
    Route::post('/weekly-bookkeeping/assign', [AdminWeeklyBookkeepingController::class, 'bulkAssign'])->name('weekly-bookkeeping.bulk-assign');
    Route::post('/weekly-bookkeeping/copy-previous-week', [AdminWeeklyBookkeepingController::class, 'copyPreviousWeek'])->name('weekly-bookkeeping.copy-previous-week');
    Route::get('/weekly-bookkeeping/{bookkeeping}', [AdminWeeklyBookkeepingController::class, 'show'])->name('weekly-bookkeeping.show');
    Route::get('/weekly-bookkeeping/{bookkeeping}/history', [AdminWeeklyBookkeepingController::class, 'history'])->name('weekly-bookkeeping.history');
    Route::get('/weekly-bookkeeping/manage/week', [AdminWeeklyBookkeepingController::class, 'manageWeek'])->name('weekly-bookkeeping.manage-week');
    Route::put('/weekly-bookkeeping/plan/week', [AdminWeeklyBookkeepingController::class, 'updatePlanWeek'])->name('weekly-bookkeeping.update-plan-week');
    Route::get('/weekly-bookkeeping/{bookkeeping}/manage', [AdminWeeklyBookkeepingController::class, 'manage'])->name('weekly-bookkeeping.manage');
    Route::put('/weekly-bookkeeping/{bookkeeping}/plan', [AdminWeeklyBookkeepingController::class, 'updatePlan'])->name('weekly-bookkeeping.update-plan');
    Route::get('/weekly-bookkeeping/{bookkeeping}/task/{target}', [AdminWeeklyBookkeepingController::class, 'showTask'])->name('weekly-bookkeeping.task');
    Route::post('/weekly-bookkeeping/{bookkeeping}/owner', [AdminWeeklyBookkeepingController::class, 'updateOwner'])->name('weekly-bookkeeping.update-owner');
    Route::post('/weekly-bookkeeping/{bookkeeping}/target/{target}/start', [AdminWeeklyBookkeepingController::class, 'startTarget'])->name('weekly-bookkeeping.start-target');
    Route::post('/weekly-bookkeeping/{bookkeeping}/target/{target}/complete', [AdminWeeklyBookkeepingController::class, 'completeTarget'])->name('weekly-bookkeeping.complete-target');
    Route::post('/weekly-bookkeeping/{bookkeeping}/target/{target}/reassign', [AdminWeeklyBookkeepingController::class, 'reassignTarget'])->name('weekly-bookkeeping.reassign-target');
    Route::post('/weekly-bookkeeping/{bookkeeping}/target/{target}/upload', [AdminWeeklyBookkeepingController::class, 'uploadAttachment'])->name('weekly-bookkeeping.upload-attachment');
    Route::post('/weekly-bookkeeping/{bookkeeping}/target/{target}/replace-attachment', [AdminWeeklyBookkeepingController::class, 'replaceAttachment'])->name('weekly-bookkeeping.replace-attachment');
    Route::get('/weekly-bookkeeping/{bookkeeping}/target/{target}/view', [AdminWeeklyBookkeepingController::class, 'viewAttachment'])->name('weekly-bookkeeping.view-attachment');
    Route::get('/weekly-bookkeeping/{bookkeeping}/target/{target}/download', [AdminWeeklyBookkeepingController::class, 'downloadAttachment'])->name('weekly-bookkeeping.download-attachment');
    Route::patch('/weekly-bookkeeping/{bookkeeping}/target/{target}', [AdminWeeklyBookkeepingController::class, 'updateTarget'])->name('weekly-bookkeeping.update-target');
    Route::delete('/weekly-bookkeeping/{bookkeeping}/target/{target}', [AdminWeeklyBookkeepingController::class, 'destroyTarget'])->name('weekly-bookkeeping.destroy-target');
    Route::delete('/weekly-bookkeeping/{bookkeeping}', [AdminWeeklyBookkeepingController::class, 'destroy'])->name('weekly-bookkeeping.destroy');

    // Weekly Tracker â€” the single weekly feature (the Google-Sheets-style board
    // grouped Monâ€“Sun). It renders the existing weekly_bookkeeping and
    // weekly_bookkeeping_targets records, so it reuses that data instead of a
    // duplicate table. The old weekly-bookkeeping pages above stay fully
    // routable and functional; only their sidebar link was removed so the
    // tracker is the single weekly item shown to users.
    Route::get('/weekly-tracker', [AdminWeeklyTrackerController::class, 'index'])->name('weekly-tracker.index');
    Route::post('/weekly-tracker', [AdminWeeklyTrackerController::class, 'store'])->name('weekly-tracker.store');
    Route::patch('/weekly-tracker/bulk', [AdminWeeklyTrackerController::class, 'bulkUpdateStage'])->name('weekly-tracker.bulk-stage');
    Route::patch('/weekly-tracker/{target}/stage', [AdminWeeklyTrackerController::class, 'updateStage'])->name('weekly-tracker.update-stage');
    Route::patch('/weekly-tracker/{target}', [AdminWeeklyTrackerController::class, 'update'])->name('weekly-tracker.update');
    Route::delete('/weekly-tracker/{target}', [AdminWeeklyTrackerController::class, 'destroy'])->name('weekly-tracker.destroy');

    // Monthly and Quarterly Bookkeeping run the same workflow as the weekly one,
    // with a calendar month or quarter as the planning unit instead of a week.
    // Registered from one loop so the two stay identical in shape, middleware
    // and naming. Static routes come first so they are not swallowed by the
    // "/{slug}/{bookkeeping}" pattern.
    foreach ([
        'monthly-bookkeeping' => AdminMonthlyBookkeepingController::class,
        'quarterly-bookkeeping' => AdminQuarterlyBookkeepingController::class,
    ] as $bookkeepingSlug => $bookkeepingController) {
        Route::get("/{$bookkeepingSlug}", [$bookkeepingController, 'index'])->name("{$bookkeepingSlug}.index");
        Route::get("/{$bookkeepingSlug}/create", [$bookkeepingController, 'create'])->name("{$bookkeepingSlug}.create");
        Route::get("/{$bookkeepingSlug}-report", [$bookkeepingController, 'report'])->name("{$bookkeepingSlug}.report");
        Route::post("/{$bookkeepingSlug}", [$bookkeepingController, 'store'])->name("{$bookkeepingSlug}.store");
        Route::post("/{$bookkeepingSlug}/assign", [$bookkeepingController, 'bulkAssign'])->name("{$bookkeepingSlug}.bulk-assign");
        Route::get("/{$bookkeepingSlug}/{bookkeeping}", [$bookkeepingController, 'show'])->name("{$bookkeepingSlug}.show");
        Route::get("/{$bookkeepingSlug}/{bookkeeping}/history", [$bookkeepingController, 'history'])->name("{$bookkeepingSlug}.history");
        Route::get("/{$bookkeepingSlug}/{bookkeeping}/task/{target}", [$bookkeepingController, 'showTask'])->name("{$bookkeepingSlug}.task");
        Route::post("/{$bookkeepingSlug}/{bookkeeping}/owner", [$bookkeepingController, 'updateOwner'])->name("{$bookkeepingSlug}.update-owner");
        Route::post("/{$bookkeepingSlug}/{bookkeeping}/target/{target}/start", [$bookkeepingController, 'startTarget'])->name("{$bookkeepingSlug}.start-target");
        Route::post("/{$bookkeepingSlug}/{bookkeeping}/target/{target}/complete", [$bookkeepingController, 'completeTarget'])->name("{$bookkeepingSlug}.complete-target");
        Route::post("/{$bookkeepingSlug}/{bookkeeping}/target/{target}/reassign", [$bookkeepingController, 'reassignTarget'])->name("{$bookkeepingSlug}.reassign-target");
        Route::post("/{$bookkeepingSlug}/{bookkeeping}/target/{target}/upload", [$bookkeepingController, 'uploadAttachment'])->name("{$bookkeepingSlug}.upload-attachment");
        Route::post("/{$bookkeepingSlug}/{bookkeeping}/target/{target}/replace-attachment", [$bookkeepingController, 'replaceAttachment'])->name("{$bookkeepingSlug}.replace-attachment");
        Route::get("/{$bookkeepingSlug}/{bookkeeping}/target/{target}/view", [$bookkeepingController, 'viewAttachment'])->name("{$bookkeepingSlug}.view-attachment");
        Route::get("/{$bookkeepingSlug}/{bookkeeping}/target/{target}/download", [$bookkeepingController, 'downloadAttachment'])->name("{$bookkeepingSlug}.download-attachment");
        Route::patch("/{$bookkeepingSlug}/{bookkeeping}/target/{target}", [$bookkeepingController, 'updateTarget'])->name("{$bookkeepingSlug}.update-target");
        Route::delete("/{$bookkeepingSlug}/{bookkeeping}/target/{target}", [$bookkeepingController, 'destroyTarget'])->name("{$bookkeepingSlug}.destroy-target");
        Route::delete("/{$bookkeepingSlug}/{bookkeeping}", [$bookkeepingController, 'destroy'])->name("{$bookkeepingSlug}.destroy");
    }

    Route::get('/bir-forms', [AdminBirFormsController::class, 'index'])->name('bir-forms.index');

    Route::post('/bir-forms/{client}/toggle', [AdminBirFormsController::class, 'toggleApplicable'])->name('bir-forms.toggle');

    Route::get('/bir-forms/export/xlsx', [AdminBirFormsController::class, 'exportXlsx'])->name('bir-forms.exportXlsx');

    Route::get('/bir-forms/export/pdf', [AdminBirFormsController::class, 'exportPdf'])->name('bir-forms.exportPdf');

    // Cash Daily Position Report
    Route::get('/cash-daily-position', [AdminCashDailyPositionController::class, 'index'])->name('cash-daily-position.index');
    Route::get('/cash-daily-position/create', [AdminCashDailyPositionController::class, 'create'])->name('cash-daily-position.create');
    Route::get('/cash-daily-position/show', [AdminCashDailyPositionController::class, 'show'])->name('cash-daily-position.show');
    Route::post('/cash-daily-position/store-daily', [AdminCashDailyPositionController::class, 'storeDaily'])->name('cash-daily-position.store-daily');
    Route::get('/cash-daily-position/clients', [AdminCashDailyPositionController::class, 'clientsJson'])->name('cash-daily-position.clients.json');
    Route::get('/cash-daily-position/staff', [AdminCashDailyPositionController::class, 'staffJson'])->name('cash-daily-position.staff.json');
    Route::post('/cash-daily-position/position', [AdminCashDailyPositionController::class, 'storePosition'])->name('cash-daily-position.position.store');
    Route::post('/cash-daily-position/lines', [AdminCashDailyPositionController::class, 'storeLine'])->name('cash-daily-position.lines.store');
    Route::delete('/cash-daily-position/lines/{line}', [AdminCashDailyPositionController::class, 'destroyLine'])->name('cash-daily-position.lines.destroy');
    Route::post('/cash-daily-position/payments', [AdminCashDailyPositionController::class, 'recordPayment'])->name('cash-daily-position.payments.store');
    Route::post('/cash-daily-position/reports', [AdminCashDailyPositionController::class, 'storeReport'])->name('cash-daily-position.reports.store');
    Route::delete('/cash-daily-position/reports/{report}', [AdminCashDailyPositionController::class, 'destroyReport'])->name('cash-daily-position.reports.destroy');

    // Receipt uploads for a saved Cash Daily Position
    Route::post('/cash-daily-position/positions/{position}/receipts', [AdminCashDailyPositionController::class, 'uploadReceipts'])->name('cash-daily-position.receipts.store');
    Route::get('/cash-daily-position/receipts/{receipt}/view', [AdminCashDailyPositionController::class, 'viewReceipt'])->name('cash-daily-position.receipts.view');
    Route::get('/cash-daily-position/receipts/{receipt}/download', [AdminCashDailyPositionController::class, 'downloadReceipt'])->name('cash-daily-position.receipts.download');
    Route::delete('/cash-daily-position/receipts/{receipt}', [AdminCashDailyPositionController::class, 'deleteReceipt'])->name('cash-daily-position.receipts.destroy');

    // BIR Form Types (master list management)
    Route::post('/bir-form-types', [BirFormTypeController::class, 'store'])->name('bir-form-types.store');

    Route::get('/distribution', [AdminDistributionController::class, 'index'])->name('distribution.index');
    Route::get('/distribution/{client}', [AdminDistributionController::class, 'show'])->name('distribution.show');
    Route::post('/distribution/{client}/bir-status', [AdminDistributionController::class, 'updateBirStatus'])->name('distribution.bir-status');
    Route::post('/distribution/{client}/deliveries', [AdminDistributionController::class, 'storeDelivery'])->name('distribution.store-delivery');
    Route::delete('/distribution/{client}/deliveries/{delivery}', [AdminDistributionController::class, 'destroyDelivery'])->name('distribution.destroy-delivery');
    Route::post('/distribution/{client}/softcopy', [AdminDistributionController::class, 'storeSoftcopy'])->name('distribution.store-softcopy');
    Route::get('/distribution/{document}/download', [AdminDistributionController::class, 'download'])->name('distribution.download');
    Route::get('/distribution/{document}/view', [AdminDistributionController::class, 'view'])->name('distribution.view');
    Route::get('/distribution/{document}/file', function (Document $document) {
        abort_unless($document->client_id, 404);
        abort_unless(Storage::disk('supabase')->exists($document->path), 404);
        $temporaryUrl = Storage::disk('supabase')->temporaryUrl($document->path, now()->addMinutes(30));

        return redirect($temporaryUrl)->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    })->name('distribution.file');
    Route::delete('/distribution/{client}/softcopy/{document}', [AdminDistributionController::class, 'destroySoftcopy'])->name('distribution.destroy-softcopy');
    Route::post('/distribution/{client}/location', [AdminDistributionController::class, 'updateLocation'])->name('distribution.update-location');
    Route::post('/distribution/geocode', [AdminDistributionController::class, 'geocode'])->name('distribution.geocode');
});

// Kaizen Concerns and the Priority List are also used by supervisors, so they
// live in their own group instead of widening the admin role list for every
// other module. Within it, each Kaizen route carries its own role middleware so
// employee-facing screens and admin-only management are visibly separated:
//
//   * employees (staff, supervisors, admins)   -> board, submit, view
//   * admins + supervisors                     -> assign, checklist structure
//   * admins only                              -> create/edit/delete/implement
//
// The controller repeats these checks as defence in depth.
Route::middleware(['auth', 'role:admin,staff,supervisor', 'admin.confidentiality'])->prefix('admin')->name('admin.')->group(function () {
    // ---- Employee-accessible Kaizen routes ----
    Route::get('/kaizen-concerns', [KaizenConcernController::class, 'index'])->name('kaizen-concerns.index');
    // Registered before /{concern} so the literal segment is matched, not an id.
    Route::get('/kaizen-concerns/admin-concerns', [KaizenConcernController::class, 'adminConcerns'])->name('kaizen-concerns.admin-concerns.index');
    Route::get('/kaizen-concerns/submit', [KaizenConcernController::class, 'submit'])->name('kaizen-concerns.submit');
    Route::post('/kaizen-concerns/submit', [KaizenConcernController::class, 'storeSubmission'])->name('kaizen-concerns.submit.store');

    // ---- Admin-only Kaizen routes ----
    Route::get('/kaizen-concerns/create', [KaizenConcernController::class, 'create'])->name('kaizen-concerns.create')->middleware('role:admin');
    Route::post('/kaizen-concerns', [KaizenConcernController::class, 'store'])->name('kaizen-concerns.store')->middleware('role:admin');
    Route::get('/kaizen-concerns/{concern}', [KaizenConcernController::class, 'show'])->name('kaizen-concerns.show');
    Route::get('/kaizen-concerns/{concern}/edit', [KaizenConcernController::class, 'edit'])->name('kaizen-concerns.edit')->middleware('role:admin');
    Route::put('/kaizen-concerns/{concern}', [KaizenConcernController::class, 'update'])->name('kaizen-concerns.update')->middleware('role:admin');
    Route::post('/kaizen-concerns/{concern}/implement', [KaizenConcernController::class, 'implement'])->name('kaizen-concerns.implement')->middleware('role:admin');
    Route::post('/kaizen-concerns/{concern}/progress-updates', [KaizenConcernController::class, 'storeProgressUpdate'])->name('kaizen-concerns.progress-updates.store');
    Route::post('/kaizen-concerns/{concern}/resolve', [KaizenConcernController::class, 'resolve'])->name('kaizen-concerns.resolve')->middleware('role:admin');
    Route::post('/kaizen-concerns/{concern}/close', [KaizenConcernController::class, 'close'])->name('kaizen-concerns.close')->middleware('role:admin');
    Route::post('/kaizen-concerns/{concern}/assessment', [KaizenConcernController::class, 'storeAssessment'])->name('kaizen-concerns.assessment.store')->middleware('role:admin');
    Route::patch('/kaizen-concerns/{concern}/assessment', [KaizenConcernController::class, 'adjustAssessment'])->name('kaizen-concerns.assessment.adjust')->middleware('role:admin');
    Route::post('/kaizen-concerns/{concern}/assessment/finalize', [KaizenConcernController::class, 'finalizeAssessment'])->name('kaizen-concerns.assessment.finalize')->middleware('role:admin');
    Route::post('/kaizen-concerns/{concern}/evaluation/reverse', [KaizenConcernController::class, 'reverseEvaluation'])->name('kaizen-concerns.evaluation.reverse')->middleware('role:admin');
    Route::delete('/kaizen-concerns/{concern}', [KaizenConcernController::class, 'destroy'])->name('kaizen-concerns.destroy')->middleware('role:admin');

    // ---- Admin + supervisor Kaizen routes ----
    Route::post('/kaizen-concerns/{concern}/assign-staff', [KaizenConcernController::class, 'assignStaff'])->name('kaizen-concerns.assign-staff')->middleware('role:admin,supervisor');
    Route::post('/kaizen-concerns/{concern}/checklist/add', [KaizenConcernController::class, 'addChecklistItem'])->name('kaizen-concerns.checklist.add')->middleware('role:admin,supervisor');
    Route::post('/kaizen-concerns/{concern}/checklist/update', [KaizenConcernController::class, 'updateChecklistItem'])->name('kaizen-concerns.checklist.update')->middleware('role:admin,supervisor');
    Route::post('/kaizen-concerns/{concern}/checklist/destroy', [KaizenConcernController::class, 'destroyChecklistItem'])->name('kaizen-concerns.checklist.destroy')->middleware('role:admin,supervisor');

    // ---- Available to anyone who can see the record ----
    Route::post('/kaizen-concerns/{concern}/checklist/toggle', [KaizenConcernController::class, 'toggleChecklistItem'])->name('kaizen-concerns.checklist.toggle');
    Route::post('/kaizen-concerns/{concern}/evidence', [KaizenConcernController::class, 'addEvidence'])->name('kaizen-concerns.evidence.add');
    Route::get('/kaizen-concerns/{concern}/evidence/{evidence}', [KaizenConcernController::class, 'viewEvidence'])->name('kaizen-concerns.evidence.view')->middleware('signed');
    Route::get('/kaizen-concerns/{concern}/evidence/{evidence}/download', [KaizenConcernController::class, 'downloadEvidence'])->name('kaizen-concerns.evidence.download')->middleware('signed');
    Route::delete('/kaizen-concerns/{concern}/evidence/{evidence}', [KaizenConcernController::class, 'deleteEvidence'])->name('kaizen-concerns.evidence.delete')->middleware('role:admin');

    // Staff Performance Evaluation
    Route::get('/staff-performance', [StaffPerformanceController::class, 'index'])->name('staff-performance.index');
    Route::get('/staff-performance/{staff}', [StaffPerformanceController::class, 'staff'])->name('staff-performance.staff');
    Route::get('/staff-performance/config', [StaffPerformanceController::class, 'config'])->name('staff-performance.config');
    Route::post('/staff-performance/config', [StaffPerformanceController::class, 'updateConfig'])->name('staff-performance.config.update');

    // Priority List / To-Do List
    Route::get('/priority-items', [PriorityItemController::class, 'index'])->name('priority-items.index');
    Route::get('/priority-items/create', [PriorityItemController::class, 'create'])->name('priority-items.create');
    Route::post('/priority-items', [PriorityItemController::class, 'store'])->name('priority-items.store');
    Route::get('/priority-items/{item}', [PriorityItemController::class, 'show'])->name('priority-items.show');
    Route::get('/priority-items/{item}/edit', [PriorityItemController::class, 'edit'])->name('priority-items.edit');
    Route::put('/priority-items/{item}', [PriorityItemController::class, 'update'])->name('priority-items.update');
    Route::post('/priority-items/{item}/complete', [PriorityItemController::class, 'complete'])->name('priority-items.complete');
    Route::post('/priority-items/{item}/reopen', [PriorityItemController::class, 'reopen'])->name('priority-items.reopen');
    Route::post('/priority-items/{item}/assign-staff', [PriorityItemController::class, 'assignStaff'])->name('priority-items.assign-staff');
    Route::delete('/priority-items/{item}', [PriorityItemController::class, 'destroy'])->name('priority-items.destroy');
    Route::post('/priority-items/{item}/checklist/toggle', [PriorityItemController::class, 'toggleChecklistItem'])->name('priority-items.checklist.toggle');
    Route::post('/priority-items/{item}/checklist/add', [PriorityItemController::class, 'addChecklistItem'])->name('priority-items.checklist.add');
    Route::post('/priority-items/{item}/checklist/update', [PriorityItemController::class, 'updateChecklistItem'])->name('priority-items.checklist.update');
    Route::post('/priority-items/{item}/checklist/destroy', [PriorityItemController::class, 'destroyChecklistItem'])->name('priority-items.checklist.destroy');
    Route::post('/priority-items/{item}/evidence', [PriorityItemController::class, 'addEvidence'])->name('priority-items.evidence.add');
    Route::get('/priority-items/{item}/evidence/{evidence}', [PriorityItemController::class, 'viewEvidence'])->name('priority-items.evidence.view')->middleware('signed');
    Route::get('/priority-items/{item}/evidence/{evidence}/download', [PriorityItemController::class, 'downloadEvidence'])->name('priority-items.evidence.download')->middleware('signed');
    Route::delete('/priority-items/{item}/evidence/{evidence}', [PriorityItemController::class, 'deleteEvidence'])->name('priority-items.evidence.delete');

    // Technical Issue Reporting. Any operational user can raise and follow their
    // own reports; only admins and supervisors may manage them (see the nested
    // group below). Attachments are served through signed, authorised routes.
    Route::get('/technical-issues', [TechnicalIssueController::class, 'index'])->name('technical-issues.index');
    // Registered before /{issue} so the literal segment is matched, not an id.
    Route::get('/technical-issues/create', [TechnicalIssueController::class, 'create'])->name('technical-issues.create');
    Route::post('/technical-issues', [TechnicalIssueController::class, 'store'])->name('technical-issues.store');
    Route::get('/technical-issues/{issue}', [TechnicalIssueController::class, 'show'])->name('technical-issues.show');
    Route::get('/technical-issues/{issue}/attachments/{attachment}', [TechnicalIssueController::class, 'viewAttachment'])->name('technical-issues.attachments.view')->middleware('signed');
    Route::get('/technical-issues/{issue}/attachments/{attachment}/download', [TechnicalIssueController::class, 'downloadAttachment'])->name('technical-issues.attachments.download')->middleware('signed');

    Route::middleware('role:admin,supervisor')->group(function () {
        Route::patch('/technical-issues/{issue}', [TechnicalIssueController::class, 'update'])->name('technical-issues.update');
        Route::post('/technical-issues/{issue}/notes', [TechnicalIssueController::class, 'addNote'])->name('technical-issues.notes.store');
    });
});

// Daily Accomplishment Journal routes - Employee facing (no admin prefix)
Route::middleware(['auth', 'role:admin,staff,supervisor'])->group(function () {
    Route::get('/daily-journal', [DailyJournalController::class, 'create'])->name('daily-journal.create');
    Route::post('/daily-journal', [DailyJournalController::class, 'store'])->name('daily-journal.store');
    // Registered before the model-binding route so the literal segment wins.
    Route::get('/daily-journal/achievements', [DailyJournalController::class, 'achievements'])->name('daily-journal.achievements');
    Route::get('/daily-journal/{dailyJournal}', [DailyJournalController::class, 'show'])->name('daily-journal.show');
    Route::patch('/daily-journal/{dailyJournal}/achievement-codes', [DailyJournalController::class, 'updateAchievementCodes'])
    ->name('daily-journal.achievement-codes.update');

    // Work Plan legend reference board (view-only for all operational roles)
    Route::get('/work-plan/reference-board', [WorkPlanLegendController::class, 'referenceBoard'])->name('work-plan.reference-board');

    // Daily accomplishment (planned vs actual) - employees record own, admin/supervisor authorized per controller
    Route::get('/work-plan/accomplishment', [WorkPlanAccomplishmentController::class, 'index'])->name('work-plan.accomplishment');
    Route::put('/work-plan/accomplishment/{task}', [WorkPlanAccomplishmentController::class, 'update'])->name('work-plan.accomplishment.update');
    Route::post('/work-plan/accomplishment/{task}/problems', [WorkPlanAccomplishmentController::class, 'storeProblem'])->name('work-plan.accomplishment.problems.store');
    Route::patch('/work-plan/accomplishment/{task}/problems/{problem}', [WorkPlanAccomplishmentController::class, 'resolveProblem'])->name('work-plan.accomplishment.problems.resolve');
    Route::post('/work-plan/additional', [WorkPlanAccomplishmentController::class, 'storeAdditional'])->name('work-plan.additional.store');
});

// Assessment corrections and manual reassessment are admin-only for modifications.
// Score sheets are viewable by admin, supervisor (their staff), and staff (own).
Route::middleware(['auth', 'role:admin', 'admin.confidentiality'])->group(function () {
    Route::patch('/daily-journal/{dailyJournal}/assessment', [DailyJournalController::class, 'reviewAssessment'])->name('daily-journal.assessment.review');
    Route::post('/daily-journal/{dailyJournal}/reassess', [DailyJournalController::class, 'reassessAssessment'])->name('daily-journal.assessment.reassess');
    Route::post('/daily-journal/{dailyJournal}/manual-reassess', [DailyJournalController::class, 'manualReassess'])->name('daily-journal.assessment.manual-reassess');
});

Route::middleware(['auth', 'role:admin,staff,supervisor', 'admin.confidentiality'])->group(function () {
    Route::get('/daily-journal/{dailyJournal}/score-sheet', [DailyJournalController::class, 'scoreSheet'])->name('daily-journal.assessment.score-sheet');
});

// Admin monitoring routes
Route::middleware(['auth', 'role:admin,staff,supervisor', 'admin.confidentiality'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/daily-journal-monitor', [DailyJournalController::class, 'adminMonitor'])->name('daily-journal.admin-monitor');
    Route::delete('/daily-journal/{dailyJournal}', [DailyJournalController::class, 'destroy'])->name('daily-journal.destroy');

    Route::middleware('role:admin')->group(function () {
        // Daily Goals management (admin only)
        Route::get('/daily-goals', [DailyGoalController::class, 'index'])->name('daily-goals.index');
        Route::post('/daily-goals', [DailyGoalController::class, 'store'])->name('daily-goals.store');
        Route::get('/daily-goals/for-date', [DailyGoalController::class, 'goalsForDate'])->name('daily-goals.for-date');
        Route::get('/daily-goals/{dailyGoal}', [DailyGoalController::class, 'edit'])->name('daily-goals.edit');
        Route::put('/daily-goals/{dailyGoal}', [DailyGoalController::class, 'update'])->name('daily-goals.update');
        Route::delete('/daily-goals/{dailyGoal}', [DailyGoalController::class, 'destroy'])->name('daily-goals.destroy');

        // Work Plan Legends management (admin only)
        Route::get('/work-plan-legends', [WorkPlanLegendController::class, 'index'])->name('work-plan-legends.index');
        Route::post('/work-plan-legends', [WorkPlanLegendController::class, 'store'])->name('work-plan-legends.store');
        Route::put('/work-plan-legends/{legend}', [WorkPlanLegendController::class, 'update'])->name('work-plan-legends.update');
        Route::delete('/work-plan-legends/{legend}', [WorkPlanLegendController::class, 'destroy'])->name('work-plan-legends.destroy');
    });

    // Work Plan (operational access; controller/service enforces scoping and write rules)
    Route::get('/daily-work-plan', [WorkPlanController::class, 'index'])->name('daily-work-plan.index');
    Route::post('/daily-work-plan', [WorkPlanController::class, 'store'])->name('daily-work-plan.store');
    Route::post('/daily-work-plan/sync-day', [WorkPlanController::class, 'syncDay'])->name('daily-work-plan.sync-day');
    Route::post('/daily-work-plan/save', [WorkPlanController::class, 'save'])->name('daily-work-plan.save');
    Route::post('/daily-work-plan/submit-week', [WorkPlanController::class, 'submitWeek'])->name('daily-work-plan.submit-week');
    Route::post('/daily-work-plan/toggle-lock', [WorkPlanController::class, 'toggleLock'])->name('daily-work-plan.toggle-lock');
    Route::get('/daily-work-plan/tasks-for-date', [WorkPlanController::class, 'tasksForDate'])->name('daily-work-plan.tasks-for-date');
    Route::get('/daily-work-plan/tasks-with-targets', [WorkPlanController::class, 'tasksWithTargets'])->name('daily-work-plan.tasks-with-targets');
    Route::get('/daily-work-plan/incomplete-tasks', [WorkPlanController::class, 'incompleteTasks'])->name('daily-work-plan.incomplete-tasks');
    Route::get('/daily-work-plan/performance-score', [WorkPlanController::class, 'performanceScore'])->name('daily-work-plan.performance-score');
    Route::get('/daily-work-plan/incomplete-summary', [WorkPlanController::class, 'incompleteTasksSummary'])->name('daily-work-plan.incomplete-summary');
    Route::get('/daily-work-plan/incomplete', [WorkPlanController::class, 'incompleteTasksPage'])->name('daily-work-plan.incomplete');
    Route::get('/daily-work-plan/performance', [WorkPlanController::class, 'performancePage'])->name('daily-work-plan.performance');
    Route::post('/daily-work-plan/problem-evaluation', [WorkPlanController::class, 'evaluateProblemSolving'])->name('daily-work-plan.problem-evaluation');
    Route::post('/daily-work-plan/tasks/{task}/rate-additional', [WorkPlanController::class, 'rateAdditional'])->name('daily-work-plan.rate-additional');
    Route::get('/daily-work-plan/{task}', [WorkPlanController::class, 'edit'])->name('daily-work-plan.edit');
    Route::put('/daily-work-plan/{task}', [WorkPlanController::class, 'update'])->name('daily-work-plan.update');
    Route::delete('/daily-work-plan/{task}', [WorkPlanController::class, 'destroy'])->name('daily-work-plan.destroy');
});

// Supervisor monitoring routes
Route::middleware(['auth', 'role:supervisor', 'admin.confidentiality'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/daily-journal-supervisor', [DailyJournalController::class, 'supervisorMonitor'])->name('daily-journal.supervisor-monitor');
});

// Impersonation exit must stay reachable while the admin is logged in as a
// client (role:client) â€” otherwise the "Exit" button would 403 and lock the
// admin in the impersonation session. The controller itself validates the
// original admin session before switching back.
Route::middleware('auth')->post('/admin/impersonate/stop', [ImpersonateController::class, 'stop'])->name('admin.impersonate.stop');

Route::middleware(['auth', 'role:client', 'client.disconnected'])->prefix('client')->name('client.')->group(function () {
    Route::get('/pending-approval', [ClientApprovalController::class, 'status'])->name('pending-approval');
});

Route::middleware(['auth', 'role:client', 'client.disconnected', 'client.approved'])->prefix('client')->name('client.')->group(function () {
    Route::get('/survey', [ClientSurveyController::class, 'show'])->name('survey.show');
    Route::post('/survey', [ClientSurveyController::class, 'store'])->name('survey.store');
});

Route::middleware(['auth', 'role:client', 'client.disconnected', 'client.approved', 'client.survey', 'client.confidentiality'])->prefix('client')->name('client.')->group(function () {
    Route::get('/dashboard', ClientDashboardController::class)->name('dashboard');

    Route::get('/profile', [ClientProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ClientProfileController::class, 'update'])->name('profile.update');
    Route::post('/geocode', [ClientGeocodeController::class, 'search'])->name('geocode')->middleware('throttle:60,1');

    Route::get('/billing', [ClientBillingController::class, 'index'])->name('billing.index');
    Route::get('/billing/{billing}', [ClientBillingController::class, 'show'])->name('billing.show');

    Route::get('/collections', [ClientCollectionController::class, 'index'])->name('collections.index');

    Route::get('/other-services', [ClientOtherServiceController::class, 'billing'])->name('other-services.billing');
    Route::get('/other-services/collections', [ClientOtherServiceController::class, 'collections'])->name('other-services.collections');
    Route::get('/other-services/{otherService}/receipt', [ClientOtherServiceController::class, 'receipt'])->name('other-services.receipt');

    Route::get('/service-tracker', [ClientServiceTrackerController::class, 'index'])->name('service-tracker.index');
    Route::get('/service-tracker/concerns', [ClientServiceTrackerController::class, 'concerns'])->name('service-tracker.concerns');
    Route::post('/service-tracker/concerns', [ClientServiceTrackerController::class, 'storeConcern'])->name('service-tracker.concerns.store');

    Route::get('/documents', [ClientDistributionController::class, 'index'])->name('documents.index');
    Route::get('/documents/{document}/download', [ClientDistributionController::class, 'download'])->name('documents.download');
});

Route::get('/system/run-scheduler', function () {
    $token = request()->query('token');
    $expected = config('app.scheduler_secret');

    if (! $expected || ! hash_equals($expected, (string) $token)) {
        abort(403, 'Invalid token.');
    }

    Artisan::call('schedule:run');

    return response('ok', 200)->header('Content-Type', 'text/plain');
})->name('system.run-scheduler');