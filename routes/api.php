<?php

// controllers
use App\Enums\ServiceAbility;
use App\Http\Controllers\AcademicYearPromotionController;
use App\Http\Controllers\Admission\AdmissionConversionBatchController;
use App\Http\Controllers\Admission\AdmissionCycleController;
use App\Http\Controllers\Admission\AdmissionIntakeSettingsController;
use App\Http\Controllers\Admission\FirstGradeGroupsController;
use App\Http\Controllers\Admission\PreEnrollmentController;
use App\Http\Controllers\Admission\PreEnrollmentExportController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceSettingsController;
use App\Http\Controllers\Bells\BellAudioController;
use App\Http\Controllers\Bells\BellKioskController;
use App\Http\Controllers\Bells\BellScheduleController;
use App\Http\Controllers\Auth\ChangePasswordController;
use App\Http\Controllers\Content\EventController;
use App\Http\Controllers\Content\GalleryController;
use App\Http\Controllers\Content\IdentityBannerController;
use App\Http\Controllers\Content\LegalDocumentController;
use App\Http\Controllers\Content\MediaUploadController;
use App\Http\Controllers\Export\ExportTemplateController;
use App\Http\Controllers\Export\StudentExportController;
use App\Http\Controllers\FirstGradeGroupAssignmentController;
use App\Http\Controllers\FirstGradeWorkshopAssignmentController;
use App\Http\Controllers\GeneralAttendanceController;
use App\Http\Controllers\NewIntakeController;
use App\Http\Controllers\Nfc\NfcAgentController;
use App\Http\Controllers\Nfc\NfcAssignmentController;
use App\Http\Controllers\Nfc\NfcCredentialController;
use App\Http\Controllers\Nfc\NfcReaderSlotController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Schedules\ScheduleController;
use App\Http\Controllers\Schedules\ScheduleImportController;
use App\Http\Controllers\Schedules\SubjectController;
// enums
use App\Http\Controllers\School\AcademicYearController;
use App\Http\Controllers\School\ReEnrollmentApplicationController;
use App\Http\Controllers\School\ReEnrollmentPeriodController;
use App\Http\Controllers\GuardianLinkageReportController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\StudentCredentialPrintingController;
use App\Http\Controllers\Print\CardTemplateController;
use App\Http\Controllers\Print\CredentialPrintController;
use App\Http\Controllers\Print\CredentialReprintRequestController;
use App\Http\Controllers\Print\CredentialSheetController;
use App\Http\Controllers\Guardians\GuardianPhotoController;
use App\Http\Controllers\Print\PersonCredentialPrintController;
use App\Http\Controllers\Print\PrintAgentController;
use App\Http\Controllers\Print\PrintJobController;
use App\Http\Controllers\Print\Zc300AgentDownloadController;
use App\Http\Controllers\People\PersonPhotoFileController;
use App\Http\Controllers\Staff\StaffController;
use App\Http\Controllers\Staff\StaffPhotoController;
use App\Http\Controllers\students\GradeLevelController;
use App\Http\Controllers\Access\AccountActivationController;
use App\Http\Controllers\Access\ProfileAccessInviteController;
use App\Http\Controllers\Access\ProfileAccessLinkController;
use App\Http\Controllers\Schedules\ClassGroupClassController;
use App\Http\Controllers\Teachers\TeacherClassController;
use App\Http\Controllers\Teachers\TeacherController;
use App\Http\Controllers\Teachers\TeacherPhotoController;
use App\Http\Controllers\students\PrivateImageController;
use App\Http\Controllers\TelegramController;
use App\Http\Controllers\User\UserPreferencesController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WorkshopController;
use App\Http\Controllers\WorkshopOfferingController;
// resources
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Routes
 * ___________________________________________________________________________
 */
Route::prefix('notifications')->middleware(['auth:sanctum', 'verified'])->group(function () {
    Route::get('/', [NotificationController::class, 'index']);
    Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
    Route::patch('/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/read-all', [NotificationController::class, 'markAllAsRead']);
});

Route::middleware(['auth:sanctum', 'verified'])->get('/user', function (Request $request) {
    $user = $request->user();
    $user->load('roles.permissions', 'permissions', 'profile.teacher', 'profile.staff', 'preference');

    return new UserResource($user);
});

Route::middleware(['auth:sanctum', 'verified'])->patch('/user/preferences', [UserPreferencesController::class, 'update']);

/**
 * Current User
 * ___________________________________________________________________________
 */
Route::prefix('current-user')->group(function () {
    Route::post('/change-password', [ChangePasswordController::class, 'changePassword']);
})->middleware('auth:sanctum', 'verified');

/**
 * Attendance
 * ___________________________________________________________________________
 */
