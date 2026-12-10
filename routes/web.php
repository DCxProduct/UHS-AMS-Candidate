<?php

use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\PhonePasswordResetController;
use App\Http\Controllers\DbSyncController;
use App\Http\Controllers\GuideBookController;
use BezhanSalleh\LanguageSwitch\Events\LocaleChanged;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AdminEntryPdfReviewController;
use App\Http\Controllers\ProtectedFileController;
use App\Filament\Admin\Resources\PaymentStatusLists\PaymentStatusListResource;
use App\Http\Middleware\CheckUserActive;
use Illuminate\Http\Request;

Route::get('/', function () {
    return redirect('/login');
});

Route::get('/language/toggle', function () {
    $currentLocale = LanguageSwitch::make()->getPreferredLocale();

    $nextLocale = $currentLocale === 'km' ? 'en' : 'km';

    session()->put('locale', $nextLocale);
    app()->setLocale($nextLocale);
    cookie()->queue(cookie()->forever('filament_language_switch_locale', $nextLocale));

    event(new LocaleChanged($nextLocale));

    return redirect()->to(url()->previous('/login'));
})->name('language.toggle');

Route::get('/language/{locale}', function (string $locale) {
    if (in_array($locale, ['en', 'km'], true)) {
        session()->put('locale', $locale);
        app()->setLocale($locale);
        cookie()->queue(cookie()->forever('filament_language_switch_locale', $locale));

        event(new LocaleChanged($locale));
    }

    return redirect()->to(url()->previous('/login'));
})->name('language.set');




Route::middleware(['web', 'auth'])->group(function () {
    foreach (['index' => '', 'create' => '/create'] as $page => $suffix) {
        Route::get('/unpaid-applications'.$suffix, function (Request $request) use ($page) {
            abort_unless($page === 'create' ? PaymentStatusListResource::canCreate() : PaymentStatusListResource::canViewAny(), 403);

            $parameters = $request->query();

            foreach (['filters', 'tableFilters'] as $key) {
                if (isset($parameters[$key]['candidate_payment_list_filters'])) {
                    $parameters[$key]['payment_status_list_filters'] ??= $parameters[$key]['candidate_payment_list_filters'];
                    unset($parameters[$key]['candidate_payment_list_filters']);
                }
            }

            return redirect()->to(PaymentStatusListResource::getUrl($page, $parameters, panel: 'app'), 301);
        })->middleware(CheckUserActive::class)
            ->name('filament.app.resources.unpaid-applications.'.$page);
    }

    Route::get('/protected/payment-slips/{payment}', [ProtectedFileController::class, 'paymentSlip'])
        ->name('protected.payment-slip');

    Route::get('/protected/custom-form-entries/{entry}/document-files/{fileIndex}', [ProtectedFileController::class, 'customFormEntryDocument'])
        ->whereNumber('fileIndex')
        ->name('protected.custom-form-entry-document');

    Route::get('/protected/custom-form-entries/{entry}/document-files/{fileIndex}/preview', [ProtectedFileController::class, 'customFormEntryDocumentPreview'])
        ->whereNumber('fileIndex')
        ->name('protected.custom-form-entry-document-preview');

    Route::get('/protected/custom-form-entries/{entry}/download-files', [ProtectedFileController::class, 'customFormEntryFilesZip'])
        ->name('protected.custom-form-entry-files-zip');

    Route::get('/protected/custom-form-entries/{entry}/files/{field}', [ProtectedFileController::class, 'customFormEntryFile'])
        ->where('field', '[A-Za-z0-9_.-]+')
        ->name('protected.custom-form-entry-file');

    Route::get('/admin/custom-form-entries/{entry}/pdf-review', [AdminEntryPdfReviewController::class, 'show'])
        ->name('admin.custom-form-entries.pdf-review');

    Route::get('/admin/custom-form-entries/{entry}/pdf-inline', [AdminEntryPdfReviewController::class, 'pdf'])
        ->name('admin.custom-form-entries.pdf-inline');

    Route::post('/admin/custom-form-entries/{entry}/approve', [AdminEntryPdfReviewController::class, 'approve'])
        ->name('admin.custom-form-entries.approve');

    Route::post('/admin/custom-form-entries/{entry}/reject', [AdminEntryPdfReviewController::class, 'reject'])
        ->name('admin.custom-form-entries.reject');
});
Route::post('/sync/run', [DbSyncController::class, 'sync'])
    ->name('sync.run')
    ->middleware('auth');

