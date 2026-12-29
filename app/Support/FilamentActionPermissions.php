<?php

namespace App\Support;

use App\Enums\WorkflowStageType;
use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Filament\Admin\Resources\CandidateEntranceStatistics\CandidateEntranceStatisticResource;
use App\Filament\Admin\Resources\CandidateExitStatistics\CandidateExitStatisticResource;
use App\Filament\Admin\Resources\CandidateLists\CandidateListResource;
use App\Filament\Admin\Resources\CandidateMaintenanceSettings\CandidateMaintenanceSettingResource;
use App\Filament\Admin\Resources\CandidateSubmitPopupSettings\CandidateSubmitPopupSettingResource;
use App\Filament\Admin\Resources\ClosingDates\ClosingDateResource;
use App\Filament\Admin\Resources\ExamResults\ExamResultResource;
use App\Filament\Admin\Resources\ExchangeRates\ExchangeRateResource;
use App\Filament\Admin\Resources\ExitExamResults\ExitExamResultResource;
use App\Filament\Admin\Resources\GuideBooks\GuideBookResource;
use App\Filament\Admin\Resources\MefInvoiceCodes\MefInvoiceCodeResource;
use App\Filament\Admin\Resources\MessagingSettings\MessagingSettingResource;
use App\Filament\Admin\Resources\NewStudentAccounts\NewStudentAccountResource;
use App\Filament\Admin\Resources\Payments\PaymentResource;
use App\Filament\Admin\Resources\PaymentStatusLists\PaymentStatusListResource;
use App\Filament\Admin\Resources\SidebarMenus\SidebarMenuResource;
use App\Filament\Admin\Resources\SystemUsers\SystemUserResource;
use App\Filament\Admin\Resources\WorkflowButtons\WorkflowButtonResource;
use App\Filament\Admin\Resources\WorkflowNotifications\WorkflowNotificationResource;
use App\Filament\Admin\Resources\WorkflowStageTypes\WorkflowStageTypeResource;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomForms\CustomFormResource;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Chanthoeun\FilamentDocumentBuilder\Resources\DocumentTemplateResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

class FilamentActionPermissions
{
    public static function resourceActions(): array
    {
        return [
            SystemUserResource::class => [
                'import_excel',
                'download_excel',
            ],
            CandidateMaintenanceSettingResource::class => ['view_any', 'update'],
            GuideBookResource::class => ['view_any', 'update'],
            SidebarMenuResource::class => [
                'view_any', 'create', 'update', 'delete', 'reorder',
            ],
            NewStudentAccountResource::class => [
                'view_any',
                'create',
                'update',
                'activate_account',
                'deactivate_account',
                'clear_data',
                'restore_any',
            ],
            CandidateListResource::class => ['clear_data', 'restore_any'],
            WorkflowButtonResource::class => [
                'view_any',
                'create',
                'update',
                'delete',
            ],
            WorkflowStageTypeResource::class => [
                'view_any',
                'create',
                'update',
                'delete',
            ],
            WorkflowNotificationResource::class => [
                'view',
                'duplicate',
            ],
            ClosingDateResource::class => [
                'clear_data',
            ],
            PaymentResource::class => [
                'download_excel',
                'download_pdf',
                'clear_data',
            ],
            MefInvoiceCodeResource::class => [
                'import_excel',
                'clear_data',
            ],
            PaymentStatusListResource::class => [
                'pay',
                'download_excel',
                'download_pdf',
                'clear_data',
            ],
            AuditLogResource::class => [
                'download_excel',
                'manage_backups',
            ],
            CandidateEntranceStatisticResource::class => [
                'passed',
                'edit_result',
                'pending',
                'bulk_passed',
                'bulk_pending',
                'import_excel',
                'download_excel',
                'clear_data',
            ],
            CandidateExitStatisticResource::class => [
                'passed',
                'edit_result',
                'pending',
                'bulk_passed',
                'bulk_pending',
                'import_excel',
                'download_excel',
                'clear_data',
            ],
            CustomFormEntryResource::class => [
                'view',
                'download_excel',
                'clear_data',
                'edit_review_note',
                'view_pdf',
                'accepted',
                'verify',
                'reject',
                'rejected',
                'download_pdf',
            ],
            CustomFormResource::class => [
                'edit_template',
            ],
            DocumentTemplateResource::class => [
                'preview_pdf',
            ],
            ExamResultResource::class => [
                'notify_student',
                'notify_all_students',
                'download_excel',
                'clear_data',
            ],
            ExitExamResultResource::class => [
                'notify_student',
                'notify_all_students',
                'download_excel',
                'clear_data',
            ],
        ];
    }