Route::group(['middleware' => ['auth:sanctum', 'verified']], function () {
    Route::get('/all-students', [StudentController::class, 'index']);
    Route::get('/class/{schoolClassId}/date/{date}', [AttendanceController::class, 'getClassAttendance']);
    Route::post('/record', [AttendanceController::class, 'recordAttendance']);
    Route::post('/record-batch', [AttendanceController::class, 'recordAttendanceBatch']);
    Route::get('/schedules', [ScheduleController::class, 'index']);
    Route::get('/schedules/edit-options', [ScheduleController::class, 'editOptions']);
    Route::post('/schedules', [ScheduleController::class, 'store']);
    Route::patch('/schedules/{schedule}', [ScheduleController::class, 'update']);
    Route::delete('/schedules/{schedule}', [ScheduleController::class, 'destroy']);
    Route::post('/schedules/publish', [ScheduleController::class, 'publish']);
    Route::post('/schedules/import', [ScheduleImportController::class, 'store']);

    Route::get('/bell-schedules', [BellScheduleController::class, 'show']);
    Route::put('/bell-schedules', [BellScheduleController::class, 'update']);
    Route::post('/bell-schedules/suggest', [BellScheduleController::class, 'suggest']);
    Route::get('/bell-audio', [BellAudioController::class, 'index']);
    Route::post('/bell-audio', [BellAudioController::class, 'store']);
    Route::delete('/bell-audio/{bellAudio}', [BellAudioController::class, 'destroy'])
        ->whereNumber('bellAudio');
    Route::get('/bell-audio/{bellAudio}/stream', [BellAudioController::class, 'stream'])
        ->whereNumber('bellAudio');
    Route::get('/bell-kiosk/today', [BellKioskController::class, 'today']);

    Route::get('/class-groups/{classGroup}/classes', [ClassGroupClassController::class, 'index'])
        ->whereNumber('classGroup');
    Route::put('/class-groups/{classGroup}/classes', [ClassGroupClassController::class, 'sync'])
        ->whereNumber('classGroup');

    Route::get('/subjects', [SubjectController::class, 'index']);
    Route::post('/subjects', [SubjectController::class, 'store']);
    Route::patch('/subjects/{subject}', [SubjectController::class, 'update']);
    Route::delete('/subjects/{subject}', [SubjectController::class, 'destroy']);
});

/**
 * NFC Reader
 * ___________________________________________________________________________
 */
Route::prefix('reader')->group(function () {
    Route::post('/read-event', [NfcCredentialController::class, 'read'])
        ->middleware([
            'auth:sanctum',
            'service.token:'.ServiceAbility::NFC_READER->value,
        ]);

    Route::middleware([
        'auth:sanctum',
        'verified',
        'permission:manage nfc readings',
    ])->group(function () {
        Route::get('/status', [NfcCredentialController::class, 'readerStatus']);
        Route::get('/slots', [NfcReaderSlotController::class, 'index']);
        Route::get('/config', [NfcReaderSlotController::class, 'config']);
        Route::patch('/slots/{slot}', [NfcReaderSlotController::class, 'update']);
        Route::patch('/slots/{slot}/arm', [NfcReaderSlotController::class, 'arm']);
        Route::post('/slots/{slot}/start-pairing', [NfcReaderSlotController::class, 'startPairing']);
        Route::post('/slots/cancel-pairing', [NfcReaderSlotController::class, 'cancelPairing']);
        Route::post('/slots/arm-all', [NfcReaderSlotController::class, 'armAll']);
    });
});

/**
 * ZC300 print agent (service token) + admin print jobs
 * ___________________________________________________________________________
 */
Route::prefix('agent')->middleware([
    'auth:sanctum',
    'service.token:'.ServiceAbility::PRINT_AGENT->value,
])->group(function () {
    Route::post('/print/heartbeat', [PrintAgentController::class, 'heartbeat']);
    Route::get('/print-jobs/stats', [PrintAgentController::class, 'queueStats']);
    Route::get('/print-jobs/next', [PrintAgentController::class, 'next']);
    Route::post('/print-jobs/{printJob}/claim', [PrintAgentController::class, 'claim']);
    Route::post('/print-jobs/{printJob}/complete', [PrintAgentController::class, 'complete']);
    Route::post('/print-jobs/{printJob}/fail', [PrintAgentController::class, 'fail']);
    Route::get('/print-jobs/{printJob}/assets/front', [PrintAgentController::class, 'frontAsset']);
    Route::get('/print-jobs/{printJob}/assets/back', [PrintAgentController::class, 'backAsset']);

    Route::get('/nfc-jobs/next', [NfcAgentController::class, 'next']);
    Route::post('/nfc-jobs/{nfcAssignment}/progress', [NfcAgentController::class, 'progress']);
    Route::post('/nfc-jobs/{nfcAssignment}/complete', [NfcAgentController::class, 'complete']);
    Route::post('/nfc-jobs/{nfcAssignment}/fail', [NfcAgentController::class, 'fail']);
});

/**
 * Print Jobs
 * ___________________________________________________________________________
 */
