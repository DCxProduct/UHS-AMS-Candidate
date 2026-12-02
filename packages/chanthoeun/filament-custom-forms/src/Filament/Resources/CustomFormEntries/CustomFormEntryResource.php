<?php

namespace Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries;

use App\Models\ClosingDate;
use App\Support\ClosingDateWorkflow;
use App\Support\CustomFormRoleAccess;
use App\Support\MenuRecordVisibility;
use App\Support\UserTypeOptions;
use BackedEnum;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Chanthoeun\FilamentCustomForms\CustomFormPlugin;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Schemas\CustomFormEntryForm;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Tables\CustomFormEntriesTable;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema as DatabaseSchema;

class CustomFormEntryResource extends Resource
{
    public const HIDDEN_FLAG = 'hidden_from_form_entries';

    public function getTitle(): string
    {
        return app()->getLocale() === 'km'
            ? 'បង្កើត ' . static::getResource()::getModelLabel()
            : 'Create ' . static::getResource()::getModelLabel();
    }

    public static function getModel(): string
    {
        return CustomFormPlugin::get()->getEntryModel();
    }

    protected static ?string $slug = 'custom-form-entries';

    public static function shouldRegisterNavigation(): bool
    {
        return static::currentUserCanAccessAdminResource() || static::currentUserCanUseDynamicForms();
    }

    public static function canAccess(): bool
    {
        $canAccessAdminResource = static::currentUserCanAccessAdminResource();

        if (! $canAccessAdminResource && ! static::currentUserCanUseDynamicForms()) {
            return false;
        }

        /*
        |--------------------------------------------------------------------------
        | Contact Us page
        |--------------------------------------------------------------------------
        | The form_id on Contact Us is only used to display the closed-form
        | information. It must not disable the Custom Form navigation items.
        |--------------------------------------------------------------------------
        */
        if (request()->is('contact-us*')) {
            return true;
        }

        $requestedFormId = static::requestedFormId();
        $formId = static::normalizeFormId($requestedFormId);

        if ($requestedFormId !== null && $formId === null) {
            abort(404);
        }

        if (! $formId) {
            return true;
        }

        $form = CustomForm::query()->find($formId);

        if (! $form) {
            return false;
        }

        if (! static::canCurrentUserAccessForm($form)) {
            return false;
        }

        if (static::currentUserIsStudent()) {
            $workflow = ClosingDateWorkflow::checkByCustomFormId(
                (int) $form->id
            );

            // Unopened forms only redirect to a notice; no completed Profile is needed to read it.
            if (ClosingDateWorkflow::shouldShowNotOpenNotice((int) $form->id)) {
                return true;
            }

            if (! (
                $workflow['can_open_form']
                ?? $workflow['can_submit']
                ?? $workflow['can_see_form']
                ?? true
            )) {
                return false;
            }
        }

        if (static::currentUserIsStudent() && (string) $form->slug === 'profile') {
            return true;
        }

        if (
            static::currentUserIsStudent()
            && (
                static::profileFeatureIsHidden()
                || static::profileFeatureShowsContact()
            )
        ) {
            return false;
        }

        return static::currentUserIsStudent()
            ? static::studentHasCompletedProfile()
            : true;
    }

    protected static function currentUserCanAccessAdminResource(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        if (static::currentUserIsStudent()) {
            return false;
        }

        return static::userHasPermission($user, 'ViewAny:' . class_basename(static::getModel()));
    }

    public static function currentUserCanManageForms(): bool
    {
        return static::currentUserCanAccessAdminResource();
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $query = parent::getEloquentQuery();

        $allowedFormIds = CustomFormRoleAccess::allowedFormIds(auth()->user());

        if ($allowedFormIds !== null) {
            $query->whereIn('custom_form_id', $allowedFormIds);
        }

        if (static::currentUserIsStudent()) {
            $userId = auth()->id();

            if (! $userId) {
                return $query->whereRaw('1 = 0');
            }

            $ownerColumns = static::getExistingOwnerColumns();

            if (empty($ownerColumns)) {
                return $query->whereRaw('1 = 0');
            }

            return $query->where(function ($query) use ($ownerColumns, $userId): void {
                foreach ($ownerColumns as $ownerColumn) {
                    $query->orWhere($ownerColumn, $userId);
                }
            });
        }

        return $query;
    }