    public static function resourcePolicyMethods(): array
    {
        return collect(self::resourcePermissions())
            ->map(fn (array $permissions): array => collect($permissions)
                ->map(fn (string $permission): string => Str::camel($permission))
                ->unique()
                ->values()
                ->all())
            ->toArray();
    }

    public static function all(): array
    {
        return collect(self::resourceActions())
            ->flatMap(
                fn (array $actions, string $resourceClass): array => self::permissionsForResource($resourceClass, $actions)
            )
            ->unique()
            ->values()
            ->all();
    }

    public static function permission(string $action, string $subject): string
    {
        $actionName = Str::of($action)
            ->replace(['-', '_'], ' ')
            ->title()
            ->replace(' ', '')
            ->toString();

        return "{$actionName}:{$subject}";
    }

    public static function permissionForResource(string $resourceClass, string $action): string
    {
        return self::permission($action, class_basename($resourceClass::getModel()));
    }

    public static function can(string $permission): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        return $user->can($permission);
    }

    public static function canForResource(string $resourceClass, string $action): bool
    {
        $can = self::can(self::permissionForResource($resourceClass, $action))
            || self::can(self::legacyPermissionForResource($resourceClass, $action));

        if ($resourceClass === CandidateEntranceStatisticResource::class) {
            $can = $can
                || self::can(self::permission($action, 'CandidateRequested'));
        }

        return $can;
    }

    public static function abortUnlessCan(string $permission): void
    {
        abort_unless(self::can($permission), 403);
    }

    public static function abortUnlessCanForResource(string $resourceClass, string $action): void
    {
        abort_unless(self::canForResource($resourceClass, $action), 403);
    }

    public static function canAccessWorkflowActions(string $resourceClass): bool
    {
        $user = auth()->user();
        if ($user === null || $user->registration_type === 'student') {
            return false;
        }

        return $resourceClass === CustomFormEntryResource::class
            ? CustomFormEntryResource::currentUserCanManageForms()
            : $resourceClass::canAccess();
    }

    public static function canForWorkflowStage(
        string $resourceClass,
        string $action,
        ?CustomFormEntry $entry,
        WorkflowStageType $stage,
        bool $allowFinishedFinalStage = false,
    ): bool {
        if (! self::canAccessWorkflowActions($resourceClass)) {
            return false;
        }

        if ($entry === null || ! WorkflowStageMessages::hasConfiguredWorkflow($entry)) {
            return self::canForResource($resourceClass, $action);
        }

        if (! WorkflowButtons::allows($entry, $action, $stage)) {
            return false;
        }

        if (WorkflowStageMessages::canCurrentUserHandleStage($entry, $stage)) {
            return true;
        }

        // A workflow may end at Payment or Results without a separate notification stage.
        return $allowFinishedFinalStage
            && WorkflowStageProgression::finished($entry)
            && WorkflowStageProgression::finalStageType($entry) === $stage
            && WorkflowStageMessages::currentUserHasStageRole($entry, $stage);
    }

    public static function abortUnlessCanForWorkflowStage(
        string $resourceClass,
        string $action,
        ?CustomFormEntry $entry,
        WorkflowStageType $stage,
        bool $allowFinishedFinalStage = false,
    ): void {
        abort_unless(self::canForWorkflowStage($resourceClass, $action, $entry, $stage, $allowFinishedFinalStage), 403);
    }

    public static function sync(): void
    {
        try {
            $permissionTable = config('permission.table_names.permissions', 'permissions');

            if (! Schema::hasTable($permissionTable)) {
                return;
            }

            $guardName = config('auth.defaults.guard', 'web');
            self::renamePermission('DownloadCsv:AuditLog', 'DownloadExcel:AuditLog', $guardName);
            self::renamePermission('ClearData:AuditLog', 'ManageBackups:AuditLog', $guardName);

            // Retire this action's stored grants as well as its generated permission.
            foreach (Permission::query()->where('name', 'OriginalApplicationReceived:CustomFormEntry')->get() as $permission) {
                $permission->delete();
            }
            foreach (Permission::query()->where('guard_name', 'web')
                ->where('name', 'ViewApplicationStage:CustomFormEntry')->get() as $permission) {
                $permission->delete();
            }
            foreach (Permission::query()->where('guard_name', $guardName)
                ->whereIn('name', [
                    'View:NewStudentAccount', 'Delete:NewStudentAccount', 'DeleteAny:NewStudentAccount',
                    'RestoreDeletedAccount:NewStudentAccount', 'ArchiveAccount:NewStudentAccount', 'RestoreAccount:NewStudentAccount',
                    'View:SidebarMenu', 'DeleteAny:SidebarMenu',
                    'ActivateAccount:SystemUser', 'DeactivateAccount:SystemUser',
                    'ClearData:AuditLog', 'Create:AuditLog', 'Update:AuditLog', 'Delete:AuditLog',
                    'DeleteAny:AuditLog', 'ForceDelete:AuditLog', 'ForceDeleteAny:AuditLog',
                    'Restore:AuditLog', 'RestoreAny:AuditLog',
                ])->get() as $permission) {
                $permission->delete();
            }

            foreach (self::all() as $permission) {
                Permission::findOrCreate($permission, $guardName);
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();
        } catch (Throwable) {

        }
    }

    protected static function permissionsForResource(string $resourceClass, array $actions): array
    {
        return array_map(
            fn (string $action): string => self::permissionForResource($resourceClass, $action),
            $actions,
        );
    }

    private static function renamePermission(string $oldName, string $newName, string $guardName): void
    {
        $old = Permission::query()->where('guard_name', $guardName)->where('name', $oldName)->first();
        if (! $old) {
            return;
        }

        DB::transaction(function () use ($old, $oldName, $newName, $guardName): void {
            $old = Permission::query()->whereKey($old->getKey())->where('name', $oldName)->lockForUpdate()->first();
            if (! $old) {
                return;
            }
            $new = Permission::query()->where('guard_name', $guardName)->where('name', $newName)->first();
            if (! $new) {
                // Keep the ID so role and direct-user grants remain attached.
                $old->forceFill(['name' => $newName])->save();

                return;
            }
            $key = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
            foreach (['role_has_permissions', 'model_has_permissions'] as $name) {
                $table = config('permission.table_names.'.$name, $name);
                foreach (DB::table($table)->where($key, $old->getKey())->get() as $grant) {
                    DB::table($table)->insertOrIgnore([...((array) $grant), $key => $new->getKey()]);
                }
            }
            $old->delete();
        });
    }

    protected static function resourcePermissions(): array
    {
        return [
            CandidateMaintenanceSettingResource::class => ['viewAny', 'update'],
            GuideBookResource::class => ['viewAny', 'update'],
            SidebarMenuResource::class => self::resourceActions()[SidebarMenuResource::class],
            NewStudentAccountResource::class => self::resourceActions()[NewStudentAccountResource::class],
            PaymentStatusListResource::class => [
                'viewAny',
                'pay',
                'download_excel',
                'download_pdf',
                'clear_data',
            ],
            PaymentResource::class => [
                'viewAny',
                'update',
                'download_excel',
                'download_pdf',
                'clear_data',
            ],
            CandidateEntranceStatisticResource::class => [
                'viewAny',
                'passed',
                'edit_result',
                'pending',
                'bulk_passed',
                'bulk_pending',
                'import_excel',
                'download_excel',
                'clear_data',
            ],
            ExamResultResource::class => [
                'viewAny',
                'notify_student',
                'notify_all_students',
                'download_excel',
                'clear_data',
            ],
            ExitExamResultResource::class => [
                'viewAny',
                'notify_student',
                'notify_all_students',
                'download_excel',
                'clear_data',
            ],
            DocumentTemplateResource::class => [
                'viewAny',
                'update',
                'delete',
                'preview_pdf',
            ],
            SystemUserResource::class => [
                'viewAny',
                'create',
                'update',
                'delete',
                'import_excel',
                'download_excel',
            ],
            CandidateListResource::class => [
                'viewAny',
                'create',
                'update',
                'delete',
                'clear_data',
                'restore_any',
            ],
            CandidateExitStatisticResource::class => [
                'viewAny',
                'passed',
                'edit_result',
                'pending',
                'bulk_passed',
                'bulk_pending',
                'import_excel',
                'download_excel',
                'clear_data',
            ],
            ExchangeRateResource::class => [
                'viewAny',
                'update',
            ],
            CandidateSubmitPopupSettingResource::class => [
                'viewAny',
                'create',
                'update',
                'delete',
            ],
            MessagingSettingResource::class => [
                'viewAny',
                'update',
            ],
            AuditLogResource::class => [
                'viewAny',
                'download_excel',
                'manage_backups',
            ],
        ] + collect(self::resourceActions())
            ->map(fn (array $actions, string $resource): array => array_merge(['viewAny', 'create', 'update', 'delete'], $actions))
            ->toArray();
    }

    protected static function legacyPermissionForResource(string $resourceClass, string $action): string
    {
        $subject = class_basename($resourceClass::getModel());

        if ($subject === 'CandidateEntranceStatistic') {
            $subject = 'ReviewApplication';
        }

        return self::permission($action, $subject);
    }
}