Route::middleware(['auth:sanctum', 'verified'])->group(function () {
    Route::get('/print-jobs', [PrintJobController::class, 'index'])
        ->middleware('permission:view students|print credentials');
    Route::get('/print-jobs/latest-by-students', [PrintJobController::class, 'latestByStudents'])
        ->middleware('permission:view students|print credentials');
    Route::get('/print-jobs/preview', [PrintJobController::class, 'preview'])
        ->middleware('permission:view students|print credentials');
    Route::get('/print-jobs/queue', [PrintJobController::class, 'queue'])
        ->middleware('permission:view students|print credentials');
    Route::post('/print-jobs/resolve', [PrintJobController::class, 'resolve'])
        ->middleware('permission:view students|print credentials');
    Route::post('/print-jobs/cancel-queue', [PrintJobController::class, 'cancelQueue'])
        ->middleware('permission:edit students|print credentials');
    Route::post('/print-jobs/resume', [PrintJobController::class, 'resume'])
        ->middleware('permission:edit students|print credentials');
    Route::post('/print-jobs', [PrintJobController::class, 'store'])
        ->middleware('permission:edit students');
    Route::get('/print-jobs/{printJob}', [PrintJobController::class, 'show'])
        ->middleware('permission:view students|print credentials');
    Route::post('/print-jobs/{printJob}/cancel', [PrintJobController::class, 'cancel'])
        ->middleware('permission:edit students|print credentials');
    Route::get('/print-agent/status', [PrintJobController::class, 'agentStatus'])
        ->middleware('permission:view students|print credentials');

    Route::get('/nfc-assignments/active', [NfcAssignmentController::class, 'active'])
        ->middleware('permission:view students');
    Route::get('/nfc-assignments/latest-by-students', [NfcAssignmentController::class, 'latestByStudents'])
        ->middleware('permission:view students');
    Route::post('/nfc-assignments', [NfcAssignmentController::class, 'store'])
        ->middleware('permission:edit students');
    Route::get('/nfc-assignments/{nfcAssignment}', [NfcAssignmentController::class, 'show'])
        ->middleware('permission:view students');
    Route::post('/nfc-assignments/{nfcAssignment}/cancel', [NfcAssignmentController::class, 'cancel'])
        ->middleware('permission:edit students');
    Route::post('/print-agent/token', [PrintJobController::class, 'issueAgentToken'])
        ->middleware('role:admin');

    /**
     * Credential Prints
     * ___________________________________________________________________________
     */
    Route::get('/credential-prints', [CredentialPrintController::class, 'index'])
        ->middleware('permission:view students|print credentials');
    Route::get('/credential-prints/pending', [CredentialPrintController::class, 'pending'])
        ->middleware('permission:view students|print credentials');
    Route::get('/credential-prints/latest-by-students', [CredentialPrintController::class, 'latestByStudents'])
        ->middleware('permission:view students|print credentials');
    Route::get('/credential-prints/latest-by-profiles', [CredentialPrintController::class, 'latestByProfiles'])
        ->middleware('permission:view students|print credentials');
    Route::get('/credential-prints/batches/{batchUuid}', [CredentialPrintController::class, 'batch'])
        ->middleware('permission:view students|print credentials');
    Route::post('/credential-prints', [CredentialPrintController::class, 'store'])
        ->middleware('permission:edit students');
    Route::post('/credential-prints/enqueue', [CredentialPrintController::class, 'enqueue'])
        ->middleware('permission:edit students|print credentials');
    Route::post('/credential-prints/discard', [CredentialPrintController::class, 'discard'])
        ->middleware('permission:edit students|print credentials');
    Route::post('/credential-prints/mark-side', [CredentialPrintController::class, 'markSide'])
        ->middleware('permission:edit students|print credentials');
    Route::get('/credential-prints/people', [PersonCredentialPrintController::class, 'index'])
        ->middleware('permission:print credentials');
    Route::post('/credential-prints/people', [PersonCredentialPrintController::class, 'store'])
        ->middleware('permission:print credentials');
    Route::post('/credential-sheets/jobs', [CredentialSheetController::class, 'store'])
        ->middleware('permission:view students|print credentials');
    Route::get('/credential-sheets/jobs/{uuid}', [CredentialSheetController::class, 'show'])
        ->middleware('permission:view students|print credentials');
    Route::post('/credential-sheets/jobs/{uuid}/cancel', [CredentialSheetController::class, 'cancel'])
        ->middleware('permission:view students|print credentials');
    /** @deprecated Prefer async /credential-sheets/jobs */
    Route::post('/credential-sheets/render', [CredentialSheetController::class, 'render'])
        ->middleware('permission:view students|print credentials');

    Route::prefix('credential-reprint-requests')->group(function () {
        $viewers = 'permission:request credential reprints|approve credential reprints|register credential payments|edit students';
        Route::get('/', [CredentialReprintRequestController::class, 'index'])->middleware($viewers);
        Route::get('/summary', [CredentialReprintRequestController::class, 'summary'])->middleware($viewers);
        Route::get('/students', [CredentialReprintRequestController::class, 'students'])->middleware($viewers);
        Route::post('/', [CredentialReprintRequestController::class, 'store'])
            ->middleware('permission:request credential reprints|approve credential reprints|edit students');
        Route::post('/{reprintRequest}/approve', [CredentialReprintRequestController::class, 'approve'])
            ->middleware('permission:approve credential reprints');
        Route::post('/{reprintRequest}/reject', [CredentialReprintRequestController::class, 'reject'])
            ->middleware('permission:approve credential reprints');
        Route::post('/{reprintRequest}/payment', [CredentialReprintRequestController::class, 'registerPayment'])
            ->middleware('permission:register credential payments');
        Route::post('/{reprintRequest}/cancel', [CredentialReprintRequestController::class, 'cancel'])
            ->middleware('permission:request credential reprints|approve credential reprints');
    });

    Route::get('/card-templates', [CardTemplateController::class, 'index'])
        ->middleware('permission:view students|print credentials');
    Route::post('/card-templates', [CardTemplateController::class, 'store'])
        ->middleware('permission:edit students');
    Route::get('/card-templates/{template}', [CardTemplateController::class, 'show'])
        ->middleware('permission:view students|print credentials');
    Route::put('/card-templates/{template}', [CardTemplateController::class, 'update'])
        ->middleware('permission:edit students');
    Route::delete('/card-templates/{template}', [CardTemplateController::class, 'destroy'])
        ->middleware('permission:edit students');
    Route::post('/card-templates/{template}/background', [CardTemplateController::class, 'uploadBackground'])
        ->middleware('permission:edit students');
    Route::delete('/card-templates/{template}/background', [CardTemplateController::class, 'deleteBackground'])
        ->middleware('permission:edit students');
    Route::get('/card-templates/{template}/background', [CardTemplateController::class, 'background'])
        ->middleware('permission:view students|print credentials');
    Route::post('/card-templates/{template}/assets', [CardTemplateController::class, 'uploadAsset'])
        ->middleware('permission:edit students');
    Route::get('/card-templates/{template}/assets/{filename}', [CardTemplateController::class, 'asset'])
        ->middleware('permission:view students|print credentials');

    Route::get('/downloads/zc300-agent/latest', [Zc300AgentDownloadController::class, 'latest'])
        ->middleware('permission:view students');
    Route::get('/downloads/zc300-agent/file', [Zc300AgentDownloadController::class, 'file'])
        ->middleware('permission:view students');
});

