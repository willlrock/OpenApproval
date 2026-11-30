<?php

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\DepartmentAdminController;
use App\Http\Controllers\Admin\FinanceController;
use App\Http\Controllers\Admin\ProjectAdminController;
use App\Http\Controllers\Admin\RegistrationAdminController;
use App\Http\Controllers\Admin\SignatureAdminController;
use App\Http\Controllers\Admin\SuppliersController;
use App\Http\Controllers\Admin\SupplyController;
use App\Http\Controllers\Admin\UserAdminController;
use App\Models\ApprovalRequest;
use Illuminate\Support\Facades\Route;

Route::post('/telegram/webhook', function (\SergiX44\Nutgram\Nutgram $bot) {
    $bot->run();

    return response()->noContent();
})->name('nutgram.webhook')->middleware(\App\Http\Middleware\VerifyTelegramWebhook::class)->withoutMiddleware([
    \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
    \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
]);

Route::get('/', function () {
    $user = auth()->user();
    if (! $user) {
        return redirect()->route('login');
    }

    if ($user->role === 'supplier') {
        return redirect()->route('supply.dashboard');
    }

    return redirect()->to($user->canViewApprovalDashboard() ? '/dashboard' : '/request-drafts');
})->name('home');

Route::get('verify/{id}/{hash}', function (int $id, string $hash) {
    $request = ApprovalRequest::withTrashed()->findOrFail($id);

    $response = inertia('Verify', [
        'request' => app(\App\Services\DocumentPublication::class)->publicSnapshot($request, $hash),
        'verified' => true,
    ])->toResponse(request());
    $response->headers->add([
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow',
    ]);

    return $response;
})->name('verify');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::controller(\App\Http\Controllers\ManagementDraftController::class)->group(function () {
        Route::get('management-drafts/create', 'create')->name('management-drafts.create');
        Route::post('management-drafts', 'store')->middleware('throttle:30,1,management-drafts.store:')->name('management-drafts.store');
        Route::post('management-drafts/{id}/preview', 'preview')->middleware('throttle:5,1,management-drafts.preview:')->name('management-drafts.preview');
        Route::get('management-drafts/{id}/preview', 'previewFile')->name('management-drafts.preview-file');
        Route::get('management-templates/{kind}', 'template')->name('management-drafts.template');
        Route::get('management-submissions/{id}/document', 'document')->name('management-drafts.document');
    });
    Route::controller(\App\Http\Controllers\RequestDraftController::class)->group(function () {
        Route::get('request-drafts', 'index')->name('request-drafts.index');
        Route::post('request-drafts', 'store')->middleware('throttle:30,1,request-drafts.store:')->name('request-drafts.store');
        Route::delete('request-drafts/{id}', 'destroy')->name('request-drafts.destroy');
        Route::post('request-submissions/{id}/revise', 'revise')->name('request-submissions.revise');
        Route::get('request-drafts/{id}', 'edit')->name('request-drafts.edit');
        Route::get('request-drafts/{id}/suppliers', 'suppliers')->middleware('throttle:120,1,request-drafts.suppliers:')->name('request-drafts.suppliers');
        Route::get('request-drafts/{id}/project-options', 'projectOptions')->middleware('throttle:120,1,request-drafts.project-options:')->name('request-drafts.project-options');
        Route::put('request-drafts/{id}', 'update')->name('request-drafts.update');
        Route::post('request-drafts/{id}/submit', 'submit')->middleware('throttle:20,1,request-drafts.submit:')->name('request-drafts.submit');
        Route::post('request-drafts/{id}/files', 'upload')->middleware('throttle:30,1,request-drafts.upload:')->name('request-drafts.upload');
        Route::get('request-drafts/{id}/files/{fileId}', 'file')->name('request-drafts.file');
        Route::delete('request-drafts/{id}/files/{fileId}', 'removeFile')->name('request-drafts.remove-file');
        Route::post('request-drafts/{id}/files/{fileId}/analyze', 'analyze')->middleware('throttle:5,1,request-drafts.analyze:')->name('request-drafts.analyze');
        Route::post('request-drafts/{id}/files/{fileId}/import-items', 'importItems')->middleware('throttle:5,1,request-drafts.import-items:')->name('request-drafts.import-items');
        Route::get('request-submissions/{id}', 'show')->name('request-submissions.show');
        Route::get('request-submissions/{id}/files/{fileId}', 'submittedFile')->name('request-submissions.file');
        Route::post('request-submissions/{id}/copy', 'copy')->middleware('throttle:20,1,request-submissions.copy:')->name('request-submissions.copy');
    });

    Route::get('requests/{id}/attachments/{fileId}', [\App\Http\Controllers\RequestFilesController::class, 'attachment'])->name('requests.attachment');
    Route::get('requests/{id}/protocol', [\App\Http\Controllers\RequestFilesController::class, 'protocol'])->name('requests.protocol');
    Route::get('requests/{id}/tranches/{trancheId}/proof', [\App\Http\Controllers\RequestFilesController::class, 'proof'])->name('requests.proof');
    Route::post('requests/{id}/tranches/{trancheId}/cash-handover', \App\Http\Controllers\CashHandoverController::class)->name('requests.cash-handover');

    Route::get('requests/{id}/history/{version}/files/{fileId}', [\App\Http\Controllers\RequestRevisionController::class, 'file'])->name('requests.history-file');
    Route::get('requests/{id}/history/proofs/{eventId}', [\App\Http\Controllers\RequestRevisionController::class, 'proof'])->name('requests.history-proof');
    Route::get('requests/{id}/history/documents/{publicationId}', [\App\Http\Controllers\RequestRevisionController::class, 'document'])->name('requests.history-document');
    Route::post('requests/{id}/history/documents/{publicationId}/revoke', [\App\Http\Controllers\RequestRevisionController::class, 'revokeDocument'])->name('requests.history-document.revoke');
    Route::controller(\App\Http\Controllers\ApprovalRouteRecoveryController::class)->group(function () {
        Route::get('requests/{id}/approval-route', 'edit')->name('requests.approval-route.edit');
        Route::put('requests/{id}/approval-route', 'save')->name('requests.approval-route.save');
        Route::post('requests/{id}/approval-route/submit', 'submit')->name('requests.approval-route.submit');
    });

    Route::get('requests/{id}/history', [\App\Http\Controllers\RequestRevisionController::class, 'history'])->name('requests.history');
    Route::post('requests/{id}/request-changes', [\App\Http\Controllers\RequestRevisionController::class, 'requestChanges'])->name('requests.request-changes');

    // ─── Дашборд + Заявки (все роли с доступом к панели + точечный allowlist) ──
    Route::middleware('approval.dashboard')->group(function () {
        Route::get('dashboard', [\App\Http\Controllers\DashboardController::class, 'dashboard'])->name('dashboard');
        Route::get('dashboard/requests', [AdminController::class, 'requests'])->name('requests');
        Route::get('dashboard/my-requests', [AdminController::class, 'myRequests'])->name('my-requests');
        Route::get('dashboard/my-approvals', [AdminController::class, 'myApprovals'])->name('my-approvals');
        Route::get('dashboard/requests/{id}', [AdminController::class, 'requestDetail'])->name('requests.detail');
        Route::post('dashboard/requests/{id}/approve', [AdminController::class, 'approveRequestWeb'])->name('requests.approve');
        Route::post('dashboard/requests/{id}/reject', [AdminController::class, 'rejectRequestWeb'])->name('requests.reject');
        Route::post('dashboard/requests/{id}/add-approver', [AdminController::class, 'addApproverWeb'])->name('requests.add-approver');
        Route::delete('dashboard/requests/{id}', [AdminController::class, 'deleteRequestWeb'])->name('requests.delete');
        Route::get('dashboard/requests/{id}/export-items', [AdminController::class, 'exportRequestItems'])->name('requests.export-items');
        // Старый адрес вложения сохранён для ранее выданных ссылок; обслуживает тот же контроллер, что и requests.attachment.
        Route::get('dashboard/requests/{id}/attachments/{fileId}/download', [\App\Http\Controllers\RequestFilesController::class, 'attachment'])->name('requests.attachment.download');
        Route::get('dashboard/requests/{id}/document-preview', [AdminController::class, 'downloadManagementDocumentPreview'])->name('requests.document.preview');
        Route::get('dashboard/requests/{id}/document-final', [AdminController::class, 'downloadManagementDocumentFinal'])->name('requests.document.final');
    });

    // ─── Финансовый кабинет (казначей + бухгалтер + admins) ──────────────
    Route::middleware('role:superadmin,admin,accountant,treasurer')->group(function () {
        Route::get('finance/requests', [FinanceController::class, 'requests'])->name('finance.requests');
        Route::get('finance/tranches/export', [FinanceController::class, 'exportTranches'])->middleware('throttle:10,1,finance.tranches-export:')->name('finance.tranches.export');
        Route::get('finance/requests/{id}', [FinanceController::class, 'requestDetail'])->name('finance.requests.detail');
        Route::put('finance/requests/{requestId}/tranches/{trancheId}', [FinanceController::class, 'updateTranche'])->name('finance.tranches.update');
    });

    // ─── Поставщики (superadmin + admin + supplier) ───────────────────────
    Route::middleware('role:superadmin,admin,supplier')->group(function () {
        Route::get('dashboard/suppliers', [SuppliersController::class, 'index'])->name('suppliers');
        Route::post('dashboard/suppliers', [SuppliersController::class, 'store'])->name('suppliers.store');
        Route::put('dashboard/suppliers/{id}', [SuppliersController::class, 'update'])->name('suppliers.update');
        Route::delete('dashboard/suppliers/{id}', [SuppliersController::class, 'destroy'])->name('suppliers.destroy');
        Route::post('dashboard/suppliers/import', [SuppliersController::class, 'importExcel'])->middleware('throttle:5,1,suppliers.import-preview:')->name('suppliers.import');
        Route::post('dashboard/suppliers/import/confirm', [SuppliersController::class, 'confirmImport'])->middleware('throttle:20,1,suppliers.import-confirm:')->name('suppliers.import-confirm');
        Route::post('dashboard/requests/{requestId}/attach-supplier', [SuppliersController::class, 'attachToRequest'])->name('suppliers.attach');
    });

    Route::middleware('role:superadmin')->group(function () {
        Route::get('dashboard/infrastructure/{section}', [\App\Http\Controllers\Admin\InfrastructureSettingsController::class, 'edit'])
            ->whereIn('section', ['logging', 'remote'])->name('infrastructure.edit');
        Route::put('dashboard/infrastructure/{section}', [\App\Http\Controllers\Admin\InfrastructureSettingsController::class, 'update'])
            ->whereIn('section', ['logging', 'remote'])->middleware('throttle:10,1,infrastructure.update:')->name('infrastructure.update');
        Route::post('dashboard/infrastructure/logging/test', [\App\Http\Controllers\Admin\InfrastructureSettingsController::class, 'testSentry'])
            ->middleware('throttle:3,1,infrastructure.sentry-test:')->name('infrastructure.sentry-test');
        Route::post('dashboard/infrastructure/remote/check', [\App\Http\Controllers\Admin\InfrastructureSettingsController::class, 'check'])
            ->middleware('throttle:3,1,infrastructure.check:')->name('infrastructure.check');
        Route::get('dashboard/telegram', [\App\Http\Controllers\Admin\TelegramSettingsController::class, 'edit'])->name('telegram-settings.edit');
        Route::put('dashboard/telegram', [\App\Http\Controllers\Admin\TelegramSettingsController::class, 'update'])->middleware('throttle:10,1,telegram-settings.update:')->name('telegram-settings.update');
        Route::post('dashboard/telegram/test', [\App\Http\Controllers\Admin\TelegramSettingsController::class, 'test'])->middleware('throttle:3,1,telegram-settings.test:')->name('telegram-settings.test');
        Route::get('dashboard/backups', [\App\Http\Controllers\Admin\BackupSettingsController::class, 'edit'])->name('backups.edit');
        Route::put('dashboard/backups', [\App\Http\Controllers\Admin\BackupSettingsController::class, 'update'])->middleware('throttle:10,1,backups.update:')->name('backups.update');
    });

    // ─── Управление (только Финансовый директор + Суперадмин) ─────────────
    Route::middleware('role:superadmin,admin')->group(function () {
        Route::get('dashboard/users', [UserAdminController::class, 'users'])->name('users');
        Route::post('dashboard/users', [UserAdminController::class, 'storeUser'])->name('users.store');
        Route::put('dashboard/users/{id}', [UserAdminController::class, 'updateUser'])->name('users.update');
        Route::patch('dashboard/users/{id}/name', [UserAdminController::class, 'updateName'])->name('users.name.update');
        Route::patch('dashboard/users/{id}/activation', [UserAdminController::class, 'updateActivation'])->name('users.activation');
        Route::get('dashboard/users/{id}/signature', [SignatureAdminController::class, 'show'])->name('users.signature.show');
        Route::post('dashboard/users/{id}/signature', [SignatureAdminController::class, 'uploadSignature'])->name('users.signature.upload');
        Route::delete('dashboard/users/{id}/signature', [SignatureAdminController::class, 'deleteSignature'])->name('users.signature.delete');
        Route::get('dashboard/registrations', [RegistrationAdminController::class, 'registrations'])->name('registrations');
        Route::post('dashboard/registrations/{id}/approve', [RegistrationAdminController::class, 'approveRegistration'])->name('registrations.approve');
        Route::post('dashboard/registrations/{id}/reject', [RegistrationAdminController::class, 'rejectRegistration'])->name('registrations.reject');
        Route::get('dashboard/departments', [DepartmentAdminController::class, 'departments'])->name('departments');
        Route::post('dashboard/departments', [DepartmentAdminController::class, 'storeDepartment'])->name('departments.store');
        Route::put('dashboard/departments/{id}', [DepartmentAdminController::class, 'updateDepartment'])->name('departments.update');
        Route::delete('dashboard/departments/{id}', [DepartmentAdminController::class, 'deleteDepartment'])->name('departments.delete');
        Route::get('dashboard/projects', [ProjectAdminController::class, 'projects'])->name('projects');
        Route::post('dashboard/projects', [ProjectAdminController::class, 'storeProject'])->name('projects.store');
        Route::put('dashboard/projects/{id}', [ProjectAdminController::class, 'updateProject'])->name('projects.update');
        Route::delete('dashboard/projects/{id}', [ProjectAdminController::class, 'deleteProject'])->name('projects.delete');
        Route::post('dashboard/requests/{id}/restore', [AdminController::class, 'restoreRequestWeb'])->name('requests.restore');
        Route::get('dashboard/logs', [AdminController::class, 'logs'])->name('logs');
        Route::get('dashboard/broadcasts', [\App\Http\Controllers\Admin\BroadcastAdminController::class, 'index'])->name('broadcasts.index');
        Route::post('dashboard/broadcasts', [\App\Http\Controllers\Admin\BroadcastAdminController::class, 'store'])->middleware('throttle:5,1,broadcasts.store:')->name('broadcasts.store');
        Route::get('dashboard/system-logs', \App\Http\Controllers\Admin\SystemLogsController::class)->name('system-logs');
    });

    Route::get('supply/approvers', [SupplyController::class, 'approvers'])->middleware('role:supplier,superadmin,admin,approver,treasurer')->name('supply.approvers');

    // ─── Директор снабжения + Суперадмин ─────────────────────────────────
    Route::middleware('role:supplier,superadmin')->group(function () {
        Route::get('supply', [SupplyController::class, 'dashboard'])->name('supply.dashboard');
        Route::get('supply/requests', [SupplyController::class, 'requests'])->name('supply.requests');
        Route::get('supply/requests/{id}', [SupplyController::class, 'requestDetail'])->name('supply.requests.detail');
        Route::put('supply/requests/{requestId}/items/{itemId}', [SupplyController::class, 'updateItemQuantity'])->name('supply.items.update');
        Route::post('supply/requests/{id}/convert', [SupplyController::class, 'convert'])->name('supply.requests.convert');
        Route::post('supply/requests/{id}/cancel', [SupplyController::class, 'cancel'])->name('supply.requests.cancel');
        Route::post('supply/requests/{id}/delivery', [SupplyController::class, 'recordDelivery'])->name('supply.requests.delivery');
        Route::get('supply/requests/{id}/export-items', [SupplyController::class, 'exportRequestItems'])->name('supply.requests.export-items');
        Route::get('supply/suppliers/search', [SupplyController::class, 'searchSuppliers'])->name('supply.suppliers.search');
        Route::post('supply/suppliers', [SupplyController::class, 'storeSupplier'])->name('supply.suppliers.store');
    });
});

require __DIR__.'/settings.php';
