<?php

use App\Enums\UserRole;
use App\Http\Controllers\AissImportController;
use App\Http\Controllers\AreaController;
use App\Http\Controllers\BaBongkarController;
use App\Http\Controllers\BoqImportController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\BulkLopImportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataBoqController;
use App\Http\Controllers\DataLopController;
use App\Http\Controllers\DesignatorCategoryController;
use App\Http\Controllers\DesignatorController;
use App\Http\Controllers\DesignatorPriceController;
use App\Http\Controllers\DesignatorTypeController;
use App\Http\Controllers\EvidenceApprovalController;
use App\Http\Controllers\EvidenceController;
use App\Http\Controllers\ImportBatchController;
use App\Http\Controllers\IncidentMonitoringController;
use App\Http\Controllers\LopAssignmentController;
use App\Http\Controllers\LopController;
use App\Http\Controllers\LopImportController;
use App\Http\Controllers\LopNameFormatController;
use App\Http\Controllers\MasterDataController;
use App\Http\Controllers\MyApprovalController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\ProgramController;
use App\Http\Controllers\RegionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RequestLetterController;
use App\Http\Controllers\RevenueController;
use App\Http\Controllers\ServiceAreaController;
use App\Http\Controllers\TechnicianController;
use App\Http\Controllers\TechnicianWorkflowController;
use App\Http\Controllers\TicketSegmentMapController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserImportController;
use Illuminate\Support\Facades\Route;

require __DIR__.'/auth.php';

