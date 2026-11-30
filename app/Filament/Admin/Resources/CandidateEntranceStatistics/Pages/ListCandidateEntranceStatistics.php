<?php

namespace App\Filament\Admin\Resources\CandidateEntranceStatistics\Pages;

use App\Filament\Admin\Resources\CandidateEntranceStatistics\CandidateEntranceStatisticResource;
use App\Filament\Admin\Resources\CandidateEntranceStatistics\Tables\CandidateEntranceStatisticsTable;
use App\Services\CandidateStatisticsImportService;
use App\Support\AuditLogger;
use App\Support\CandidateStatisticsImportForm;
use App\Support\FilamentActionPermissions;
use App\Support\SpreadsheetRowReader;
use App\Support\StatisticsMenuOptions;
use App\Support\StatisticsRecordStorage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class ListCandidateEntranceStatistics extends ListRecords
{
    protected static string $resource = CandidateEntranceStatisticResource::class;

    public function updatedTableSearch(): void
    {
        if (blank($this->tableSearch)) {
            $this->tableSearch = '';
            session()->forget($this->getTableSearchSessionKey());
        }

        parent::updatedTableSearch();
        $this->flushCachedTableRecords();
    }

    public function resetTableSearch(): void
    {
        parent::resetTableSearch();
        $this->flushCachedTableRecords();
    }

    public function updatedTableFilters(): void
    {
        parent::updatedTableFilters();
        $this->flushCachedTableRecords();
    }

    public function getTitle(): string|Htmlable
    {
        return __('candidate_entrance_statistics.list_title');
    }

    public function getBreadcrumb(): string
    {
        return __('candidate_entrance_statistics.breadcrumb_list');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('import_excel')
                ->label(__('candidate_statistics_import.action'))
                ->visible(fn (): bool => FilamentActionPermissions::canAccessWorkflowActions(CandidateEntranceStatisticResource::class)
                    && FilamentActionPermissions::canForResource(CandidateEntranceStatisticResource::class, 'import_excel'))
                ->modalHeading(__('candidate_statistics_import.modal_title'))
                ->modalSubmitActionLabel(__('candidate_statistics_import.submit'))
                ->schema(CandidateStatisticsImportForm::schema(CandidateEntranceStatisticResource::class))
                ->action(function (array $data): void {
                    abort_unless(FilamentActionPermissions::canAccessWorkflowActions(CandidateEntranceStatisticResource::class), 403);
                    FilamentActionPermissions::abortUnlessCanForResource(CandidateEntranceStatisticResource::class, 'import_excel');

                    try {
                        $file = $data['file'] ?? null;

                        if (! $file instanceof UploadedFile) {
                            throw ValidationException::withMessages([
                                'file' => __('candidate_statistics_import.errors.cannot_read'),
                            ]);
                        }

                        $result = app(CandidateStatisticsImportService::class)->import(
                            $file,
                            CandidateEntranceStatisticResource::class,
                            SpreadsheetRowReader::AUTO_WORKSHEET,
                            isset($data['validation_columns'])
                                ? array_keys(array_filter($data['validation_columns'], fn ($enabled): bool => in_array($enabled, [true, 1, '1'], true)))
                                : null,
                            unique: (bool) ($data['unique'] ?? true),
                        );
                    } catch (ValidationException $exception) {
                        $errors = $exception->errors();

                        if (isset($errors['file'])) {
                            $errors[$this->getMountedActionSchema()->getStatePath().'.file'] = $errors['file'];
                            unset($errors['file']);
                        }

                        throw ValidationException::withMessages($errors);
                    }

                    $this->flushCachedTableRecords();
                    $this->dispatch('$refresh');

                    Notification::make()
                        ->title(__('candidate_statistics_import.completed_title'))
                        ->body(__('candidate_statistics_import.completed_body', $result))
                        ->success()
                        ->send();
                }),
            Action::make('download_excel')
                ->label(__('candidate_entrance_statistics.download_excel'))
                ->color('success')
                ->visible(fn (): bool => FilamentActionPermissions::canForResource(CandidateEntranceStatisticResource::class, 'download_excel'))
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
                ->visible(fn (): bool => FilamentActionPermissions::canForResource(CandidateEntranceStatisticResource::class, 'clear_data'))
                ->requiresConfirmation()
                ->modalHeading(__('app.clear_data'))
                ->modalDescription(__('app.clear_statistics_permanently_confirm'))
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
        FilamentActionPermissions::abortUnlessCanForResource(CandidateEntranceStatisticResource::class, 'download_excel');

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
            $records = $this->getTableQueryForExport()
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
            description: 'Downloaded Entrance Exam Statistics Excel ('.$records->count().' records)',
            metadata: ['module' => 'Entrance Exam Statistics'],
        );

        return CandidateEntranceStatisticsTable::downloadExcel($records, $this->visibleExportColumnKeys());
    }

    public function clearDataFromTableSelection(
        array $selectedRecordKeys = [],
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ): void {
        FilamentActionPermissions::abortUnlessCanForResource(CandidateEntranceStatisticResource::class, 'clear_data');

        $query = $this->selectedOrFilteredQuery(
            $selectedRecordKeys,
            $isTrackingDeselectedRecords,
            $deselectedRecordKeys,
        );
        $count = StatisticsRecordStorage::clear($query, StatisticsMenuOptions::ENTRANCE_EXAM_STATISTICS);

        AuditLogger::log(
            action: 'cleared',
            description: 'Permanently cleared Entrance Exam Statistics data ('.$count.' records)',
            metadata: ['module' => 'Entrance Exam Statistics', 'permanent' => true],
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
}