/*
|--------------------------------------------------------------------------
| Password Reset
|--------------------------------------------------------------------------
| Keep name student.* because your AppServiceProvider / old code may use:
| route('student.password.reset')
|--------------------------------------------------------------------------
*/
Route::middleware('guest')
    ->name('student.')
    ->group(function () {
        Route::get('/forgot-password', [PasswordResetController::class, 'showForgotPasswordForm'])
            ->name('password.request');

        Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])
            ->name('password.email')
            ->middleware('throttle:password-reset');

        Route::get('/reset-password/{token}', [PasswordResetController::class, 'showResetPasswordForm'])
            ->name('password.reset');

        Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])
            ->name('password.update')
            ->middleware('throttle:password-reset');


        Route::post('/forgot-password/phone', [PhonePasswordResetController::class, 'sendCode'])
            ->name('password.phone')
            ->middleware('throttle:password-reset');

        Route::get('/forgot-password/phone/verify', [PhonePasswordResetController::class, 'showVerifyForm'])
            ->name('password.phone.verify');

        Route::post('/forgot-password/phone/verify', [PhonePasswordResetController::class, 'resetPassword'])
            ->name('password.phone.update')
            ->middleware('throttle:password-reset');
    });

// Published system guides are available before signing in.
Route::prefix('system-guide-books')->name('system-guide-books.')->group(function () {
    Route::get('/', [GuideBookController::class, 'index'])->name('index');
    Route::get('/open', [GuideBookController::class, 'open'])->name('open');
    Route::get('/{guideBook}', [GuideBookController::class, 'show'])->whereNumber('guideBook')->name('show');
    Route::get('/{guideBook}/file', [GuideBookController::class, 'file'])->whereNumber('guideBook')->name('file');
});

Route::get('/guide-books', [\App\Http\Controllers\GuideBookController::class, 'index'])->name('guide-books.index');
Route::get('/guide-books/open', [\App\Http\Controllers\GuideBookController::class, 'open'])->name('guide-books.open');
Route::get('/guide-books/{guideBook}', [\App\Http\Controllers\GuideBookController::class, 'show'])->whereNumber('guideBook')->name('guide-books.show');
Route::get('/guide-books/{guideBook}/file', [\App\Http\Controllers\GuideBookController::class, 'file'])->whereNumber('guideBook')->name('guide-books.file');
Route::get('/guide-books-admin/{guideBook}/file', [\App\Http\Controllers\GuideBookController::class, 'preview'])->middleware('auth')->name('guide-books.preview');

// Candidate-only maintenance; system users retain their existing routes and workflows.
Route::prefix('candidate-maintenance')->name('candidate-maintenance.')->group(function () {
    Route::get('/', [\App\Http\Controllers\CandidateMaintenanceController::class, 'show'])->name('show');
    Route::get('/status', [\App\Http\Controllers\CandidateMaintenanceController::class, 'status'])->name('status');
    Route::get('/html', [\App\Http\Controllers\CandidateMaintenanceController::class, 'html'])->name('html');
    Route::get('/preview', [\App\Http\Controllers\CandidateMaintenanceController::class, 'preview'])->middleware('auth')->name('preview');
    Route::get('/preview-html', [\App\Http\Controllers\CandidateMaintenanceController::class, 'previewHtml'])->middleware('auth')->name('preview-html');
});