/**
 * Attendance (school-wide / NFC)
 * ___________________________________________________________________________
 */
Route::prefix('attendance')->middleware(['auth:sanctum', 'verified'])->group(function () {
    Route::middleware('permission:view general attendance')->group(function () {
        Route::get('/daily', [GeneralAttendanceController::class, 'daily']);
        Route::get('/daily-statuses', [GeneralAttendanceController::class, 'dailyStatuses']);
        Route::get('/all-attendances', [GeneralAttendanceController::class, 'index']);
        Route::get('/settings', [AttendanceSettingsController::class, 'show']);
    });

    Route::put('/settings', [AttendanceSettingsController::class, 'update'])
        ->middleware('permission:edit general attendance');

    // Used by live panels (fallback) and viewers
    Route::get('/last-attendance', [GeneralAttendanceController::class, 'getLastAttendance'])
        ->middleware('permission:view general attendance|manage nfc readings');

    // Live panels feed
    Route::get('/recent-readings', [GeneralAttendanceController::class, 'recentReadings'])
        ->middleware('permission:manage nfc readings');
});

Route::post('/telegram/webhook', [TelegramController::class, 'webhook']);

Route::get('/workshops', [WorkshopController::class, 'index'])
    ->middleware(['auth:sanctum', 'verified']);

Route::middleware(['auth:sanctum', 'verified'])->prefix('new-intakes')->group(function () {
    Route::get('/options', [NewIntakeController::class, 'options']);
    Route::get('/students', [NewIntakeController::class, 'search']);
    Route::post('/', [NewIntakeController::class, 'store']);
});

Route::get('/workshop-offerings', [WorkshopOfferingController::class, 'index'])
    ->middleware(['auth:sanctum', 'verified']);
Route::put('/workshop-offerings', [WorkshopOfferingController::class, 'upsert'])
    ->middleware(['auth:sanctum', 'verified']);
Route::post('/workshops/bulk-gh', [WorkshopController::class, 'bulkGh'])
    ->middleware(['auth:sanctum', 'verified']);

/**
 * Admission Settings Routes
 * ___________________________________________________________________________
 */
Route::prefix('admissions')->group(function () {

    // public routes
    Route::get('/status', [AdmissionCycleController::class, 'status']);

    Route::get('/sibling-placement-options', [PreEnrollmentController::class, 'siblingPlacementOptions'])
        ->middleware('throttle:30,1');

    Route::post('/pre-enrollment', [PreEnrollmentController::class, 'store'])
        ->middleware(['throttle:5,1', 'admissions.active']);

    Route::get('/public/folio/{folio}/pdf', [PreEnrollmentController::class, 'downloadPdf'])
        ->name('folio.pdf')
        ->middleware('signed');

    Route::prefix('cycles')->group(function () {
        Route::get('/', [AdmissionCycleController::class, 'index']);
        Route::post('/', [AdmissionCycleController::class, 'store']);
        Route::patch('/{cycle}/activate', [AdmissionCycleController::class, 'activate']);
        Route::patch('/{cycle}/close', [AdmissionCycleController::class, 'close']);
        Route::patch('/{cycle}/reopen', [AdmissionCycleController::class, 'reopen']);
        Route::delete('/{cycle}', [AdmissionCycleController::class, 'destroy']);
    })->middleware('auth:sanctum', 'verified');

    Route::prefix('pre-enrollments')->group(function () {
        Route::post('/', [PreEnrollmentController::class, 'storeByAdmin']);
        Route::get('/', [PreEnrollmentController::class, 'index']);
        Route::get('/export', [PreEnrollmentExportController::class, 'export']);
        Route::post('/bulk-initial-review', [PreEnrollmentController::class, 'bulkInitialReview']);
        Route::get('/{preEnrollment}', [PreEnrollmentController::class, 'show']);
        Route::patch('/{preEnrollment}', [PreEnrollmentController::class, 'update']);
        Route::put('/{preEnrollment}/siblings', [PreEnrollmentController::class, 'linkSiblings']);
        Route::patch('/{preEnrollment}/process', [PreEnrollmentController::class, 'updateProcess']);
        Route::post('/{preEnrollment}/initial-review', [PreEnrollmentController::class, 'initialReview']);
        Route::post('/{preEnrollment}/convert-student', [PreEnrollmentController::class, 'convertToStudent'])
            ->missing(fn () => response()->json([
                'success' => false,
                'error_code' => 'pre_enrollment_not_found',
                'message' => __('admissions.to_student.pre_enrollment_not_found'),
            ], 404));
        Route::post('/{preEnrollment}/resent-pdf-folio', [PreEnrollmentController::class, 'resentPdfFolio']);
    })->middleware('auth:sanctum', 'verified');

    Route::prefix('conversion-batches')
        ->middleware(['auth:sanctum', 'verified'])
        ->group(function () {
            Route::post('/', [AdmissionConversionBatchController::class, 'store']);
            Route::get('/{batch}', [AdmissionConversionBatchController::class, 'show']);
            Route::post('/{batch}/retry-failed', [AdmissionConversionBatchController::class, 'retryFailed']);
        });

    Route::prefix('intake-settings')
        ->middleware(['auth:sanctum', 'verified'])
        ->group(function () {
            Route::get('/', [AdmissionIntakeSettingsController::class, 'show']);
            Route::put('/', [AdmissionIntakeSettingsController::class, 'update']);
        });

    Route::get('/academic-years/{academicYear}/first-grade-groups', [FirstGradeGroupsController::class, 'index'])
        ->middleware(['auth:sanctum', 'verified']);

    Route::prefix('enrollments')->middleware(['auth:sanctum', 'verified'])->group(function () {
        Route::post('/first-grade-group-assignment', [FirstGradeGroupAssignmentController::class, 'assign']);
        Route::post('/first-grade-workshop-assignment', [FirstGradeWorkshopAssignmentController::class, 'assign']);
    });
});