    protected static function currentUserIsAdmin(): bool
    {
        return static::currentUserCanManageForms();
    }

    protected static function currentUserIsStudent(): bool
    {
        $user = auth()->user();

        if (! $user || $user->registration_type !== 'student') {
            return false;
        }

        if (method_exists($user, 'hasEffectiveStaffRole') && $user->hasEffectiveStaffRole()) {
            return false;
        }

        return true;
    }

    public static function getNavigationIcon(): string | BackedEnum | null
    {
        return CustomFormPlugin::get()->getNavigationEntryIcon();
    }

    public static function getModelLabel(): string
    {
        $id = static::normalizeFormId(static::requestedFormId());

        if ($id) {
            $form = static::getFormFromCache((string) $id);

            if ($form) {
                return __('filament-custom-forms::fcf.entry.entry', [
                    'form' => static::getFormTitle($form),
                ]);
            }
        }

        return __('filament-custom-forms::fcf.entry.single');
    }

    public static function getPluralModelLabel(): string
    {
        $id = static::normalizeFormId(static::requestedFormId());

        if ($id) {
            $form = static::getFormFromCache((string) $id);

            if ($form) {
                return __('filament-custom-forms::fcf.entry.entries', [
                    'form' => static::getFormTitle($form),
                ]);
            }
        }

        return __('filament-custom-forms::fcf.entry.plural');
    }

    protected static array $formCache = [];

    protected static function getFormFromCache(string $id): ?CustomForm
    {
        if (! isset(static::$formCache[$id])) {
            static::$formCache[$id] = CustomForm::find($id);
        }

        return static::$formCache[$id];
    }

    protected static function getFormTitle(CustomForm $form): string
    {
        $slug = strtolower(trim((string) ($form->slug ?? '')));

        return match ($slug) {
            'profile' => __('navigation.forms.profile'),
            'national-examination-registration' => __('navigation.national_examination_registration'),
            default => static::localeText($form->name) ?: __('navigation.forms.untitled'),
        };
    }

    public static function getNavigationTitle(CustomForm $form): string
    {
        $slug = strtolower(trim((string) ($form->slug ?? '')));

        return match ($slug) {
            'profile' => __('navigation.forms.profile_nav'),
            'national-examination-registration' => __('navigation.national_examination_registration'),
            default => static::localeText($form->name) ?: __('navigation.forms.untitled'),
        };
    }

    public static function getNavigationItems(): array
    {
        if (! static::currentUserCanManageForms() && ! static::currentUserCanUseDynamicForms()) {
            return [];
        }

        $items = [];

        try {
            if (! DatabaseSchema::hasTable('custom_forms')) {
                return [];
            }

            $query = CustomForm::query()
                ->whereNotNull('name');

            if (DatabaseSchema::hasColumn('custom_forms', 'is_active')) {
                $query->where('is_active', true);
            } elseif (DatabaseSchema::hasColumn('custom_forms', 'active')) {
                $query->where('active', true);
            }

            if (DatabaseSchema::hasColumn('custom_forms', 'display_order')) {
                $query->orderBy('display_order')->orderBy('id');
            } else {
                $query->orderBy('id');
            }

            $forms = $query->get()
                ->filter(fn (CustomForm $form): bool => static::canCurrentUserAccessForm($form))
                ->filter(fn (CustomForm $form): bool => static::formShouldShowFeature((int) $form->id))
                ->filter(fn (CustomForm $form): bool => static::canShowDynamicForm((string) $form->slug))
                ->values();

            foreach ($forms as $form) {
                static::$formCache[$form->id] = $form;

                $formId = (int) $form->id;

                $url = static::formShouldShowContact($formId)
                    ? url('/contact-us?form_id=' . $formId)
                    : static::getUrl('index', [
                        'tableFilters' => [
                            'custom_form_id' => [
                                'value' => $formId,
                            ],
                        ],
                    ]);

                $items[] = NavigationItem::make('custom-form-entry-' . $formId)
                    ->key('custom-form-entry-' . $formId)
                    ->label(static::getNavigationTitle($form))
                    ->badge(fn (): ?string => static::pendingApplicationCount($formId))
                    ->group(__('navigation.groups.form_entry'))
                    ->icon(static::getDynamicFormIcon($form))
                    ->sort(static::getFormSortNumber($form))
                    ->url($url)
                    ->isActiveWhen(function () use ($formId): bool {
                        $activeFormId =
                            data_get(request()->query('tableFilters'), 'custom_form_id.value')
                            ?? request()->query('form_id')
                            ?? request()->input('form_id');

                        if (! $activeFormId && request()->route('record')) {
                            $record = request()->route('record');

                            if (is_numeric($record)) {
                                $entry = static::getModel()::find($record);
                                $activeFormId = $entry?->custom_form_id;
                            }
                        }

                        return (
                                (request()->is('custom-form-entries*') || request()->is('submission-next-steps/*'))
                                && (string) $activeFormId === (string) $formId
                            ) || (
                                request()->is('contact-us*')
                                && (int) request()->query('form_id') === $formId
                            ) || (
                                request()->is('form-not-open/*')
                                && (int) request()->route('form') === $formId
                            );
                    });
            }
        } catch (\Throwable $e) {
            Log::error('CustomFormEntryResource Navigation Error: ' . $e->getMessage());
        }

        return $items;
    }

