<?php

namespace App\Filament\Widgets;

use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Filament\Admin\Resources\ExamResults\ExamResultResource;
use App\Filament\Admin\Resources\PaymentStatusLists\PaymentStatusListResource;
use App\Filament\Admin\Resources\SystemUsers\SystemUserResource;
use App\Models\AmsPaymentRequest;
use App\Models\AuditLogBackupOperation;
use App\Support\DashboardUserAccess;
use App\Support\MenuRecordVisibility;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdminOperationsOverview extends Widget
{
    protected string $view = 'filament.widgets.admin-operations-overview';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return DashboardUserAccess::isAdmin(auth()->user());
    }

    public function boot(): void
    {
        abort_unless(static::canView(), 403);
    }

    protected function getViewData(): array
    {
        $cards = [];
        if (SystemUserResource::canAccess()) {
            $users = SystemUserResource::getEloquentQuery();
            foreach (['total_accounts' => null, 'active_accounts' => true, 'inactive_accounts' => false] as $label => $active) {
                $query = clone $users;
                $cards[] = [
                    'label' => __('dashboard.operations.'.$label),
                    'count' => $query->when($active !== null, fn (Builder $query) => $query->where('is_active', $active))->count(),
                    'url' => SystemUserResource::getUrl('index', $active === null ? [] : ['tableFilters' => ['is_active' => ['value' => $active ? '1' : '0']]]),
                ];
            }
        }
        if (RoleResource::canViewAny()) {
            $cards[] = [
                'label' => __('dashboard.operations.roles'),
                'count' => RoleResource::roleNavigationItems()->count(),
                'url' => RoleResource::getUrl('index'),
            ];
        }

        $reviews = collect();
        if (CustomFormEntryResource::canAccess()) {
            $reviews = MenuRecordVisibility::visible(CustomFormEntryResource::getEloquentQuery(), CustomFormEntryResource::HIDDEN_FLAG)
                ->whereHas('customForm', fn (Builder $query) => $query->where('is_active', true)->where('slug', '!=', 'profile'))
                ->where(fn (Builder $query) => $query->whereNull('review_status')->orWhere('review_status', '')->orWhere('review_status', 'pending'))
                ->where(fn (Builder $query) => $query->whereNull('data->registration_status')->orWhere('data->registration_status', '!=', 'draft'))
                ->selectRaw('custom_form_id, COUNT(*) as pending_count, MAX(updated_at) as last_updated_at')
                ->groupBy('custom_form_id')->with('customForm')->orderByDesc('pending_count')->get()
                ->map(fn ($entry): array => [
                    'name' => $entry->customForm->display_name,
                    'count' => $entry->pending_count,
                    'updated_at' => $entry->last_updated_at,
                    'url' => CustomFormEntryResource::getUrl('index', ['form_id' => $entry->custom_form_id]),
                ]);
        }

        $integrations = [];
        if (PaymentStatusListResource::canAccess() && Schema::hasTable('ams_payment_requests')) {
            $latest = AmsPaymentRequest::query()->latest('updated_at')->latest('id')->first(['sync_status']);
            $integrations[] = [
                'name' => __('dashboard.operations.ams_payments'),
                'synced_at' => AmsPaymentRequest::query()->max('synced_at'),
                'status' => $latest ? $latest->sync_status : 'no_history',
            ];
        }
        if (ExamResultResource::canAccess() && Schema::hasTable('ams_selection_result_syncs')) {
            $syncedAt = DB::table('ams_selection_result_syncs')->max('created_at');
            $integrations[] = [
                'name' => __('dashboard.operations.ams_results'),
                'synced_at' => $syncedAt,
                'status' => $syncedAt ? 'synced' : 'no_history',
            ];
        }

        $audit = null;
        $backup = null;
        $restore = null;
        if (AuditLogResource::canAccess()) {
            $logs = AuditLogResource::getEloquentQuery();
            $audit = [
                'today' => (clone $logs)->whereDate('audit_logs.created_at', today())->count(),
                'latest' => (clone $logs)->max('audit_logs.created_at'),
                'url' => AuditLogResource::getUrl('index'),
            ];
            if (Schema::hasTable('audit_log_backup_operations')) {
                $backup = AuditLogBackupOperation::query()->where('type', 'backup')->where('status', 'completed')->latest('id')->first();
                $restore = AuditLogBackupOperation::query()->where('type', 'restore')->latest('id')->first();
            }
        }

        return compact('cards', 'reviews', 'integrations', 'audit', 'backup', 'restore');
    }
}