/**
 * Academic years / annual processes
 */
Route::prefix('academic-years')
    ->middleware(['auth:sanctum', 'verified'])
    ->group(function () {

        Route::get('/', [AcademicYearController::class, 'index'])
            ->middleware('permission:view academic years|manage re-enrollment|manage admission cycles');
        Route::post('/', [AcademicYearController::class, 'store'])
            ->middleware('permission:create academic years');
        // Edit disabled for now — closed in controller.
        Route::patch('/{academicYear}', [AcademicYearController::class, 'update'])
            ->middleware('permission:create academic years');
        Route::patch('/{academicYear}/activate', [AcademicYearController::class, 'activate'])
            ->middleware('permission:create academic years');
        Route::post('/{academicYear}/generate-groups', [AcademicYearController::class, 'generateGroups'])
            ->middleware('permission:create academic years');
        Route::delete('/{academicYear}', [AcademicYearController::class, 'destroy'])
            ->middleware('permission:delete academic years');
        Route::post('/promote', [AcademicYearPromotionController::class, 'promote'])
            ->middleware('permission:manage admission cycles|manage re-enrollment');
    });

/**
 * School — Re-enrollment process
 */
Route::prefix('school/re-enrollment')
    ->middleware(['auth:sanctum', 'verified', 'permission:manage re-enrollment'])
    ->group(function () {
        Route::get('/periods', [ReEnrollmentPeriodController::class, 'index']);
        Route::post('/periods', [ReEnrollmentPeriodController::class, 'store']);
        Route::get('/periods/{period}', [ReEnrollmentPeriodController::class, 'show']);
        Route::patch('/periods/{period}', [ReEnrollmentPeriodController::class, 'update']);
        Route::patch('/periods/{period}/open', [ReEnrollmentPeriodController::class, 'open']);
        Route::patch('/periods/{period}/close', [ReEnrollmentPeriodController::class, 'close']);
        Route::get('/periods/{period}/dashboard', [ReEnrollmentPeriodController::class, 'dashboard']);
        Route::get('/periods/{period}/history', [ReEnrollmentPeriodController::class, 'history']);
        Route::post('/periods/{period}/advance-step', [ReEnrollmentPeriodController::class, 'advanceStep']);
        Route::post('/periods/{period}/promote', [ReEnrollmentPeriodController::class, 'promote']);
        Route::post('/periods/{period}/sync-applications', [ReEnrollmentPeriodController::class, 'syncApplications']);
        Route::post('/periods/{period}/finalize', [ReEnrollmentPeriodController::class, 'finalize']);

        Route::get('/periods/{period}/applications', [ReEnrollmentApplicationController::class, 'index']);
        Route::post('/periods/{period}/applications/bulk-validate', [ReEnrollmentApplicationController::class, 'bulkValidate']);
        Route::post('/periods/{period}/applications/bulk-decide', [ReEnrollmentApplicationController::class, 'bulkDecide']);
        Route::post('/periods/{period}/applications/{application}/confirm-presence', [ReEnrollmentApplicationController::class, 'confirmPresence']);
        Route::post('/periods/{period}/applications/{application}/confirm-dropout', [ReEnrollmentApplicationController::class, 'confirmDropout']);
        Route::patch('/periods/{period}/applications/{application}', [ReEnrollmentApplicationController::class, 'update']);
    });

/**
 * Announcements (Notices)
 * ___________________________________________________________________________
 */
Route::prefix('announcements')->group(function () {
    // Public endpoints
    Route::get('/', [AnnouncementController::class, 'index']);
    Route::get('/{announcement}', [AnnouncementController::class, 'show']);

    // Management endpoints (authenticated + permission)
    Route::middleware(['auth:sanctum', 'verified', 'permission:create announcements'])->group(function () {
        Route::post('/', [AnnouncementController::class, 'store']);
        Route::patch('/{announcement}', [AnnouncementController::class, 'update']);
        Route::delete('/{announcement}', [AnnouncementController::class, 'destroy']);
    });
});

