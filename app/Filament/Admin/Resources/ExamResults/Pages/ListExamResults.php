<?php

namespace App\Filament\Admin\Resources\ExamResults\Pages;

use App\Filament\Admin\Resources\ExamResults\ExamResultResource;
use App\Filament\Admin\Resources\ExamResults\Tables\ExamResultsTable;
use App\Services\AmsSelectionResultSync;
use App\Support\AuditLogger;
use App\Support\FilamentActionPermissions;
use App\Support\PassedResultStorage;
use App\Support\WorkflowActionFeedback;
use Carbon\Carbon;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;
use Throwable;

class ListExamResults extends ListRecords
{
    protected static string $resource = ExamResultResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('exam_results.list_title');
    }

    public function getBreadcrumb(): string
    {
        return __('exam_results.breadcrumb_list');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->confirmPassedAction('confirm_passed', notify: false),
            $this->confirmPassedAction('confirm_passed_and_notify', notify: true),
            Action::make('notify_all_students')
                ->label(__('exam_results.notify_all_students'))
                ->icon('heroicon-o-bell-alert')
                ->color('danger')
                ->visible(fn (): bool => ExamResultsTable::canSendPassedNotifications(static::getResource()::getResultMenuTarget()))
                ->alpineClickHandler(<<<'JS'
                    const table = document.querySelector('.fi-ta');
                    const tableData = table?._x_dataStack?.find((data) => data.selectedRecords instanceof Set);

                    $wire.mountAction('notify_all_students', {
                        selectedRecordKeys: tableData ? [...tableData.selectedRecords] : [],
                        selectedRecordsCount: tableData ? tableData.getSelectedRecordsCount() : 0,
                        isTrackingDeselectedRecords: tableData ? tableData.isTrackingDeselectedRecords : false,
                        deselectedRecordKeys: tableData ? [...tableData.deselectedRecords] : [],
                    });
                JS)
                ->requiresConfirmation()
                ->modalHeading(__('exam_results.notify_all_confirm_title'))
                ->modalDescription(__('exam_results.notify_all_confirm_description'))
                ->modalSubmitActionLabel(__('exam_results.send_notification'))
                ->modalCancelActionLabel(__('app.cancel'))
                ->action(fn (array $arguments) => $this->sendNotificationsFromTableSelection(
                    selectedRecordKeys: $arguments['selectedRecordKeys'] ?? [],
                    selectedRecordsCount: (int) ($arguments['selectedRecordsCount'] ?? 0),
                    isTrackingDeselectedRecords: (bool) ($arguments['isTrackingDeselectedRecords'] ?? false),
                    deselectedRecordKeys: $arguments['deselectedRecordKeys'] ?? [],
                )),

            Action::make('download_excel')
                ->label(__('exam_results.download_excel'))
                ->color('success')
                ->visible(fn (): bool => FilamentActionPermissions::canForResource(static::getResource(), 'download_excel'))
                ->alpineClickHandler(<<<'JS'
                    const table = document.querySelector('.fi-ta');
                    const tableData = table?._x_dataStack?.find((data) => data.selectedRecords instanceof Set);

                    $wire.downloadExcelFromTableSelection(
                        tableData ? [...tableData.selectedRecords] : [],
                        tableData ? tableData.isTrackingDeselectedRecords : false,
                        tableData ? [...tableData.deselectedRecords] : [],
                    );
                JS)
                ->action(fn () => $this->downloadExcel()),
            Action::make('clear_data')
                ->label(__('app.clear_data'))
                ->color('danger')
                ->visible(fn (): bool => FilamentActionPermissions::canForResource(static::getResource(), 'clear_data'))
                ->requiresConfirmation()
                ->modalHeading(__('app.clear_data'))
                ->modalDescription(__('exam_results.clear_data_confirm'))
                ->modalSubmitActionLabel(__('app.clear_data'))
                ->modalCancelActionLabel(__('app.cancel'))
                ->alpineClickHandler(<<<'JS'
                    const table = $wire.$el.querySelector('.fi-ta');
                    const tableData = table?._x_dataStack?.find((data) => data.selectedRecords instanceof Set);
                    if (!tableData) return;

                    $wire.mountAction('clear_data', {
                        selectedRecordKeys: [...tableData.selectedRecords],
                        isTrackingDeselectedRecords: tableData.isTrackingDeselectedRecords,
                        deselectedRecordKeys: [...tableData.deselectedRecords],
                    });
                JS)
                ->action(fn (array $arguments) => $this->clearDataFromTableSelection(
                    $arguments['selectedRecordKeys'] ?? [],
                    (bool) ($arguments['isTrackingDeselectedRecords'] ?? false),
                    $arguments['deselectedRecordKeys'] ?? [],
                )),
        ];
    }

    protected function confirmPassedAction(string $name, bool $notify): Action
    {
        return Action::make($name)
            ->label(__('exam_results.'.$name))
            ->icon($notify ? 'heroicon-o-check-badge' : 'heroicon-o-check-circle')
            ->color($notify ? 'primary' : 'success')
            ->visible(fn (): bool => static::getResource() === ExamResultResource::class
                && ExamResultsTable::canConfirmPassedRecords($notify))
            ->requiresConfirmation()
            ->modalHeading(__('exam_results.'.$name))
            ->modalDescription(__('exam_results.'.$name.'_confirm_description'))
            ->modalSubmitActionLabel(__('filament-actions::modal.actions.confirm.label'))
            ->modalCancelActionLabel(__('app.cancel'))
            ->alpineClickHandler(<<<JS
                const table = document.querySelector('.fi-ta');
                const tableData = table?._x_dataStack?.find((data) => data.selectedRecords instanceof Set);

                \$wire.mountAction('{$name}', {
                    selectedRecordKeys: tableData ? [...tableData.selectedRecords] : [],
                    selectedRecordsCount: tableData ? tableData.getSelectedRecordsCount() : 0,
                    isTrackingDeselectedRecords: tableData ? tableData.isTrackingDeselectedRecords : false,
                    deselectedRecordKeys: tableData ? [...tableData.deselectedRecords] : [],
                });
            JS)
            ->action(fn (array $arguments) => $this->confirmPassedFromTableSelection(
                notify: $notify,
                selectedRecordKeys: $arguments['selectedRecordKeys'] ?? [],
                selectedRecordsCount: (int) ($arguments['selectedRecordsCount'] ?? 0),
                isTrackingDeselectedRecords: (bool) ($arguments['isTrackingDeselectedRecords'] ?? false),
                deselectedRecordKeys: $arguments['deselectedRecordKeys'] ?? [],
            ));
    }

    public function confirmPassedFromTableSelection(
        bool $notify = false,
        array $selectedRecordKeys = [],
        int $selectedRecordsCount = 0,
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ): void {
        abort_unless(static::getResource() === ExamResultResource::class
            && FilamentActionPermissions::canAccessWorkflowActions(static::getResource()), 403);

        $validKey = fn ($key): bool => (is_int($key) || is_string($key)) && ctype_digit((string) $key) && (int) $key > 0;
        $selectedRecordKeys = array_values(array_filter($selectedRecordKeys, $validKey));
        $deselectedRecordKeys = array_values(array_filter($deselectedRecordKeys, $validKey));

        if ((! $isTrackingDeselectedRecords && blank($selectedRecordKeys))
            || ($isTrackingDeselectedRecords && $selectedRecordsCount < 1)) {
            Notification::make()->title(__('exam_results.no_selected_students'))->warning()->send();

            return;
        }

        $records = $this->selectedOrFilteredQuery($selectedRecordKeys, $isTrackingDeselectedRecords, $deselectedRecordKeys)
            ->with(['creator', 'customForm'])->get();
        foreach ($records as $record) {
            abort_unless(ExamResultsTable::canNotifyRecord($record, action: 'notify_all_students'), 403);
        }
        if ($records->isEmpty()) {
            Notification::make()->title(__('exam_results.no_selected_students'))->warning()->send();

            return;
        }

        $this->confirmSelectedRecords($records, $notify);
    }

    #[On('resend-ams-selection-results')]
    public function resendAmsSelectionResults(
        array $recordKeys = [],
        bool $notify = false,
        string $action = 'notify_all_students',
    ): void {
        abort_unless(static::getResource() === ExamResultResource::class
            && FilamentActionPermissions::canAccessWorkflowActions(static::getResource())
            && in_array($action, ['notify_student', 'notify_all_students'], true), 403);

        $recordKeys = array_values(array_unique(array_filter($recordKeys, fn ($key): bool => (is_int($key) || is_string($key))
            && ctype_digit((string) $key) && (int) $key > 0)));

        // Retry the failed records, independently of the current table selection or filters.
        $records = ExamResultResource::getEloquentQuery()->whereKey($recordKeys)
            ->with(['creator', 'customForm'])->get();
        foreach ($records as $record) {
            abort_unless(ExamResultsTable::canNotifyRecord($record, action: $action), 403);
        }
        if ($records->isEmpty()) {
            Notification::make()->title(__('exam_results.no_selected_students'))->warning()->send();

            return;
        }

        $this->confirmSelectedRecords($records, $notify, $action);
    }

    protected function confirmSelectedRecords(Collection $records, bool $notify, string $action = 'notify_all_students'): void
    {
        $synced = 0;
        $notified = 0;
        $failed = [];
        $failedRecordKeys = [];
        $pendingNotificationRecordKeys = [];
        foreach ($records as $record) {
            try {
                $sent = app(AmsSelectionResultSync::class)->sync($record, $notify, $action);
                $synced++;
                $notified += (int) $sent;
                if ($notify && ! ExamResultsTable::hasStudentPassedNotification($record)) {
                    $pendingNotificationRecordKeys[] = $record->getKey();
                }
            } catch (Throwable $exception) {
                report($exception);
                $reference = $record->candidate_id ?: (string) $record->getKey();
                $reason = ExamResultsTable::confirmationFailureMessage($exception);
                $failed[] = $reference.': '.$reason;
                $failedRecordKeys[] = $record->getKey();
            }
        }

        AuditLogger::log(
            action: 'synced',
            description: 'Sent selected entrance exam results to AMS ('.$synced.' records, '.$notified.' notifications)',
            metadata: ['module' => 'Exam Results', 'synced' => $synced, 'notified' => $notified, 'failed' => count($failed)],
        );
        $this->selectedTableRecords = [];
        $this->deselectedTableRecords = [];
        $this->isTrackingDeselectedTableRecords = false;
        $this->flushCachedTableRecords();
        $this->dispatch('$refresh');

        $summary = __('exam_results.ams_sync_selection_summary', [
            'selected' => $records->count(), 'synced' => $synced, 'failed' => count($failed),
        ]);
        if ($notify) {
            $summary .= ' '.__('exam_results.notifications_sent', ['count' => $notified]);
        }
        $notification = Notification::make()->title($summary);
        if ($failed !== []) {
            $notification->body(__('exam_results.ams_sync_failed', ['references' => implode(', ', array_slice($failed, 0, 10))]))
                ->danger()->persistent();
        } elseif ($pendingNotificationRecordKeys !== []) {
            $notification->body(__('exam_results.confirmed_notification_pending'))->warning()->persistent();
        } else {
            $notification->success();
        }
        $retryRecordKeys = [...$failedRecordKeys, ...$pendingNotificationRecordKeys];
        if ($retryRecordKeys !== []) {
            $notification->actions([ExamResultsTable::amsSyncRetryAction($retryRecordKeys, $notify, $action)]);
        }
        $notification->send();
    }

    protected function downloadExcel()
    {
        return $this->downloadExcelFromTableSelection(
            $this->selectedTableRecords ?? [],
            $this->isTrackingDeselectedTableRecords,
            $this->deselectedTableRecords ?? [],
        );
    }

    public function downloadExcelFromTableSelection(
        array $selectedRecordKeys = [],
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ) {
        FilamentActionPermissions::abortUnlessCanForResource(static::getResource(), 'download_excel');

        $selectedRecordKeys = array_values(array_filter($selectedRecordKeys));
        $deselectedRecordKeys = array_values(array_filter($deselectedRecordKeys));

        if ($isTrackingDeselectedRecords) {
            $query = $this->getTableQueryForExport()
                ->with('creator');

            if (filled($deselectedRecordKeys)) {
                $query->whereKeyNot($deselectedRecordKeys);
            }

            $records = $query->get();
        } elseif (filled($selectedRecordKeys)) {
            $records = static::getResource()::getEloquentQuery()
                ->with('creator')
                ->whereKey($selectedRecordKeys)
                ->get();
        } else {
            $records = $this->getTableQueryForExport()
                ->with('creator')
                ->get();
        }

        AuditLogger::log(
            action: 'downloaded',
            description: 'Downloaded '.static::getResource()::getResultModuleLabel().' Excel ('.$records->count().' records)',
            metadata: ['module' => static::getResource()::getResultModuleLabel()],
        );

        return ExamResultsTable::downloadExcel(
            $records,
            $this->visibleExportColumnKeys(),
            static::getResource()::getResultModuleLabel(),
        );
    }

    public function clearDataFromTableSelection(
        array $selectedRecordKeys = [],
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ): void {
        FilamentActionPermissions::abortUnlessCanForResource(static::getResource(), 'clear_data');

        $query = $this->selectedOrFilteredQuery(
            $selectedRecordKeys,
            $isTrackingDeselectedRecords,
            $deselectedRecordKeys,
        );
        $count = PassedResultStorage::clear($query, static::getResource()::getResultMenuTarget());

        AuditLogger::log(
            action: 'cleared',
            description: 'Permanently cleared '.static::getResource()::getResultModuleLabel().' result data ('.$count.' records)',
            metadata: ['module' => static::getResource()::getResultModuleLabel(), 'permanent' => true],
        );

        $this->selectedTableRecords = [];
        $this->deselectedTableRecords = [];
        $this->isTrackingDeselectedTableRecords = false;
        $this->flushCachedTableRecords();
        $this->dispatch('$refresh');
    }

    protected function selectedOrFilteredQuery(
        array $selectedRecordKeys = [],
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ) {
        $hasExplicitSelection = $selectedRecordKeys !== [];
        $validKey = fn (mixed $key): bool => (is_int($key) || is_string($key))
            && ctype_digit((string) $key) && (int) $key > 0;
        $selectedRecordKeys = array_values(array_filter($selectedRecordKeys, $validKey));
        $deselectedRecordKeys = array_values(array_filter($deselectedRecordKeys, $validKey));

        $query = $this->getFilteredTableQuery();

        if ($isTrackingDeselectedRecords) {
            if (filled($deselectedRecordKeys)) {
                $query->whereKeyNot($deselectedRecordKeys);
            }

            return $query;
        }

        if ($hasExplicitSelection) {
            $query->whereKey($selectedRecordKeys);
        }

        return $query;
    }

    protected function visibleExportColumnKeys(): array
    {
        $keys = [];

        foreach ($this->tableColumns ?? [] as $item) {
            if (($item['type'] ?? null) === 'column' && ($item['isToggled'] ?? false)) {
                $keys[] = (string) $item['name'];

                continue;
            }

            if (($item['type'] ?? null) !== 'group') {
                continue;
            }

            foreach ($item['columns'] ?? [] as $column) {
                if ($column['isToggled'] ?? false) {
                    $keys[] = (string) $column['name'];
                }
            }
        }

        return $keys;
    }

    public function sendNotificationsFromTableSelection(
        array $selectedRecordKeys = [],
        int $selectedRecordsCount = 0,
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ): void {
        abort_unless(FilamentActionPermissions::canAccessWorkflowActions(static::getResource()), 403);

        $selectedRecordKeys = array_values(array_filter($selectedRecordKeys));
        $deselectedRecordKeys = array_values(array_filter($deselectedRecordKeys));

        if ($selectedRecordsCount < 1) {
            $records = static::getResource()::getEloquentQuery()
                ->get()
                ->reject(fn (CustomFormEntry $record): bool => ExamResultsTable::hasStudentPassedNotification(
                    $record,
                    static::getResource()::getResultMenuTarget(),
                ));
        } elseif ($isTrackingDeselectedRecords) {
            $query = $this->getTableQueryForExport()
                ->with(['creator', 'customForm']);

            if (filled($deselectedRecordKeys)) {
                $query->whereKeyNot($deselectedRecordKeys);
            }

            $records = $query->get();
        } elseif (filled($selectedRecordKeys)) {
            $records = static::getResource()::getEloquentQuery()
                ->whereKey($selectedRecordKeys)
                ->get();
        } else {
            Notification::make()
                ->title(__('exam_results.no_selected_students'))
                ->warning()
                ->send();

            return;
        }

        $notificationStages = $records->mapWithKeys(fn (CustomFormEntry $record): array => [
            $record->getKey() => ExamResultsTable::notificationStageForRecord($record, static::getResource()::getResultMenuTarget()),
        ])->all();

        $sentCount = ExamResultsTable::sendPassedNotifications(
            $records,
            static::getResource()::getResultMenuTarget(),
        );

        AuditLogger::log(
            action: 'notified',
            description: 'Sent '.static::getResource()::getResultModuleLabel().' notifications ('.$sentCount.' candidates)',
            metadata: ['module' => static::getResource()::getResultModuleLabel()],
        );

        $this->selectedTableRecords = [];
        $this->deselectedTableRecords = [];
        $this->isTrackingDeselectedTableRecords = false;
        $this->flushCachedTableRecords();
        $this->dispatch('$refresh');

        $summary = __('exam_results.notifications_sent', ['count' => $sentCount]);
        $title = WorkflowActionFeedback::bulkTitle($records, 'completed', $summary, notificationStages: $notificationStages);
        if ($title !== null && ($sentCount === 0 || $sentCount !== $records->count())) {
            $title = $summary;
        }
        WorkflowActionFeedback::send(
            Notification::make()->body($title !== $summary ? $summary : null)->success(),
            $title,
        );
    }

    protected function formTypeLabel(?string $state): string
    {
        return match ($state) {
            'associate' => app()->getLocale() === 'km' ? 'បរិញ្ញាបត្ររង' : 'Associate',
            'bachelor' => app()->getLocale() === 'km' ? 'បរិញ្ញាបត្រ' : 'Bachelor',
            'master' => app()->getLocale() === 'km' ? 'អនុបណ្ឌិត' : 'Master',
            'phd' => app()->getLocale() === 'km' ? 'បណ្ឌិត' : 'PhD',
            default => filled($state) ? ucfirst((string) $state) : '-',
        };
    }

    protected function entryValue($record, string $key, mixed $fallback = null): string
    {
        $value = data_get($record->data, $key);

        if (blank($value)) {
            $value = $fallback;
        }

        return blank($value) ? '-' : (string) $value;
    }

    protected function khmerName($record): string
    {
        $name = trim(collect([
            data_get($record->data, 'first_name_kh'),
            data_get($record->data, 'last_name_kh'),
        ])->filter()->join(' '));

        return filled($name) ? $name : $this->entryValue($record, 'name_khmer', $record->creator?->name);
    }

    protected function latinName($record): string
    {
        $name = trim(collect([
            data_get($record->data, 'first_name_en'),
            data_get($record->data, 'last_name_en'),
        ])->filter()->join(' '));

        return filled($name) ? strtoupper($name) : $this->entryValue($record, 'name_latin', $record->creator?->name_latin);
    }

    protected function genderLabel(string $state): string
    {
        return match (strtolower($state)) {
            'male' => app()->getLocale() === 'km' ? 'ប្រុស' : 'Male',
            'female' => app()->getLocale() === 'km' ? 'ស្រី' : 'Female',
            default => $state,
        };
    }

    protected function dateValue(mixed $state): string
    {
        if (blank($state) || $state === '-') {
            return '-';
        }

        try {
            return Carbon::parse($state)->format('d-m-Y');
        } catch (Throwable) {
            return (string) $state;
        }
    }
}