Route::middleware(['auth', 'role:TEKNISI'])->prefix('technician')->name('technician.')->group(function () {
    Route::get('/', [TechnicianController::class, 'dashboard'])->name('dashboard');
    Route::get('/inbox', [TechnicianController::class, 'inbox'])->name('inbox');
    Route::get('/projects/{qe_lop}', [TechnicianController::class, 'project'])->name('projects.show');
    Route::get('/projects/{qe_lop}/boq-review', [TechnicianController::class, 'boqReview'])->name('projects.boq-review');
    Route::post('/projects/{qe_lop}/pickup', [TechnicianWorkflowController::class, 'pickup'])->name('projects.pickup');
    Route::post('/projects/{qe_lop}/resume', [TechnicianWorkflowController::class, 'resume'])->name('projects.resume');
    Route::put('/projects/{qe_lop}/materials', [TechnicianWorkflowController::class, 'materials'])->name('projects.materials');
    Route::put('/projects/{qe_lop}/material-usage', [TechnicianWorkflowController::class, 'materialUsage'])->name('projects.material-usage');
    Route::put('/projects/{qe_lop}/optional-capture', [TechnicianWorkflowController::class, 'optionalCaptureChoice'])->name('projects.optional-capture');
    Route::delete('/projects/{qe_lop}/evidence/{evidence}', [TechnicianWorkflowController::class, 'deleteEvidence'])->name('projects.evidence.destroy');
    Route::put('/projects/{qe_lop}/location', [TechnicianWorkflowController::class, 'location'])->name('projects.location');
    Route::post('/projects/{qe_lop}/evidence', [TechnicianWorkflowController::class, 'evidence'])->name('projects.evidence');
    Route::post('/projects/{qe_lop}/evidence/file', [TechnicianWorkflowController::class, 'evidenceFile'])->name('projects.evidence.file');
    Route::put('/projects/{qe_lop}/evidence/{evidence}/replace', [TechnicianWorkflowController::class, 'replaceEvidence'])->name('projects.evidence.replace');
    Route::post('/projects/{qe_lop}/survey-complete', [TechnicianWorkflowController::class, 'completeSurvey'])->name('projects.survey-complete');
    Route::put('/projects/{qe_lop}/ba-bongkar', [BaBongkarController::class, 'store'])->name('projects.ba-bongkar');
    Route::post('/projects/{qe_lop}/submit', [TechnicianWorkflowController::class, 'submitApproval'])->name('projects.submit');
    Route::get('/notifications', [TechnicianController::class, 'notifications'])->name('notifications');
    Route::post('/notifications/read-all', [TechnicianController::class, 'readAllNotifications'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [TechnicianController::class, 'readNotification'])->name('notifications.read');
    Route::get('/profile', [TechnicianController::class, 'profile'])->name('profile');
});

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('dashboard');
Route::get('/dashboard/incident-coverage', [DashboardController::class, 'incidentCoverage'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('dashboard.incident-coverage');
Route::get('/dashboard/aiss-summary', [DashboardController::class, 'aissSummary'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('dashboard.aiss-summary');
Route::get('/dashboard/aiss-lops', [DashboardController::class, 'aissLops'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN', 'throttle:60,1'])
    ->name('dashboard.aiss-lops');
Route::get('/dashboard/aiss-lops/export', [DashboardController::class, 'exportAissLops'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN', 'throttle:6,1'])
    ->name('dashboard.aiss-lops.export');
Route::post('/dashboard/aiss-sync', [DashboardController::class, 'startAissSync'])
    ->middleware(['auth', 'role:SUPER_ADMIN', 'throttle:3,1'])
    ->name('dashboard.aiss-sync');
Route::get('/dashboard/aiss-sync/{batchUuid}/status', [DashboardController::class, 'aissSyncStatus'])
    ->whereUuid('batchUuid')
    ->middleware(['auth', 'role:SUPER_ADMIN', 'throttle:60,1'])
    ->name('dashboard.aiss-sync.status');
Route::get('/dashboard/monitoring-summary', [DashboardController::class, 'monitoringSummary'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('dashboard.monitoring-summary');
Route::get('/dashboard/matrix-lops', [DashboardController::class, 'matrixLops'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('dashboard.matrix-lops');
Route::get('/dashboard/monitoring-lops', [DashboardController::class, 'monitoringLops'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('dashboard.monitoring-lops');
Route::get('/dashboard/monitoring-activities/{lopId}', [DashboardController::class, 'monitoringActivities'])
    ->whereNumber('lopId')
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('dashboard.monitoring-activities');
Route::get('/revenue', [RevenueController::class, 'index'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('revenue.index');
Route::get('/incident-monitoring', [IncidentMonitoringController::class, 'index'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('incident-monitoring.index');
Route::get('/incident-monitoring/tickets', [IncidentMonitoringController::class, 'tickets'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('incident-monitoring.tickets');
Route::get('/incident-monitoring/exclusions', [IncidentMonitoringController::class, 'exclusions'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('incident-monitoring.exclusions');
Route::get('/incident-monitoring/exclusions/refresh', [IncidentMonitoringController::class, 'refreshExclusions'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN', 'throttle:6,1'])
    ->name('incident-monitoring.exclusions.refresh');
Route::get('/incident-monitoring/exclusions/detail', [IncidentMonitoringController::class, 'exclusionDetail'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('incident-monitoring.exclusions.detail');
Route::get('/incident-monitoring/tickets/exclude/bulk', [IncidentMonitoringController::class, 'bulkExclusions'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('incident-monitoring.bulk-exclusions');
Route::post('/incident-monitoring/tickets/exclude/bulk/preview', [IncidentMonitoringController::class, 'previewBulkExclusions'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('incident-monitoring.bulk-exclusions.preview');
Route::post('/incident-monitoring/tickets/exclude/bulk/apply', [IncidentMonitoringController::class, 'applyBulkExclusions'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('incident-monitoring.bulk-exclusions.apply');
Route::get('/incident-monitoring/tickets/download', [IncidentMonitoringController::class, 'download'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('incident-monitoring.tickets.download');
Route::post('/incident-monitoring/tickets/exclude', [IncidentMonitoringController::class, 'exclude'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('incident-monitoring.tickets.exclude');
Route::delete('/incident-monitoring/tickets/{incident}/unexclude', [IncidentMonitoringController::class, 'unexclude'])
    ->middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])
    ->name('incident-monitoring.tickets.unexclude');

Route::get('/', function () {
    if (request()->user()->hasRole(UserRole::TEKNISI)) {
        return redirect()->route('technician.dashboard');
    }

    if (request()->user()->hasRole(UserRole::SUPER_ADMIN, UserRole::ADMIN)) {
        return redirect()->route('dashboard');
    }

    return redirect()->route('lop.index');
})->middleware('auth');

Route::middleware('auth')->prefix('evidence-files')->name('evidence-files.')->group(function () {
    Route::get('/{evidence}', [EvidenceController::class, 'file'])->name('show');
    Route::get('/{evidence}/thumbnail', [EvidenceController::class, 'thumbnail'])->name('thumbnail');
});

Route::middleware(['auth', 'role:SUPER_ADMIN,ADMIN'])->group(function () {
    Route::post('/lop/{qe_lop}/request-letters', [RequestLetterController::class, 'store'])
        ->name('lop.request-letters.store');
    Route::delete('/lop/{qe_lop}/request-letters/{evidence}', [RequestLetterController::class, 'destroy'])
        ->name('lop.request-letters.destroy');

    Route::prefix('bulk-import')->name('bulk-import.')->group(function () {
        Route::get('/lop', [BulkLopImportController::class, 'index'])->name('lop.index');
        Route::post('/lop', [BulkLopImportController::class, 'store'])->name('lop.store');
        Route::get('/lop/template', [BulkLopImportController::class, 'template'])->name('lop.template');
        Route::get('/boq', [BoqImportController::class, 'index'])->name('boq.index');
        Route::post('/boq', [BoqImportController::class, 'store'])->name('boq.store');
        Route::get('/boq/template', [BoqImportController::class, 'template'])->name('boq.template');
        Route::get('/aiss', [AissImportController::class, 'index'])->name('aiss.index');
        Route::post('/aiss', [AissImportController::class, 'store'])->name('aiss.store');
    });

    Route::get('/import-results/{batch}', [ImportBatchController::class, 'show'])->name('imports.show');
    Route::get('/import-results/{batch}/status', [ImportBatchController::class, 'status'])->name('imports.status');

    Route::get('/master-data/lops', [DataLopController::class, 'index'])->name('data-lops.index');
    Route::get('/master-data/lops/export', [DataLopController::class, 'export'])->name('data-lops.export');
    Route::get('/master-data/lops/{qe_lop}/aiss-boq', [DataLopController::class, 'aissBoq'])->name('data-lops.aiss-boq');
    Route::post('/master-data/lops/{qe_lop}/insera', [DataLopController::class, 'storeInsera'])->name('data-lops.insera.store');
    Route::delete('/master-data/lops/{qe_lop}', [DataLopController::class, 'destroy'])->name('data-lops.destroy');
    Route::get('/master-data/boqs', [DataBoqController::class, 'index'])->name('data-boqs.index');
    Route::get('/master-data/boqs/export', [DataBoqController::class, 'export'])->name('data-boqs.export');
    Route::post('/master-data/boqs/lops/{qe_lop}/reset', [DataBoqController::class, 'reset'])->name('data-boqs.reset');
    Route::put('/master-data/boqs/reservations/{qe_lop}', [DataBoqController::class, 'updateReservation'])->name('data-boqs.reservations.update');
    Route::put('/master-data/boqs/{boq}', [DataBoqController::class, 'update'])->name('data-boqs.update');
    Route::delete('/master-data/boqs/{boq}', [DataBoqController::class, 'destroy'])->name('data-boqs.destroy');
});

Route::middleware(['auth'])->prefix('lop')->name('lop.')->group(function () {
    Route::get('/', [LopController::class, 'index'])->name('index');
    Route::get('/history', [LopController::class, 'history'])->name('history');
    Route::get('/my-approvals', [MyApprovalController::class, 'index'])->middleware('role:ADMIN')->name('my-approvals');
    Route::get('/create', [LopController::class, 'create'])->name('create');
    Route::get('/check-ihld', [LopController::class, 'checkIhld'])->middleware('role:SUPER_ADMIN,ADMIN')->name('check-ihld');
    Route::get('/ticket-lookup', [LopController::class, 'ticketLookup'])->name('ticket-lookup');
    Route::get('/manual-incident', [LopController::class, 'manualIncident'])->name('manual-incident');
    Route::get('/parse-datek', [LopController::class, 'parseDatek'])->name('parse-datek');
    Route::get('/import', [LopImportController::class, 'importForm'])->name('import.form');
    Route::post('/import/preview', [LopImportController::class, 'preview'])->name('import.preview');
    Route::post('/import/store', [LopImportController::class, 'store'])->name('import.store');
    Route::post('/', [LopController::class, 'store'])->name('store');
    Route::get('/{qe_lop}', [LopController::class, 'show'])->name('show');
    Route::get('/{qe_lop}/detail', [LopController::class, 'detail'])->name('detail');
    Route::get('/{qe_lop}/modal/{kind}', [LopController::class, 'modal'])->name('modal');
    Route::get('/{qe_lop}/evidence-archive', [LopController::class, 'downloadEvidenceArchive'])->name('evidence-archive');
    Route::get('/{qe_lop}/ba-bongkar', [BaBongkarController::class, 'download'])->name('ba-bongkar.download');
    Route::get('/{qe_lop}/edit', [LopController::class, 'edit'])->name('edit');
    Route::put('/{qe_lop}', [LopController::class, 'update'])->name('update');
    Route::post('/{qe_lop}/transition', [LopController::class, 'transitionStatus'])->name('transition');
    Route::post('/{qe_lop}/assign', [LopAssignmentController::class, 'store'])->name('assign');
    Route::delete('/{qe_lop}/assign', [LopAssignmentController::class, 'destroy'])->name('unassign');
    Route::post('/{qe_lop}/evidence', [EvidenceController::class, 'store'])->name('evidence.store');
    Route::delete('/{qe_lop}/evidence/{evidence}', [EvidenceController::class, 'destroy'])->name('evidence.destroy');
});

Route::middleware(['auth'])->prefix('program')->name('program.')->group(function () {
    Route::get('/{program}/lops/{qe_lop}/modal/{kind}', [ProgramController::class, 'modal'])->name('modal');
    Route::get('/', [ProgramController::class, 'index'])->name('index');
    Route::get('/{program}', [ProgramController::class, 'show'])->name('show');
});

Route::middleware(['auth'])->prefix('reports')->name('reports.')->group(function () {
    Route::get('/boq-actual', [ReportController::class, 'boqActual'])->name('boq-actual');
    Route::get('/boq-actual/export', [ReportController::class, 'boqActualExport'])->name('boq-actual.export');
    Route::get('/sisa-material', [ReportController::class, 'sisaMaterial'])->name('sisa-material');
    Route::get('/sisa-material/export', [ReportController::class, 'sisaMaterialExport'])->name('sisa-material.export');
    // Per-LOP: Plan dari snapshot import; Actual/Sisa dari reservasi dan qty aktual teknisi.
    Route::get('/lop/{qe_lop}/boq-plan', [ReportController::class, 'lopBoqPlan'])->name('lop.boq-plan');
    Route::get('/lop/{qe_lop}/boq-actual', [ReportController::class, 'lopBoqActual'])->name('lop.boq-actual');
    Route::get('/lop/{qe_lop}/boq-actual/export', [ReportController::class, 'lopBoqActualExport'])->name('lop.boq-actual.export');
    Route::get('/lop/{qe_lop}/sisa-material', [ReportController::class, 'lopSisaMaterial'])->name('lop.sisa-material');
    Route::get('/lop/{qe_lop}/sisa-material/export', [ReportController::class, 'lopSisaMaterialExport'])->name('lop.sisa-material.export');
});

Route::middleware(['auth'])->prefix('settings/lop-name-format')->name('lop-name-format.')->group(function () {
    Route::get('/', [LopNameFormatController::class, 'edit'])->name('edit');
    Route::put('/', [LopNameFormatController::class, 'update'])->name('update');
});

Route::middleware(['auth'])->prefix('users')->name('users.')->group(function () {
    Route::get('/', [UserController::class, 'index'])->name('index');
    Route::get('/create', [UserController::class, 'create'])->name('create');
    Route::post('/', [UserController::class, 'store'])->name('store');
    Route::post('/bulk-import', [UserImportController::class, 'store'])->name('imports.store');
    Route::get('/bulk-import/template', [UserImportController::class, 'template'])->name('imports.template');
    Route::get('/bulk-import/{batch}', [UserImportController::class, 'show'])->name('imports.show');
    Route::get('/bulk-import/{batch}/status', [UserImportController::class, 'status'])->name('imports.status');
    Route::post('/{id_user}/restore', [UserController::class, 'restore'])->name('restore');
    Route::get('/{user}', [UserController::class, 'show'])->name('show');
    Route::get('/{user}/edit', [UserController::class, 'edit'])->name('edit');
    Route::get('/{user}/edit-modal', [UserController::class, 'editModal'])->name('edit-modal');
    Route::put('/{user}', [UserController::class, 'update'])->name('update');
    Route::delete('/{user}', [UserController::class, 'destroy'])->name('destroy');
    Route::post('/{user}/activate', [UserController::class, 'activate'])->name('activate');
    Route::post('/{user}/deactivate', [UserController::class, 'deactivate'])->name('deactivate');
});

Route::middleware(['auth'])->prefix('designators')->name('designators.')->group(function () {
    Route::get('/', [DesignatorController::class, 'index'])->name('index');
    Route::get('/create', [DesignatorController::class, 'create'])->name('create');
    Route::post('/', [DesignatorController::class, 'store'])->name('store');
    Route::get('/import', [DesignatorController::class, 'importForm'])->name('import.form');
    Route::post('/import', [DesignatorController::class, 'import'])->name('import');
    Route::get('/{designator}/edit', [DesignatorController::class, 'edit'])->name('edit');
    Route::put('/{designator}', [DesignatorController::class, 'update'])->name('update');
    Route::delete('/{designator}', [DesignatorController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth'])->prefix('packages')->name('packages.')->group(function () {
    Route::get('/', [PackageController::class, 'index'])->name('index');
    Route::get('/create', [PackageController::class, 'create'])->name('create');
    Route::post('/', [PackageController::class, 'store'])->name('store');
    Route::get('/{package}/edit', [PackageController::class, 'edit'])->name('edit');
    Route::put('/{package}', [PackageController::class, 'update'])->name('update');
    Route::delete('/{package}', [PackageController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth'])->prefix('master-data')->name('master-data.')->group(function () {
    Route::get('/', [MasterDataController::class, 'index'])->name('index');
});

Route::middleware(['auth'])->prefix('areas')->name('areas.')->group(function () {
    Route::get('/', [AreaController::class, 'index'])->name('index');
    Route::get('/create', [AreaController::class, 'create'])->name('create');
    Route::post('/', [AreaController::class, 'store'])->name('store');
    Route::get('/{area}/edit', [AreaController::class, 'edit'])->name('edit');
    Route::put('/{area}', [AreaController::class, 'update'])->name('update');
    Route::delete('/{area}', [AreaController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth'])->prefix('regions')->name('regions.')->group(function () {
    Route::get('/', [RegionController::class, 'index'])->name('index');
    Route::get('/create', [RegionController::class, 'create'])->name('create');
    Route::post('/', [RegionController::class, 'store'])->name('store');
    Route::get('/{region}/edit', [RegionController::class, 'edit'])->name('edit');
    Route::put('/{region}', [RegionController::class, 'update'])->name('update');
    Route::delete('/{region}', [RegionController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth'])->prefix('branches')->name('branches.')->group(function () {
    Route::get('/', [BranchController::class, 'index'])->name('index');
    Route::get('/create', [BranchController::class, 'create'])->name('create');
    Route::post('/', [BranchController::class, 'store'])->name('store');
    Route::get('/{branch}/edit', [BranchController::class, 'edit'])->name('edit');
    Route::put('/{branch}', [BranchController::class, 'update'])->name('update');
    Route::delete('/{branch}', [BranchController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth'])->prefix('service-areas')->name('service-areas.')->group(function () {
    Route::get('/', [ServiceAreaController::class, 'index'])->name('index');
    Route::get('/create', [ServiceAreaController::class, 'create'])->name('create');
    Route::post('/', [ServiceAreaController::class, 'store'])->name('store');
    Route::get('/{service_area}/edit', [ServiceAreaController::class, 'edit'])->name('edit');
    Route::put('/{service_area}', [ServiceAreaController::class, 'update'])->name('update');
    Route::delete('/{service_area}', [ServiceAreaController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth'])->prefix('designator-categories')->name('designator-categories.')->group(function () {
    Route::get('/', [DesignatorCategoryController::class, 'index'])->name('index');
    Route::get('/create', [DesignatorCategoryController::class, 'create'])->name('create');
    Route::post('/', [DesignatorCategoryController::class, 'store'])->name('store');
    Route::get('/{designator_category}/edit', [DesignatorCategoryController::class, 'edit'])->name('edit');
    Route::put('/{designator_category}', [DesignatorCategoryController::class, 'update'])->name('update');
    Route::delete('/{designator_category}', [DesignatorCategoryController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth'])->prefix('designator-types')->name('designator-types.')->group(function () {
    Route::get('/', [DesignatorTypeController::class, 'index'])->name('index');
    Route::get('/create', [DesignatorTypeController::class, 'create'])->name('create');
    Route::post('/', [DesignatorTypeController::class, 'store'])->name('store');
    Route::get('/{designator_type}/edit', [DesignatorTypeController::class, 'edit'])->name('edit');
    Route::put('/{designator_type}', [DesignatorTypeController::class, 'update'])->name('update');
    Route::delete('/{designator_type}', [DesignatorTypeController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth'])->prefix('ticket-segment-maps')->name('ticket-segment-maps.')->group(function () {
    Route::get('/', [TicketSegmentMapController::class, 'index'])->name('index');
    Route::get('/create', [TicketSegmentMapController::class, 'create'])->name('create');
    Route::post('/', [TicketSegmentMapController::class, 'store'])->name('store');
    Route::get('/{ticket_segment_map}/edit', [TicketSegmentMapController::class, 'edit'])->name('edit');
    Route::put('/{ticket_segment_map}', [TicketSegmentMapController::class, 'update'])->name('update');
    Route::delete('/{ticket_segment_map}', [TicketSegmentMapController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth'])->prefix('designator-prices')->name('designator-prices.')->group(function () {
    Route::get('/', [DesignatorPriceController::class, 'index'])->name('index');
    Route::get('/create', [DesignatorPriceController::class, 'create'])->name('create');
    Route::post('/', [DesignatorPriceController::class, 'store'])->name('store');
    Route::get('/import', [DesignatorPriceController::class, 'importForm'])->name('import.form');
    Route::post('/import', [DesignatorPriceController::class, 'import'])->name('import');
    Route::get('/{designator_price}/edit', [DesignatorPriceController::class, 'edit'])->name('edit');
    Route::put('/{designator_price}', [DesignatorPriceController::class, 'update'])->name('update');
    Route::delete('/{designator_price}', [DesignatorPriceController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth'])->prefix('evidence-approval')->name('evidence-approval.')->group(function () {
    Route::get('/', [EvidenceApprovalController::class, 'index'])->name('index');
    Route::get('/lop/{qe_lop}', [EvidenceApprovalController::class, 'reviewLop'])->name('lop.review');
    Route::post('/lop/{qe_lop}/ba-bongkar/review', [BaBongkarController::class, 'review'])->name('ba-bongkar.review');
    Route::post('/lop/{qe_lop}/approve-group', [EvidenceApprovalController::class, 'approveGroup'])->name('lop.approve-group');
    Route::post('/lop/{qe_lop}/complete', [EvidenceApprovalController::class, 'completeReview'])->name('lop.complete');
    Route::get('/{evidence}', [EvidenceApprovalController::class, 'show'])->name('show');
    Route::get('/{evidence}/approve', [EvidenceApprovalController::class, 'approveLink'])->name('approve-link');
    Route::post('/{evidence}/approve', [EvidenceApprovalController::class, 'approve'])->name('approve');
    Route::post('/{evidence}/reject', [EvidenceApprovalController::class, 'reject'])->name('reject');
    Route::post('/{evidence}/reset', [EvidenceApprovalController::class, 'resetReview'])->name('reset');
});