    protected static function pendingApplicationCount(int $formId): ?string
    {
        if (! static::currentUserCanManageForms()) {
            return null;
        }

        if (
            $formId <= 0
            || ! DatabaseSchema::hasTable('custom_form_entries')
            || ! DatabaseSchema::hasColumn('custom_form_entries', 'review_status')
        ) {
            return '0';
        }

        $count = MenuRecordVisibility::visible(static::getModel()::query(), static::HIDDEN_FLAG)
            ->where('custom_form_id', $formId)
            ->where(function ($query): void {
                $query
                    ->where('review_status', 'pending')
                    ->orWhereNull('review_status')
                    ->orWhere('review_status', '');
            })
            ->count();

        return (string) $count;
    }

    protected static function canShowDynamicForm(string $slug): bool
    {
        if (static::currentUserCanManageForms()) {
            return $slug !== 'profile';
        }

        if (! static::currentUserIsStudent()) {
            return $slug !== 'profile';
        }

        if ($slug === 'profile') {
            return static::profileFeatureIsOpen();
        }

        if (static::profileFeatureIsHidden()) {
            return false;
        }

        if (static::profileFeatureShowsContact()) {
            return false;
        }

        return static::studentHasCompletedProfile();
    }

    protected static function profileFeatureIsHidden(): bool
    {
        try {
            if (! DatabaseSchema::hasTable('custom_forms')) {
                return false;
            }

            $profileFormId = DB::table('custom_forms')
                ->where('slug', 'profile')
                ->value('id');

            if (! $profileFormId) {
                return false;
            }

            $workflow = ClosingDateWorkflow::checkByCustomFormId((int) $profileFormId);

            return ($workflow['can_see_form'] ?? true) === false;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    protected static function profileFeatureShowsContact(): bool
    {
        try {
            if (! DatabaseSchema::hasTable('custom_forms')) {
                return false;
            }

            $profileFormId = DB::table('custom_forms')
                ->where('slug', 'profile')
                ->value('id');

            if (! $profileFormId) {
                return false;
            }

            $workflow = ClosingDateWorkflow::checkByCustomFormId((int) $profileFormId);

            return (bool) ($workflow['show_contact'] ?? false);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    protected static function profileFeatureIsOpen(): bool
    {
        try {
            if (! DatabaseSchema::hasTable('custom_forms')) {
                return false;
            }

            $profileFormId = DB::table('custom_forms')
                ->where('slug', 'profile')
                ->value('id');

            if (! $profileFormId) {
                return false;
            }

            return ClosingDate::isCustomFormOpen((int) $profileFormId);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    protected static function studentHasCompletedProfile(): bool
    {
        if (! auth()->check()) {
            return false;
        }

        if (
            ! DatabaseSchema::hasTable('custom_forms')
            || ! DatabaseSchema::hasTable('custom_form_entries')
        ) {
            return false;
        }

        $profileFormId = CustomForm::query()
            ->where('slug', 'profile')
            ->value('id');

        if (! $profileFormId) {
            return false;
        }

        $ownerColumns = static::getExistingOwnerColumns();

        if (empty($ownerColumns)) {
            return false;
        }

        return DB::table('custom_form_entries')
            ->where('custom_form_id', $profileFormId)
            ->where(function ($query) use ($ownerColumns): void {
                foreach ($ownerColumns as $ownerColumn) {
                    $query->orWhere($ownerColumn, auth()->id());
                }
            })
            ->where(function ($query): void {
                if (DatabaseSchema::hasColumn('custom_form_entries', 'review_status')) {
                    $query->where('review_status', '!=', 'draft');
                }

                $query->where('data->registration_status', '!=', 'draft');
            })
            ->exists();
    }

    protected static function getExistingOwnerColumns(): array
    {
        if (! DatabaseSchema::hasTable('custom_form_entries')) {
            return [];
        }

        $columns = DatabaseSchema::getColumnListing('custom_form_entries');

        return collect([
            'created_by',
            'user_id',
            'created_by_id',
        ])
            ->filter(fn (string $column): bool => in_array($column, $columns, true))
            ->values()
            ->all();
    }

    public static function canCurrentUserAccessForm(CustomForm $form): bool
    {
        if (CustomFormRoleAccess::canAccessForm(auth()->user(), $form->id) === false) {
            return false;
        }

        if (static::currentUserCanAccessAdminResource()) {
            return true;
        }

        if (! static::currentUserCanUseDynamicForms()) {
            return false;
        }

        if (static::currentUserIsStudent() && strtolower((string) ($form->slug ?? '')) === 'profile') {
            return true;
        }

        $userRoles = static::currentUserFormRoles();

        if ($userRoles === []) {
            return false;
        }

        $allowedRoles = static::getFormAllowedRoles($form);

        return collect($userRoles)
            ->intersect($allowedRoles)
            ->isNotEmpty();
    }

    protected static function currentUserCanUseDynamicForms(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        if (static::currentUserCanAccessAdminResource()) {
            return true;
        }

        return UserTypeOptions::userHasCandidateBasePermission($user, 'ViewAny:CustomFormEntry');
    }

    protected static function getFormAllowedRoles(CustomForm $form): array
    {
        $roles = $form->allowed_roles ?? [];
        $defaultRoles = [];

        if (blank($roles)) {
            return $defaultRoles;
        }

        if (is_string($roles)) {
            $decoded = json_decode($roles, true);

            if (is_array($decoded)) {
                $roles = $decoded;
            } else {
                $roles = explode(',', $roles);
            }
        }

        if (is_object($roles)) {
            $roles = json_decode(json_encode($roles), true) ?: [];
        }

        if (! is_array($roles)) {
            return $defaultRoles;
        }

        $roles = collect($roles)
            ->flatMap(fn ($role): array => static::normalizeRoleAliases((string) $role))
            ->reject(fn ($role): bool => in_array((string) $role, ['student', 'candidate'], true))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return empty($roles) ? $defaultRoles : $roles;
    }

    protected static function userHasPermission(mixed $user, string $permission): bool
    {
        if (! $user || trim($permission) === '') {
            return false;
        }

        if (method_exists($user, 'can') && $user->can($permission)) {
            return true;
        }

        $storedPermissions = collect(data_get($user, 'permissions', []))
            ->when(is_string(data_get($user, 'permissions')), function () use ($user) {
                $decoded = json_decode((string) data_get($user, 'permissions'), true);

                return collect(is_array($decoded) ? $decoded : [data_get($user, 'permissions')]);
            })
            ->filter(fn ($value): bool => filled($value))
            ->map(fn ($value): string => strtolower(trim((string) $value)));

        if ($storedPermissions->contains(strtolower(trim($permission)))) {
            return true;
        }

        if ($user instanceof \App\Models\SystemUser) {
            $loginUser = $user->findLinkedLoginUser();

            if ($loginUser && method_exists($loginUser, 'can') && $loginUser->can($permission)) {
                return true;
            }
        }

        return false;
    }

    protected static function currentUserFormRoles(): array
    {
        $user = auth()->user();

        if (! $user) {
            return [];
        }

        if ($user instanceof \App\Models\User && \App\Support\DashboardUserAccess::isCandidate($user)) {
            return \App\Support\CandidateApplicationLevels::formRoleKeys($user);
        }

        $roles = collect(method_exists($user, 'effectiveRoleNames')
            ? $user->effectiveRoleNames()->all()
            : [])
            ->merge(static::extractStoredRoles($user))
            ->all();

        if ($user->registration_type === 'student') {
            $roles[] = 'student';
            $roles[] = 'candidate';
        }

        return collect($roles)
            ->flatMap(fn ($role): array => static::normalizeRoleAliases((string) $role))
            ->filter(fn (string $role): bool => UserTypeOptions::isActiveCandidateTypeRole($role))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    protected static function extractStoredRoles(mixed $user): array
    {
        $roles = data_get($user, 'roles', []);

        if (is_string($roles)) {
            $decoded = json_decode($roles, true);
            $roles = is_array($decoded) ? $decoded : [$roles];
        }

        if (! is_array($roles)) {
            return [];
        }

        return collect($roles)
            ->filter(fn ($role): bool => filled($role))
            ->map(fn ($role): string => strtolower(trim((string) $role)))
            ->values()
            ->all();
    }

    protected static function normalizeRoleAliases(string $role): array
    {
        $normalized = strtolower(trim($role));

        if ($normalized === '') {
            return [];
        }

        if (in_array($normalized, ['student', 'candidate'], true)) {
            return ['student', 'candidate'];
        }

        return [$normalized];
    }

    protected static function currentUserHasStudentFormPermission(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        return $user->can('ViewAny:CustomFormEntry');
    }

    protected static function formShouldShowFeature(int $formId): bool
    {
        if (! static::currentUserIsStudent()) {
            return true;
        }

        return ClosingDateWorkflow::canOpenCustomFormId($formId)
            || \App\Support\NotOpenNotice::shouldShowInNavigation($formId);
    }

    protected static function formShouldShowContact(int $formId): bool
    {
        if (! static::currentUserIsStudent()) {
            return false;
        }

        return false;
    }

    public static function getDynamicFormIcon(CustomForm $form): string
    {
        $slug = (string) ($form->slug ?? '');

        $customIcon = $form->navigation_icon
            ?? $form->icon
            ?? null;

        if (filled($customIcon)) {
            return (string) $customIcon;
        }

        return match ($slug) {
            'profile' => 'heroicon-o-user',
            'national-examination-registration',
            'national-exam',
            'national-examination' => 'heroicon-o-academic-cap',
            default => CustomFormPlugin::get()->getNavigationEntryIcon(),
        };
    }

    public static function getFormSortNumber(CustomForm $form): int
    {
        $slug = strtolower(trim((string) ($form->slug ?? '')));

        if ($slug === 'profile') {
            return -1000;
        }

        if (
            DatabaseSchema::hasColumn('custom_forms', 'display_order')
            && isset($form->display_order)
            && is_numeric($form->display_order)
            && (int) $form->display_order > 0
        ) {
            return (int) $form->display_order;
        }

        $preferredSort = [
            'profile' => 10,
            'national-examination-registration' => 20,
        ];

        if (array_key_exists($slug, $preferredSort)) {
            return $preferredSort[$slug];
        }

        return 100 + (int) ($form->id ?? 0);
    }

    public static function form(Schema $schema): Schema
    {
        return CustomFormEntryForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CustomFormEntriesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomFormEntries::route('/'),
            'create' => Pages\CreateCustomFormEntry::route('/create'),
            'edit' => Pages\EditCustomFormEntry::route('/{record}/edit'),
            'view' => Pages\ViewCustomFormEntry::route('/{record}'),
        ];
    }

    protected static function localeText(mixed $value): string
    {
        $locale = app()->getLocale();

        if (is_string($value) && str_starts_with(trim($value), '{')) {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return (string) (
                    $decoded[$locale]
                    ?? $decoded['km']
                    ?? $decoded['kh']
                    ?? $decoded['en']
                    ?? ''
                );
            }
        }

        if (is_array($value)) {
            return (string) (
                $value[$locale]
                ?? $value['km']
                ?? $value['kh']
                ?? $value['en']
                ?? ''
            );
        }

        return (string) $value;
    }

    public static function normalizeFormId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        if ($normalized === '' || ! preg_match('/^\d+$/', $normalized)) {
            return null;
        }

        $formId = (int) $normalized;

        return $formId > 0 ? $formId : null;
    }

    public static function requestedFormId(): mixed
    {
        return request()->input('tableFilters.custom_form_id.value')
            ?? data_get(request()->query('tableFilters'), 'custom_form_id.value')
            ?? request()->query('form_id')
            ?? request()->input('custom_form_id');
    }
}
