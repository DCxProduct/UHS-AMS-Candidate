<?php

namespace App\Providers;

use App\Support\ResetPasswordEmail;
use App\Models\CandidateExitStatistic;
use App\Models\CandidateList;
use App\Models\CandidateEntranceStatistic;
use App\Models\CandidateSubmitPopupSetting;
use App\Models\ClosingDate;
use App\Models\DegreeLevel;
use App\Models\ExamResult;
use App\Models\ExchangeRate;
use App\Models\ExitExamResult;
use App\Models\GeoLocation;
use App\Models\Major;
use App\Models\MessagingSetting;
use App\Models\Payment;
use App\Models\PaymentType;
use App\Models\Role;
use App\Models\RoleType;
use App\Models\SystemUser;
use App\Models\PaymentStatusList;
use App\Models\User;
use App\Models\UserType;
use App\Observers\AuditLogObserver;
use App\Observers\CustomFormEntryStatisticsObserver;
use App\Support\AdminRolePermissions;
use App\Support\FilamentActionPermissions;
use App\Support\NotificationLanguage;
use App\Support\SidebarMenuUrls;
use App\Support\WorkflowStageMessages;
use App\Support\WorkflowButtonColors;
use App\Support\WorkflowConfigurationUsage;
use App\Support\WorkflowSubmissionMessages;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Chanthoeun\FilamentDocumentBuilder\Models\DocumentTemplate;
use Filament\Notifications\Notification;
use Filament\Support\Facades\FilamentColor;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(\Filament\Auth\Http\Responses\Contracts\LogoutResponse::class, \App\Http\Responses\LogoutResponse::class);
        $this->app->scoped(WorkflowButtonColors::class);
        $this->app->scoped(WorkflowConfigurationUsage::class);
        $this->app->scoped(\App\Support\SidebarNavigation::class);
        $this->app->scoped(SidebarMenuUrls::class);
        $this->app->scoped(\Filament\Navigation\NavigationManager::class, \App\Support\SidebarNavigationManager::class);
    }

    public function boot(): void
    {

        FilamentColor::register(WorkflowButtonColors::palettes());

        MessagingSetting::applyToConfig();

        TextColumn::configureUsing(static function (TextColumn $column): void {
            $column->forceSearchCaseInsensitive();
        });

        AdminRolePermissions::register();
        FilamentActionPermissions::sync();

        $this->registerAuditLogging();


        Gate::before(function ($user, string $ability): ?bool {
            if (! $user instanceof User) {
                return null;
            }

            if ($user->hasEffectiveRole('admin')) {
                return true;
            }

            return null;
        });

        // Forgot-password requests per IP address (email link, SMS code, new password).
        RateLimiter::for('password-reset', fn (Request $request): Limit => Limit::perMinute(20)->by((string) $request->ip()));

        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            return route('student.password.reset', [
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ]);
        });


        ResetPassword::toMailUsing(fn (User $user, string $token) => ResetPasswordEmail::build(
            $user,
            call_user_func(ResetPassword::$createUrlCallback, $user, $token),
        ));

        CustomForm::creating(function (CustomForm $form): void {
            if (blank($form->allowed_roles)) {
                $form->allowed_roles = json_encode([
                    'student',
                    'admin',
                ], JSON_UNESCAPED_UNICODE);
            }
        });

        CustomForm::saving(function (CustomForm $form): void {
            if (blank($form->allowed_roles)) {
                $form->allowed_roles = json_encode([
                    'student',
                    'admin',
                ], JSON_UNESCAPED_UNICODE);
            }
        });

        /*
        |--------------------------------------------------------------------------
        | Auto save owner when student submits dynamic form
        |--------------------------------------------------------------------------
        */
        CustomFormEntry::creating(function (CustomFormEntry $entry): void {
            if (! auth()->check()) {
                return;
            }

            $userId = auth()->id();

            if (Schema::hasColumn('custom_form_entries', 'created_by') && blank($entry->created_by)) {
                $entry->created_by = $userId;
            }

            if (Schema::hasColumn('custom_form_entries', 'user_id') && blank($entry->user_id)) {
                $entry->user_id = $userId;
            }

            if (Schema::hasColumn('custom_form_entries', 'created_by_id') && blank($entry->created_by_id)) {
                $entry->created_by_id = $userId;
            }

            if (Schema::hasColumn('custom_form_entries', 'review_status') && blank($entry->review_status)) {
                $entry->review_status = 'pending';
            }
        });

        CustomFormEntry::observe(CustomFormEntryStatisticsObserver::class);

        /*
        |--------------------------------------------------------------------------
        | Notify admin when student submits Enrollment
        |--------------------------------------------------------------------------
        */
        CustomFormEntry::created(function (CustomFormEntry $entry): void {
            if (WorkflowStageMessages::hasConfiguredWorkflow($entry)) {
                WorkflowSubmissionMessages::notify($entry);
                WorkflowStageMessages::notifyResponsibleRole($entry);

                return;
            }

            $this->notifyAdminsWhenStudentSubmitEnrollment($entry);
        });

        CustomFormEntry::updated(function (CustomFormEntry $entry): void {
            if ($entry->wasChanged('review_status')
                && strtolower(trim((string) $entry->getRawOriginal('review_status'))) === 'draft'
                && strtolower(trim((string) $entry->review_status)) === 'pending') {
                WorkflowSubmissionMessages::notify($entry);
            }
        });

        LanguageSwitch::configureUsing(function (LanguageSwitch $switch) {
            $switch
                ->locales([
                    'en',
                    'km',
                ])
                ->labels([
                    'en' => 'English',
                    'km' => 'ខ្មែរ',
                ])
                ->flags([
                    'en' => 'https://flagcdn.com/w40/gb.png',
                    'km' => 'https://flagcdn.com/w40/kh.png',
                ])
                ->flagsOnly(false)
                ->circular()
                ->visible(
                    insidePanels: true,
                    outsidePanels: false,
                );
        });
    }

    protected function registerAuditLogging(): void
    {
        foreach ($this->auditableModels() as $modelClass) {
            $modelClass::observe(AuditLogObserver::class);
        }

        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof SystemUser) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            } elseif ($event->user instanceof User && $event->user->registration_type === 'admin') {
                $identifiers = array_filter($event->user->only(['username', 'email', 'phone']), fn ($value): bool => filled($value));
                if ($identifiers !== []) {
                    SystemUser::query()->where(function ($query) use ($identifiers): void {
                        foreach ($identifiers as $column => $value) {
                            $query->orWhere($column, $value);
                        }
                    })->update(['last_login_at' => now()]);
                }
            }
            if ($event->user instanceof User && Schema::hasColumn('users', 'last_login_at')) {
                $event->user->forceFill([
                    'last_login_at' => now(),
                ])->saveQuietly();
            }
        });
    }

    protected function auditableModels(): array
    {
        return [
            User::class,
            SystemUser::class,
            CandidateList::class,
            CandidateExitStatistic::class,
            Role::class,
            Payment::class,
            PaymentType::class,
            GeoLocation::class,
            UserType::class,
            ClosingDate::class,
            Major::class,
            DegreeLevel::class,
            ExchangeRate::class,
            RoleType::class,
            \App\Models\SidebarMenu::class,
            \App\Models\SidebarMenuName::class,
            CandidateSubmitPopupSetting::class,
            CustomForm::class,
            CustomFormEntry::class,
            CandidateEntranceStatistic::class,
            ExamResult::class,
            ExitExamResult::class,
            PaymentStatusList::class,
            DocumentTemplate::class,
        ];
    }

    protected function notifyAdminsWhenStudentSubmitEnrollment(CustomFormEntry $entry): void
    {
        try {
            if (
                ! Schema::hasTable('custom_forms')
                || ! Schema::hasTable('custom_form_entries')
                || ! Schema::hasTable('users')
                || ! Schema::hasTable('notifications')
            ) {
                return;
            }

            $form = DB::table('custom_forms')
                ->select([
                    'id',
                    'name',
                    'slug',
                ])
                ->where('id', $entry->custom_form_id)
                ->first();

            if (! $form) {
                return;
            }

            if ((string) $form->slug !== 'enrollment') {
                return;
            }

            $student = auth()->user();

            if (! $student || (string) $student->registration_type !== 'student') {
                return;
            }

            $admins = User::query()
                ->where('registration_type', 'admin')
                ->when(
                    Schema::hasColumn('users', 'is_active'),
                    fn ($query) => $query->where('is_active', true),
                )
                ->get();

            if ($admins->isEmpty()) {
                return;
            }

            $data = $this->normalizeCustomFormEntryData($entry->data);

            $studentName = $this->getStudentNameForNotification($data, $student->name ?? null);

            foreach ($admins as $admin) {
                Notification::make()
                    ->title(NotificationLanguage::transForUser(
                        $admin,
                        'candidate_entrance_statistics.notifications.enrollment_submitted_title'
                    ))
                    ->body(NotificationLanguage::transForUser(
                        $admin,
                        'candidate_entrance_statistics.notifications.enrollment_submitted_body',
                        [
                            'student' => $studentName ?: NotificationLanguage::transForUser(
                                $admin,
                                'candidate_entrance_statistics.notifications.unknown_student'
                            ),
                        ]
                    ))
                    ->icon('heroicon-o-clipboard-document-check')
                    ->iconColor('warning')
                    ->sendToDatabase($admin);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function normalizeCustomFormEntryData(mixed $data): array
    {
        if (is_array($data)) {
            return $data;
        }

        $decoded = json_decode((string) $data, true);

        return is_array($decoded) ? $decoded : [];
    }

    protected function getStudentNameForNotification(array $data, ?string $fallbackName = null): ?string
    {
        $khmerName = trim(implode(' ', array_filter([
            $data['first_name_kh'] ?? null,
            $data['last_name_kh'] ?? null,
        ])));

        if (filled($khmerName)) {
            return $khmerName;
        }

        $englishName = trim(implode(' ', array_filter([
            $data['first_name_en'] ?? null,
            $data['last_name_en'] ?? null,
        ])));

        if (filled($englishName)) {
            return $englishName;
        }

        if (filled($data['student_id'] ?? null)) {
            return (string) $data['student_id'];
        }

        return filled($fallbackName) ? $fallbackName : null;
    }
}