/**
 * Content media (shared uploads for announcements, galleries, events, identity banners)
 * ___________________________________________________________________________
 */
Route::prefix('content')
    ->middleware(['auth:sanctum', 'verified', 'permission:create announcements|create galleries|create events|create identity banners|create legal documents'])
    ->group(function () {
        Route::post('/media', [MediaUploadController::class, 'store']);
        Route::post('/pdf', [MediaUploadController::class, 'storePdf'])
            ->middleware('permission:create legal documents');
    });

/**
 * Galleries (photo albums)
 * ___________________________________________________________________________
 */
Route::prefix('galleries')->group(function () {
    // Public endpoints
    Route::get('/', [GalleryController::class, 'index']);
    Route::get('/{gallery}', [GalleryController::class, 'show']);

    // Management endpoints (authenticated + permission)
    Route::middleware(['auth:sanctum', 'verified', 'permission:create galleries'])->group(function () {
        Route::post('/', [GalleryController::class, 'store']);
        Route::patch('/{gallery}', [GalleryController::class, 'update']);
        Route::delete('/{gallery}', [GalleryController::class, 'destroy']);
    });
});

/**
 * Events (school calendar + /eventos)
 * ___________________________________________________________________________
 */
Route::prefix('events')->group(function () {
    // Public endpoints
    Route::get('/', [EventController::class, 'index']);
    Route::get('/{event}', [EventController::class, 'show']);

    // Management endpoints (authenticated + permission)
    Route::middleware(['auth:sanctum', 'verified', 'permission:create events'])->group(function () {
        Route::post('/', [EventController::class, 'store']);
        Route::patch('/{event}', [EventController::class, 'update']);
        Route::delete('/{event}', [EventController::class, 'destroy']);
    });
});

/**
 * Identity banners (home #identidad carousel)
 * ___________________________________________________________________________
 */
Route::prefix('identity-banners')->group(function () {
    Route::get('/', [IdentityBannerController::class, 'index']);
    Route::get('/{identityBanner}', [IdentityBannerController::class, 'show']);

    Route::middleware(['auth:sanctum', 'verified', 'permission:create identity banners'])->group(function () {
        Route::post('/', [IdentityBannerController::class, 'store']);
        Route::patch('/{identityBanner}', [IdentityBannerController::class, 'update']);
        Route::delete('/{identityBanner}', [IdentityBannerController::class, 'destroy']);
    });
});

/**
 * Legal documents (privacy, school rules, internal student-photos notice)
 * ___________________________________________________________________________
 */
Route::prefix('legal-documents')->group(function () {
    Route::get('/', [LegalDocumentController::class, 'index']);
    Route::get('/{type}/file', [LegalDocumentController::class, 'file'])
        ->middleware('throttle:60,1');
    Route::get('/{type}', [LegalDocumentController::class, 'show']);

    Route::middleware(['auth:sanctum', 'verified', 'permission:create legal documents'])->group(function () {
        Route::put('/{type}', [LegalDocumentController::class, 'upsert']);
    });

    Route::middleware(['auth:sanctum', 'verified', 'permission:delete legal documents'])->group(function () {
        Route::delete('/{type}', [LegalDocumentController::class, 'destroy']);
    });
});

/**
 * User Management Routes
 * ___________________________________________________________________________
 */
Route::prefix('users')->middleware('auth:sanctum', 'verified')->group(function () {
    Route::get('/', [UserController::class, 'index'])
        ->middleware('permission:view users');

    Route::get('/{user}', [UserController::class, 'show'])
        ->middleware('permission:view users');

    Route::patch('/{user}', [UserController::class, 'update'])
        ->middleware('permission:edit users');

    Route::delete('/{user}', [UserController::class, 'destroy'])
        ->middleware('permission:delete users');

    Route::post('/{user}/change-password', [UserController::class, 'changePassword'])
        ->middleware('permission:edit users');

    Route::post('/{user}/resend-verification', [UserController::class, 'resendVerification'])
        ->middleware('permission:edit users');
});

/**
 * Roles and Permissions
 * ___________________________________________________________________________
 */
Route::middleware('auth:sanctum', 'verified')->group(function () {
    Route::get('/roles', [UserController::class, 'roles']);
    Route::get('/permissions', [UserController::class, 'permissions']);
});

/**
 * Export templates (user-owned Excel templates)
 */
Route::prefix('export-templates')->middleware(['auth:sanctum', 'verified', 'permission:manage export templates'])->group(function () {
    Route::get('/', [ExportTemplateController::class, 'index']);
    Route::post('/', [ExportTemplateController::class, 'store']);
    Route::patch('/{exportTemplate}/default', [ExportTemplateController::class, 'setDefault']);
    Route::delete('/{exportTemplate}', [ExportTemplateController::class, 'destroy']);
});

Route::middleware(['auth:sanctum', 'verified'])->group(function () {
    Route::get('/guardians/{guardian}/linkage-report.pdf', [GuardianLinkageReportController::class, 'pdf'])
        ->whereNumber('guardian')
        ->middleware('permission:view students|edit students');
    Route::get('/profiles/{profile}/linkage-report.pdf', [GuardianLinkageReportController::class, 'pdfForProfile'])
        ->whereNumber('profile')
        ->middleware('permission:view students|edit students');
});

