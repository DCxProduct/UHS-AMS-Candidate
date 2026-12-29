<?php

namespace App\Filament\Admin\Resources\AuditLogs\Pages;

use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Filament\Admin\Resources\AuditLogs\Widgets\AuditLogBackupHistory;
use App\Services\AuditLogExcelExport;
use App\Support\FilamentActionPermissions;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Livewire\Attributes\On;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ListAuditLogs extends ListRecords
{
    protected static string $resource = AuditLogResource::class;

    protected function getFooterWidgets(): array
    {
        return [AuditLogBackupHistory::class];
    }

    #[On('audit-logs-changed')]
    public function refreshAuditLogs(): void
    {
        $this->flushCachedTableRecords();
        $this->resetPage();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download_excel')
                ->label(__('audit_logs.buttons.export_excel'))
                ->color('success')
                ->authorize(fn (): bool => AuditLogResource::canViewAny()
                    && FilamentActionPermissions::canForResource(AuditLogResource::class, 'download_excel'))
                ->action(fn (): BinaryFileResponse => $this->downloadExcel()),
        ];
    }

    public function downloadExcel(): BinaryFileResponse
    {
        return app(AuditLogExcelExport::class)->download(
            $this->getFilteredSortedTableQuery(), $this->tableFilters ?? [], $this->tableSearch,
        );
    }
}
