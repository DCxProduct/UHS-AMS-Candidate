<?php

declare(strict_types=1);

namespace BezhanSalleh\FilamentShield\Resources\Roles;

use App\Filament\Admin\Resources\WorkflowNotifications\WorkflowNotificationResource;
use App\Models\RoleType;
use App\Models\UserType;
use App\Support\CaseInsensitiveSearch;
use App\Support\FilamentActionPermissions;
use App\Support\LocalizedDate;
use App\Support\SidebarNavigation;
use App\Support\UserTypeOptions;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\CreateRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ListRoles;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ViewRole;
use BezhanSalleh\FilamentShield\Support\Utils;
use BezhanSalleh\FilamentShield\Traits\HasShieldFormComponents;
use BezhanSalleh\PluginEssentials\Concerns\Resource as Essentials;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;
use Override;

class RoleResource extends Resource
{
    use Essentials\BelongsToParent;
    use Essentials\BelongsToTenant;
    use Essentials\HasGlobalSearch;
    use Essentials\HasLabels;
    use Essentials\HasNavigation;
    use HasShieldFormComponents {
        getResourceEntitiesSchema as protected shieldResourceEntitiesSchema;
        getPageOptions as protected shieldPageOptions;
        getCheckBoxListComponentForResource as protected shieldResourceCheckbox;
        getTabFormComponentForResources as protected shieldResourceTab;
    }

    protected static ?string $recordTitleAttribute = 'localized_name';

    public static function getResourceEntitiesSchema(): ?array
    {
        $sections = static::shieldResourceEntitiesSchema();
        $names = static::sidebarPermissionNames();
        foreach ($sections ?? [] as $resource => $section) {
            if (isset($names['item:'.$resource])) {
                $section->heading($names['item:'.$resource]);
            }
        }

        return $sections;
    }

    public static function getPageOptions(): array
    {
        $options = static::shieldPageOptions();
        $names = static::sidebarPermissionNames();
        foreach (FilamentShield::getPages() ?? [] as $page => $entity) {
            foreach (array_keys($entity['permissions']) as $key) {
                if (array_key_exists($key, $options) && isset($names['item:'.$page])) {
                    $options[$key] = $names['item:'.$page];
                }
            }
        }

        return $options;
    }

