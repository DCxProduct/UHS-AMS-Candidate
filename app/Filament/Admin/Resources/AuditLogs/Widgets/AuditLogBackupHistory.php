<?php

namespace App\Filament\Admin\Resources\AuditLogs\Widgets;

use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Filament\Admin\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Models\AuditLogBackupOperation;
use App\Services\AuditLogBackupService;
use App\Support\FilamentActionPermissions;
use App\Support\LocalizedDate;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Number;

class AuditLogBackupHistory extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    protected static ?bool $isLazyLoaded = false;

    public static function canView(): bool
    {
        return AuditLogResource::canAccess() && Schema::hasTable((new AuditLogBackupOperation)->getTable());
    }

    public function boot(): void
    {
        abort_unless(static::canView(), 403);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('audit_logs.backup_history.heading'))
            ->query(AuditLogBackupOperation::query())
            ->queryStringIdentifier('auditLogBackupHistory')
            ->defaultSort('id', 'desc')
            ->emptyStateHeading(__('audit_logs.backup_history.empty'))
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('audit_logs.backup_history.date_time'))
                    ->formatStateUsing(fn ($state): string => LocalizedDate::auditDateTime($state)),
                TextColumn::make('type')
                    ->label(__('audit_logs.backup_history.type'))
                    ->formatStateUsing(fn (string $state): string => __('audit_logs.backup_history.'.$state)),
                TextColumn::make('size_bytes')
                    ->label(__('audit_logs.backup_history.size'))
                    ->formatStateUsing(fn (int $state): string => Number::fileSize($state, maxPrecision: 1))
                    ->placeholder('—'),
                TextColumn::make('encryption')
                    ->label(__('audit_logs.backup_history.encryption'))
                    ->state(fn (AuditLogBackupOperation $record): string => $record->size_bytes === null ? '—' : __('audit_logs.backup_history.encrypted')),
                TextColumn::make('status')
                    ->label(__('audit_logs.backup_history.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('audit_logs.backup_history.'.$state))
                    ->color(fn (string $state): string => $state === 'completed' ? 'success' : 'danger'),
            ])
            ->headerActions([
                Action::make('backupAuditLogs')
                    ->label(__('audit_logs.backup_history.backup'))
                    ->icon('heroicon-o-circle-stack')
                    ->visible(fn (): bool => $this->canManageBackups())
                    ->requiresConfirmation()
                    ->modalDescription(__('audit_logs.backup_history.backup_confirm'))
                    ->successNotificationTitle(__('audit_logs.backup_history.backup_completed'))
                    ->failureNotificationTitle(__('audit_logs.backup_history.backup_failed'))
                    ->action(function (Action $action, AuditLogBackupService $service): void {
                        abort_unless($this->canManageBackups(), 403);

                        $this->finishOperation($action, $service->backup());
                    }),
            ])
            ->recordActions([
                Action::make('restoreAuditLogs')
                    ->label(__('audit_logs.backup_history.restore'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->visible(fn (AuditLogBackupOperation $record): bool => $record->canBeRestored() && $this->canManageBackups())
                    ->requiresConfirmation()
                    ->modalDescription(__('audit_logs.backup_history.restore_confirm'))
                    ->successNotificationTitle(__('audit_logs.backup_history.restore_completed'))
                    ->failureNotificationTitle(__('audit_logs.backup_history.restore_failed'))
                    ->action(function (Action $action, AuditLogBackupOperation $record, AuditLogBackupService $service): void {
                        abort_unless($this->canManageBackups(), 403);
                        abort_unless($record->canBeRestored(), 404);

                        $this->finishOperation($action, $service->restore($record));
                    }),
            ]);
    }

    private function canManageBackups(): bool
    {
        return FilamentActionPermissions::canForResource(AuditLogResource::class, 'clear_data');
    }

    private function finishOperation(Action $action, AuditLogBackupOperation $operation): void
    {
        $this->flushCachedTableRecords();
        $this->resetPage();

        if ($operation->status === 'failed') {
            $action->failure();

            return;
        }

        $this->dispatch('audit-logs-changed')->to(ListAuditLogs::class);
    }
}