/**
 * student management
 */
Route::prefix('students')->middleware('auth:sanctum', 'verified')->group(function () {

    Route::get('/list', [StudentController::class, 'listByContext'])
        ->middleware('permission:view students');

    Route::get('/grades', [GradeLevelController::class, 'index'])
        ->middleware('permission:view students|print credentials');

    Route::get('/academic-years', [StudentController::class, 'academicYears'])
        ->middleware('permission:view students|print credentials');

    Route::get('/search', [StudentController::class, 'search'])
        ->middleware('permission:edit students|edit pre-enrollments|edit admission enrollment');

    Route::get('/grades/{grade_id}', [StudentController::class, 'getStudentsByGrade']);

    Route::post('/export-with-template', [StudentExportController::class, 'exportWithTemplate'])
        ->middleware('permission:view students');

    Route::post('/export-csv', [StudentExportController::class, 'exportCsv'])
        ->middleware('permission:view students');

    Route::post('/export-rows', [StudentExportController::class, 'exportRows'])
        ->middleware('permission:view students');

    Route::prefix('credentials')->group(function () {
        Route::get('grades/{grade}/class-groups', [StudentCredentialPrintingController::class, 'classGroupsForGrade'])
            ->whereNumber('grade')
            ->middleware('permission:view students|print credentials');
        Route::get('class-groups/{classGroup}/rows', [StudentCredentialPrintingController::class, 'rows'])
            ->middleware('permission:view students');
        Route::get('class-groups/{classGroup}/export', [StudentCredentialPrintingController::class, 'exportExcel'])
            ->middleware('permission:view students');
        Route::get('class-groups/{classGroup}/photos-zip', [StudentCredentialPrintingController::class, 'photosZip'])
            ->middleware('permission:view students');
        Route::patch('{student}/tracking', [StudentCredentialPrintingController::class, 'updateTracking'])
            ->whereNumber('student')
            ->middleware('permission:edit students');
    });

    Route::get('/', [StudentController::class, 'index'])
        ->middleware('permission:view students');

    Route::get('/{student}', [StudentController::class, 'show'])
        ->middleware('permission:view students');

    Route::put('/{student}/workshop', [WorkshopController::class, 'assignToStudent']);

    Route::patch('/{student}', [StudentController::class, 'update'])
        ->middleware('permission:edit students');

    Route::get('/{student}/siblings', [StudentController::class, 'siblings'])
        ->whereNumber('student')
        ->middleware('permission:view students');

    Route::post('/{student}/siblings', [StudentController::class, 'storeSibling'])
        ->whereNumber('student')
        ->middleware('permission:edit students');

    Route::delete('/{student}/siblings/{sibling}', [StudentController::class, 'destroySibling'])
        ->whereNumber('student')
        ->whereNumber('sibling')
        ->middleware('permission:edit students');

    Route::get('/{student}/sibling-guardians', [StudentController::class, 'siblingGuardians'])
        ->whereNumber('student')
        ->middleware('permission:view students');

    Route::post('/{student}/guardians', [StudentController::class, 'storeGuardian'])
        ->whereNumber('student')
        ->middleware('permission:edit students');

    Route::post('/{student}/guardians/attach', [StudentController::class, 'attachGuardian'])
        ->whereNumber('student')
        ->middleware('permission:edit students');

    Route::post('/{student}/guardians/merge-by-curp', [StudentController::class, 'mergeGuardian'])
        ->whereNumber('student')
        ->middleware('permission:edit students');

    Route::patch('/{student}/guardians/{guardian}', [StudentController::class, 'updateGuardian'])
        ->whereNumber('student')
        ->whereNumber('guardian')
        ->middleware('permission:edit students');

    Route::delete('/{student}/guardians/{guardian}', [StudentController::class, 'destroyGuardian'])
        ->whereNumber('student')
        ->whereNumber('guardian')
        ->middleware('permission:edit students');

    Route::delete('/{student}', [StudentController::class, 'destroy'])
        ->middleware('permission:delete students');

    Route::post('/{student}/change-password', [StudentController::class, 'changePassword'])
        ->middleware('permission:edit students');

    Route::post('/{student}/resend-verification', [StudentController::class, 'resendVerification'])
        ->middleware('permission:edit students');

    Route::get('/{student}/photo-history', [StudentController::class, 'photoHistory'])
        ->whereNumber('student')
        ->middleware('permission:view student photos');

    Route::get('/{student}/photo-status', [StudentController::class, 'photoStatus'])
        ->middleware('permission:view student photos|manage student photos');

    Route::post('/{student}/photo', [StudentController::class, 'uploadPhoto'])
        ->middleware('permission:manage student photos');
});