    protected static function sidebarPermissionNames(): array
    {
        $field = in_array(app()->getLocale(), ['km', 'kh'], true) ? 'label_km' : 'label_en';

        return app(SidebarNavigation::class)->names()->pluck($field, 'target_key')
            ->filter(fn (?string $label): bool => filled($label))->all();
    }

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Group::make([
                    View::make('filament.roles.role-navigation'),
                    Group::make([
                        Grid::make()
                            ->schema([
                                Section::make(__('system_users.role_menu.details'))
                                    ->description(fn (?Model $record): ?string => $record?->localized_name)
                                    ->collapsible()
                                    ->collapsed(false)
                                    ->schema([
                                        TextInput::make('name')
                                            ->label(__('system_users.role_menu.key'))
                                            ->placeholder(__('system_users.role_menu.key_placeholder'))
                                            ->helperText(fn (Get $get): string => match ((string) $get('role_type_key')) {
                                                'staff' => __('system_users.role_menu.key_help_staff'),
                                                default => __('system_users.role_menu.key_help_user'),
                                            })
                                            ->unique(
                                                ignoreRecord: true, /** @phpstan-ignore-next-line */
                                                modifyRuleUsing: fn (Unique $rule): Unique => Utils::isTenancyEnabled() ? $rule->where(Utils::getTenantModelForeignKey(), Filament::getTenant()?->id) : $rule
                                            )
                                            ->required()
                                            ->maxLength(255),

                                        TextInput::make('label_en')
                                            ->label(__('system_users.role_menu.label_en'))
                                            ->placeholder(__('system_users.role_menu.label_en_placeholder'))
                                            ->helperText(fn (Get $get): string => match ((string) $get('role_type_key')) {
                                                'staff' => __('system_users.role_menu.label_en_help_staff'),
                                                default => __('system_users.role_menu.label_en_help_user'),
                                            })
                                            ->required()
                                            ->maxLength(255),

                                        TextInput::make('name_kh')
                                            ->label(__('system_users.role_menu.name_kh'))
                                            ->placeholder(__('system_users.role_menu.name_kh_placeholder'))
                                            ->helperText(fn (Get $get): string => match ((string) $get('role_type_key')) {
                                                'staff' => __('system_users.role_menu.name_kh_help_staff'),
                                                default => __('system_users.role_menu.name_kh_help_user'),
                                            })
                                            ->maxLength(255),

                                        Select::make('role_type_key')
                                            ->label(__('system_users.role_menu.type'))
                                            ->options(fn (): array => RoleType::options())
                                            ->placeholder(__('system_users.role_menu.type_placeholder'))
                                            ->afterStateHydrated(function (Select $component, mixed $state, $record): void {
                                                if (filled($state) || ! $record) {
                                                    return;
                                                }

                                                $component->state($record?->role_type_key ?: static::resolveRoleAudience($record?->name));
                                            })
                                            ->native(false)
                                            ->required()
                                            ->helperText(fn (Get $get): string => RoleType::descriptionFor((string) $get('role_type_key'))),

                                        TextInput::make('guard_name')
                                            ->default(Utils::getFilamentAuthGuard())
                                            ->dehydrated()
                                            ->hidden(),

                                        Select::make(config('permission.column_names.team_foreign_key'))
                                            ->label(__('filament-shield::filament-shield.field.team'))
                                            ->placeholder(__('filament-shield::filament-shield.field.team.placeholder'))
                                            /** @phpstan-ignore-next-line */
                                            ->default(Filament::getTenant()?->id)
                                            ->options(fn (): array => in_array(Utils::getTenantModel(), [null, '', '0'], true) ? [] : Utils::getTenantModel()::pluck('name', 'id')->toArray())
                                            ->visible(fn (): bool => static::shield()->isCentralApp() && Utils::isTenancyEnabled())
                                            ->dehydrated(fn (): bool => static::shield()->isCentralApp() && Utils::isTenancyEnabled()),
                                        static::getSelectAllFormComponent(),
                                    ])
                                    ->columns([
                                        'sm' => 2,
                                        'lg' => 3,
                                    ])
                                    ->columnSpanFull(),
                            ])
                            ->columnSpanFull(),
                        static::getShieldFormComponents(),
                    ])->extraAttributes(['class' => 'uhs-role-detail']),
                ])->view('filament.roles.workspace')->columnSpanFull(),
            ]);
    }

    public static function getTabFormComponentForResources(): Component
    {
        if (static::shield()->hasSimpleResourcePermissionView()) {
            return static::shieldResourceTab();
        }

        return Tab::make('resources')
            ->label(__('filament-shield::filament-shield.resources'))
            ->visible(fn (): bool => Utils::isResourceTabEnabled())
            ->badge(static::getResourceTabBadgeCount())
            ->schema([
                Group::make(static::getResourceEntitiesSchema())
                    ->view('filament.roles.permission-matrix')
                    ->columnSpanFull(),
            ]);
    }

    public static function getCheckBoxListComponentForResource(array $entity): Component
    {
        return static::shieldResourceCheckbox($entity)
            ->view('filament.roles.permission-row');
    }

    /** Existing roles, with the same audience filtering as the roles table. */
    public static function roleNavigationItems(): Collection
    {
        $hiddenRoles = UserType::query()->pluck('key')
            ->filter(fn (string $key): bool => strcasecmp($key, UserTypeOptions::BASE_ROLE) !== 0)
            ->all();

        return static::getEloquentQuery()
            ->when($hiddenRoles !== [], fn (Builder $query): Builder => $query->whereNotIn('name', $hiddenRoles))
            ->withCount(['permissions as manageable_permissions_count' => fn (Builder $query) => $query->whereIn('name', static::manageablePermissionNames())])
            ->orderBy('id')
            ->get();
    }

    public static function roleNavigationUrl(Model $role): ?string
    {
        if (! static::isAdminRole($role) && static::canEdit($role)) {
            return static::getUrl('edit', ['record' => $role]);
        }

        return static::canView($role) ? static::getUrl('view', ['record' => $role]) : null;
    }

    public static function canCopyRole(Model $role): bool
    {
        return ! static::isAdminRole($role)
            && $role->guard_name === Utils::getFilamentAuthGuard()
            && static::canCreate()
            && (static::canView($role) || static::canEdit($role));
    }

    public static function copyRoleAction(): Action
    {
        return Action::make('copy_role')
            ->label(__('system_users.role_menu.copy_role'))
            ->color('gray')
            ->visible(fn (Model $record): bool => static::canCopyRole($record))
            ->authorize(fn (Model $record): bool => static::canCopyRole($record))
            ->url(fn (Model $record): string => static::getUrl('create', ['copyFrom' => $record->getKey()]));
    }

    public static function getResourcePermissionOptions(array $entity): array
    {
        $resource = $entity['resourceFqcn'];
        $options = FilamentShield::getResourcePermissionsWithLabels($resource) ?? [];

        if (! in_array($resource, [CustomFormEntryResource::class, WorkflowNotificationResource::class], true)) {
            return $options;
        }

        // Share the action labels so role permissions follow the buttons candidates and staff see.
        $labels = $resource === WorkflowNotificationResource::class ? [
            'view' => 'workflow_notifications.actions.view',
            'duplicate' => 'workflow_notifications.actions.duplicate',
        ] : [
            'view_any' => 'filament-shield.custom_form_entry_permissions.view_any',
            'create' => 'filament-custom-forms::fcf.entry.action.create',
            'update' => 'filament-actions::edit.single.label',
            'delete' => 'filament-actions::delete.single.label',
            'view' => 'candidate_entrance_statistics.actions.view_data',
            'download_excel' => 'payments.actions.download_excel',
            'clear_data' => 'app.clear_data',
            'edit_review_note' => 'app.message',
            'view_pdf' => 'candidate_entrance_statistics.view_pdf',
            'accepted' => 'candidate_entrance_statistics.statuses.accepted',
            'verify' => 'workflow_notifications.actions.verify',
            'reject' => 'candidate_entrance_statistics.actions.reject',
            'rejected' => 'candidate_entrance_statistics.statuses.send_back',
            'download_pdf' => 'candidate_entrance_statistics.download_pdf',
        ];

        foreach ($labels as $action => $translation) {
            $permission = FilamentActionPermissions::permissionForResource($resource, $action);
            if (array_key_exists($permission, $options)) {
                $options[$permission] = __($translation);
            }
        }

        return $options;
    }

    protected static function getResourceEntityAdditionalComponents(array $entity): array
    {
        $model = class_basename((string) ($entity['modelFqcn'] ?? $entity['model'] ?? ''));

        if ($model !== 'CustomFormEntry') {
            return [];
        }

        $activeForms = CustomForm::query()
            ->where('slug', '!=', CustomForm::PROFILE_SLUG)
            ->where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get(['id', 'name']);
        $activeFormIds = $activeForms->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return [
            Toggle::make('restrict_custom_form_access')
                ->label(__('system_users.role_menu.restrict_custom_form_access'))
                ->live()
                ->visible(fn (Get $get): bool => $get('role_type_key') === 'staff')
                ->columnSpanFull(),

            CheckboxList::make('allowed_custom_form_ids')
                ->label(__('system_users.role_menu.allowed_candidate_forms'))
                ->options($activeForms
                    ->mapWithKeys(fn (CustomForm $form): array => [$form->id => $form->display_name])
                    ->all())
                ->afterStateHydrated(fn (CheckboxList $component, ?array $state) => $component->state(
                    array_map('intval', array_values(array_intersect($state ?? [], $activeFormIds)))
                ))
                ->dehydrateStateUsing(fn (?array $state): array => array_values(array_intersect(
                    array_map('intval', $state ?? []),
                    $activeFormIds,
                )))
                ->columns(2)
                ->searchable()
                ->visible(fn (Get $get): bool => $get('role_type_key') === 'staff' && (bool) $get('restrict_custom_form_access'))
                ->columnSpanFull(),
        ];
    }

    #[Override]
    public static function table(Table $table): Table
    {
        $hiddenUserTypeRoles = UserType::query()
            ->pluck('key')
            ->filter(fn (string $key): bool => strcasecmp($key, UserTypeOptions::BASE_ROLE) !== 0)
            ->values()
            ->all();

        return $table
            ->modifyQueryUsing(function ($query) use ($hiddenUserTypeRoles) {
                $query->withCount([
                    'permissions as manageable_permissions_count' => fn ($query) => $query->whereIn('name', static::manageablePermissionNames()),
                ]);

                return $hiddenUserTypeRoles === []
                    ? $query
                    : $query->whereNotIn('name', $hiddenUserTypeRoles);
            })
            ->columns([
                TextColumn::make('name')
                    ->weight(FontWeight::Medium)
                    ->label(__('system_users.role_menu.table_name'))
                    ->state(fn ($record): string => $record->localized_name)
                    ->searchable(['name', 'label_en', 'name_kh']),
                TextColumn::make('role_type_key')
                    ->label(__('system_users.role_menu.type'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => static::searchRoleTypes($query, $search))
                    ->state(fn ($record): string => $record->role_type_key ?: static::resolveRoleAudience($record->name))
                    ->formatStateUsing(fn (string $state): string => RoleType::options()[$state] ?? $state)
                    ->badge()
                    ->color(fn (string $state): string => $state === 'staff' ? 'warning' : 'primary'),
                TextColumn::make('guard_name')
                    ->hidden()
                    ->badge()
                    ->color('warning')
                    ->label(__('filament-shield::filament-shield.column.guard_name')),
                TextColumn::make('team.name')
                    ->default('Global')
                    ->badge()
                    ->color(fn (mixed $state): string => str($state)->contains('Global') ? 'gray' : 'primary')
                    ->label(__('filament-shield::filament-shield.column.team'))
                    ->searchable()
                    ->visible(fn (): bool => static::shield()->isCentralApp() && Utils::isTenancyEnabled()),
                TextColumn::make('manageable_permissions_count')
                    ->badge()
                    ->searchable(query: fn (Builder $query, string $search): Builder => static::searchPermissionCount($query, $search))
                    ->label(__('filament-shield::filament-shield.column.permissions'))
                    ->color('primary'),
                TextColumn::make('updated_at')
                    ->label(__('filament-shield::filament-shield.column.updated_at'))
                    ->formatStateUsing(fn ($state): string => LocalizedDate::dayMonthYear($state))
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::applyDate($query, $query->getModel()->qualifyColumn('updated_at'), $search)),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                static::copyRoleAction(),
                EditAction::make()
                    ->visible(fn ($record): bool => ! static::isAdminRole($record)),
                DeleteAction::make()
                    ->visible(fn ($record): bool => ! static::isAdminRole($record)),
            ])
            ->toolbarActions([
                DeleteBulkAction::make(),
            ])
            ->checkIfRecordIsSelectableUsing(fn ($record): bool => ! static::isAdminRole($record));
    }

    #[Override]
    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/create'),
            'view' => ViewRole::route('/{record}'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }

    #[Override]
    public static function getModel(): string
    {
        return Utils::getRoleModel();
    }

    public static function getSlug(?Panel $panel = null): string
    {
        return Utils::getResourceSlug();
    }

    public static function getCluster(): ?string
    {
        return Utils::getResourceCluster();
    }

    public static function getEssentialsPlugin(): ?FilamentShieldPlugin
    {
        return FilamentShieldPlugin::get();
    }

    private static function searchRoleTypes(Builder $query, string $search): Builder
    {
        $model = static::getModel();
        $labels = RoleType::options();
        $term = CaseInsensitiveSearch::normalize($search);
        $ids = $model::query()->get(['id', 'name', 'role_type_key'])
            ->filter(function ($role) use ($labels, $term): bool {
                $type = $role->role_type_key ?: static::resolveRoleAudience($role->name);

                return str_contains(CaseInsensitiveSearch::normalize($labels[$type] ?? $type), $term);
            })->modelKeys();

        return $query->whereKey($ids);
    }

    private static function searchPermissionCount(Builder $query, string $search): Builder
    {
        $term = str_replace(',', '', CaseInsensitiveSearch::normalize($search));
        if ($term === '' || ! ctype_digit($term)) {
            return $query->whereRaw('1 = 0');
        }
        $model = static::getModel();
        $ids = $model::query()->withCount([
            'permissions as manageable_permissions_count' => fn (Builder $permissions): Builder => $permissions->whereIn('name', static::manageablePermissionNames()),
        ])->get(['id'])->filter(fn ($role): bool => str_contains((string) $role->manageable_permissions_count, $term))->modelKeys();

        return $query->whereKey($ids);
    }

    protected static function resolveRoleAudience(?string $roleName): string
    {
        if (! is_string($roleName) || trim($roleName) === '') {
            return 'user';
        }

        return UserTypeOptions::isCandidateManagedRole($roleName) ? 'user' : 'staff';
    }

    public static function isAdminRole(mixed $record): bool
    {
        return strtolower((string) ($record->name ?? '')) === 'admin';
    }

    public static function manageablePermissionNames(): array
    {
        return once(fn (): array => collect(FilamentShield::getAllResourcePermissionsWithLabels())
            ->keys()
            ->values()
            ->all());
    }
}