Route::prefix('teachers')->middleware('auth:sanctum', 'verified')->group(function () {
    Route::get('/', [TeacherController::class, 'index'])
        ->middleware('permission:view teachers');
    Route::post('/', [TeacherController::class, 'store'])
        ->middleware('permission:create teachers');
    Route::get('/classes/options', [TeacherClassController::class, 'options'])
        ->middleware('permission:view teachers|edit teachers');
    Route::get('/{teacher}', [TeacherController::class, 'show'])
        ->whereNumber('teacher')
        ->middleware('permission:view teachers');
    Route::patch('/{teacher}', [TeacherController::class, 'update'])
        ->whereNumber('teacher')
        ->middleware('permission:edit teachers');
    Route::patch('/{teacher}/status', [TeacherController::class, 'status'])
        ->whereNumber('teacher')
        ->middleware('permission:delete teachers');
    Route::get('/{teacher}/classes', [TeacherClassController::class, 'index'])
        ->whereNumber('teacher')
        ->middleware('permission:view teachers|edit teachers|import schedules|view all schedules');
    Route::put('/{teacher}/classes', [TeacherClassController::class, 'sync'])
        ->whereNumber('teacher')
        ->middleware('permission:edit teachers');
    Route::get('/{teacher}/photo-history', [TeacherPhotoController::class, 'history'])
        ->whereNumber('teacher')
        ->middleware('permission:view teachers');
    Route::post('/{teacher}/photo', [TeacherPhotoController::class, 'upload'])
        ->whereNumber('teacher')
        ->middleware('permission:edit teachers');
    Route::post('/{teacher}/access-invite', [ProfileAccessInviteController::class, 'storeTeacher'])
        ->whereNumber('teacher')
        ->middleware('permission:invite teacher accounts');
    Route::delete('/{teacher}/access-invite', [ProfileAccessInviteController::class, 'destroyTeacher'])
        ->whereNumber('teacher')
        ->middleware('permission:invite teacher accounts');
    Route::get('/{teacher}/access-link-match', [ProfileAccessLinkController::class, 'matchTeacher'])
        ->whereNumber('teacher')
        ->middleware('permission:invite teacher accounts');
    Route::post('/{teacher}/access-link', [ProfileAccessLinkController::class, 'linkTeacher'])
        ->whereNumber('teacher')
        ->middleware('permission:invite teacher accounts');
});

Route::prefix('staff')->middleware('auth:sanctum', 'verified')->group(function () {
    Route::get('/', [StaffController::class, 'index'])
        ->middleware('permission:view staff');
    Route::post('/', [StaffController::class, 'store'])
        ->middleware('permission:create staff');
    Route::get('/{staff}', [StaffController::class, 'show'])
        ->whereNumber('staff')
        ->middleware('permission:view staff');
    Route::patch('/{staff}', [StaffController::class, 'update'])
        ->whereNumber('staff')
        ->middleware('permission:edit staff');
    Route::patch('/{staff}/status', [StaffController::class, 'status'])
        ->whereNumber('staff')
        ->middleware('permission:delete staff');
    Route::get('/{staff}/photo-history', [StaffPhotoController::class, 'history'])
        ->whereNumber('staff')
        ->middleware('permission:view staff');
    Route::post('/{staff}/photo', [StaffPhotoController::class, 'upload'])
        ->whereNumber('staff')
        ->middleware('permission:edit staff');
    Route::post('/{staff}/access-invite', [ProfileAccessInviteController::class, 'storeStaff'])
        ->whereNumber('staff')
        ->middleware('permission:invite staff accounts');
    Route::delete('/{staff}/access-invite', [ProfileAccessInviteController::class, 'destroyStaff'])
        ->whereNumber('staff')
        ->middleware('permission:invite staff accounts');
    Route::get('/{staff}/access-link-match', [ProfileAccessLinkController::class, 'matchStaff'])
        ->whereNumber('staff')
        ->middleware('permission:invite staff accounts');
    Route::post('/{staff}/access-link', [ProfileAccessLinkController::class, 'linkStaff'])
        ->whereNumber('staff')
        ->middleware('permission:invite staff accounts');
});

Route::prefix('access-invites')->middleware('throttle:10,1')->group(function () {
    Route::get('/{token}', [ProfileAccessInviteController::class, 'show'])
        ->where('token', '[A-Za-z0-9_-]+');
    Route::post('/{token}/accept', [ProfileAccessInviteController::class, 'accept'])
        ->where('token', '[A-Za-z0-9_-]+');
});

Route::prefix('account-activations')->middleware('throttle:10,1')->group(function () {
    Route::get('/{token}', [AccountActivationController::class, 'show'])
        ->where('token', '[A-Za-z0-9_-]+');
    Route::post('/{token}/accept', [AccountActivationController::class, 'accept'])
        ->where('token', '[A-Za-z0-9_-]+');
});

Route::prefix('guardians')->middleware('auth:sanctum', 'verified')->group(function () {
    Route::get('/{guardian}/photo-history', [GuardianPhotoController::class, 'history'])
        ->whereNumber('guardian')
        ->middleware('permission:view students');
    Route::post('/{guardian}/photo', [GuardianPhotoController::class, 'upload'])
        ->whereNumber('guardian')
        ->middleware('permission:edit students');
});

Route::get('/private-image/{id}', [PrivateImageController::class, 'showById'])
    ->whereNumber('id')
    ->middleware('signed')
    ->name('private.image');

Route::get('/private-image/{kind}/{id}', [PersonPhotoFileController::class, 'show'])
    ->whereIn('kind', ['teachers', 'staff', 'guardians'])
    ->whereNumber('id')
    ->middleware('signed')
    ->name('private.person-image');

Route::get('/credential-sheets/jobs/{uuid}/cards/{holderId}/{side}', [CredentialSheetController::class, 'asset'])
    ->whereUuid('uuid')
    ->whereNumber('holderId')
    ->whereIn('side', ['front', 'back'])
    ->middleware('signed')
    ->name('credential-sheets.asset');

require __DIR__.'/service.php';
