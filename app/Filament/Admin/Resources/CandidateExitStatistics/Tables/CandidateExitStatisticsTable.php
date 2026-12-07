<?php

namespace App\Filament\Admin\Resources\CandidateExitStatistics\Tables;

use App\Filament\Actions\WorkflowCustomStageActions;
use App\Filament\Actions\WorkflowCandidateIdActions;
use App\Enums\WorkflowStageType;
use App\Filament\Admin\Resources\CandidateExitStatistics\CandidateExitStatisticResource;
use App\Filament\Admin\Resources\CandidateEntranceStatistics\Tables\CandidateEntranceStatisticsTable;
use App\Models\CandidateExitStatistic;
use App\Support\TableFilterOptions;
use App\Support\AuditLogger;
use App\Support\CandidateNumber;
use App\Support\UserTypeOptions;
use App\Support\CandidateTypeResolver;
use App\Support\CandidateStatisticsSynchronizer;
use App\Support\CaseInsensitiveSearch;
use App\Support\FilamentActionPermissions;
use App\Support\FormEntryData;
use App\Support\LocalizedDate;
use App\Support\LocalizedNumber;
use App\Support\WorkflowStageMessages;
use App\Support\WorkflowButtons;
use App\Support\WorkflowStageProgression;
use App\Support\WorkflowActionFeedback;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class CandidateExitStatisticsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->checkIfRecordIsSelectableUsing(fn (CandidateExitStatistic $record): bool => in_array(
                strtolower((string) $record->candidate_status),
                ['pending', 'passed'],
                true,
            ))
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('customFormEntry.customForm'))
            ->recordUrl(null)
            ->recordAction(null)
            ->columns([
                TextColumn::make('row_number')
                    ->label(__('candidate_exit_statistics.no'))
                    ->rowIndex()
                    ->formatStateUsing(fn ($state): string => LocalizedNumber::digits($state))
                    ->alignCenter()
                    ->width('60px'),

                TextColumn::make('candidate_id')
                    ->label(__('candidate_entrance_statistics.student_id'))
                    ->getStateUsing(fn (CandidateExitStatistic $record): string => CandidateNumber::format($record->customFormEntry?->candidate_id ?? '-'))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('form_type')
                    ->label(__('candidate_exit_statistics.fields.form_type'))
                    ->getStateUsing(fn (CandidateExitStatistic $record): string => self::entryFormTypeLabel($record))
                    ->badge()
                    ->color('info')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('academic_year')
                    ->label(__('candidate_exit_statistics.fields.academic_year'))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('user_type')
                    ->label(__('candidate_exit_statistics.fields.user_type'))
                    ->formatStateUsing(fn (?string $state): string => CandidateTypeResolver::label($state))
                    ->badge()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('seat_number')
                    ->label(__('candidate_exit_statistics.fields.seat_number'))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('first_name_kh')
                    ->label(__('exam_results.first_name_khmer'))
                    ->placeholder('-')
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::apply($query, 'first_name_kh', $search))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('last_name_kh')
                    ->label(__('exam_results.last_name_khmer'))
                    ->placeholder('-')
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::apply($query, 'last_name_kh', $search))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('first_name_en')
                    ->label(__('exam_results.first_name_latin'))
                    ->placeholder('-')
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::apply($query, 'first_name_en', $search))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('last_name_en')
                    ->label(__('exam_results.last_name_latin'))
                    ->placeholder('-')
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::apply($query, 'last_name_en', $search))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('gender')
                    ->label(__('candidate_exit_statistics.fields.gender'))
                    ->formatStateUsing(fn (?string $state): string => self::optionLabel('gender', $state))
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('major')
                    ->label(__('candidate_exit_statistics.fields.major'))
                    ->badge()
                    ->formatStateUsing(fn ($state): string => FormEntryData::majorLabel(['major' => $state]))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('date_of_birth')
                    ->label(__('candidate_exit_statistics.fields.date_of_birth'))
                    ->formatStateUsing(fn ($state): string => filled($state) ? LocalizedDate::dayMonthYear($state) : '-')
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('candidate_status')
                    ->label(__('candidate_exit_statistics.fields.candidate_status'))
                    ->getStateUsing(fn (CandidateExitStatistic $record): string => $record->candidate_status ?: 'pending')
                    ->formatStateUsing(fn (?string $state, CandidateExitStatistic $record): string => self::resultStatusLabel($record, $state))
                    ->badge()
                    ->color(fn (?string $state): string => $state === 'passed' ? 'success' : 'warning')
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('candidate_reviewed_at')
                    ->label(__('candidate_exit_statistics.fields.candidate_reviewed_at'))
                    ->formatStateUsing(fn ($state): string => filled($state) ? LocalizedDate::dayMonthYear($state) : '-')
                    ->toggleable(isToggledHiddenByDefault: false),
            ])
            ->searchUsing(function (Builder $query, string $search): void {
                self::applyGlobalSearch($query, $search);
            })
            ->filters([
                Filter::make('candidate_exit_statistics_filters')
                    ->label(new HtmlString('&nbsp;'))
                    ->schema([
                        Select::make('form_type')
                            ->label(__('candidate_exit_statistics.filters.form_type'))
                            ->options(fn (HasTable $livewire): array => self::dynamicFormTypeOptions(TableFilterOptions::query($livewire, 'candidate_exit_statistics_filters', 'form_type')))
                            ->native(false)
                            ->live(),

                        Select::make('candidate_status')
                            ->label(__('candidate_exit_statistics.filters.review_status'))
                            ->options(fn (HasTable $livewire): array => self::dynamicReviewStatusOptions(TableFilterOptions::query($livewire, 'candidate_exit_statistics_filters', 'candidate_status')))
                            ->native(false)
                            ->live(),

                        Select::make('user_type')
                            ->label(__('candidate_exit_statistics.filters.user_type'))
                            ->options(fn (HasTable $livewire): array => self::distinctOptions('user_type', TableFilterOptions::query($livewire, 'candidate_exit_statistics_filters', 'user_type')))
                            ->searchable()
                            ->native(false)
                            ->live(),

                        Select::make('major')
                            ->label(__('candidate_exit_statistics.filters.major'))
                            ->options(fn (HasTable $livewire): array => self::distinctOptions('major', TableFilterOptions::query($livewire, 'candidate_exit_statistics_filters', 'major')))
                            ->searchable()
                            ->native(false)
                            ->live(),

                        Select::make('academic_year')
                            ->label(__('candidate_exit_statistics.fields.academic_year'))
                            ->options(fn (HasTable $livewire): array => self::academicYearOptions(TableFilterOptions::query($livewire, 'candidate_exit_statistics_filters', 'academic_year')))
                            ->native(false)
                            ->live(),
                    ])
                    ->columns(4)
                    ->columnSpanFull()
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                filled($data['form_type'] ?? null),
                                fn (Builder $query): Builder => self::applyFormTypeFilter($query, (string) $data['form_type'])
                            )
                            ->when(filled($data['candidate_status'] ?? null), fn (Builder $query): Builder => self::applyReviewStatusFilter($query, (string) $data['candidate_status']))
                            ->when(filled($data['user_type'] ?? null), fn (Builder $query): Builder => $query->where('user_type', $data['user_type']))
                            ->when(filled($data['major'] ?? null), fn (Builder $query): Builder => $query->where('major', $data['major']))
                            ->when(filled($data['academic_year'] ?? null), fn (Builder $query): Builder => $query->where('academic_year', $data['academic_year']));
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->filtersFormColumns(4)
            ->recordActions([
                Action::make('passed')
                    ->label(fn ($record): string => WorkflowButtons::label($record->customFormEntry, 'passed', __('candidate_exit_statistics.statuses.passed')))
                    ->icon(fn ($record): ?string => WorkflowButtons::icon($record->customFormEntry, 'passed', 'heroicon-o-check-circle'))
                    ->color(fn ($record): string => WorkflowButtons::color($record->customFormEntry, 'passed', 'success'))
                    ->requiresConfirmation()
                    ->modalHeading(__('candidate_exit_statistics.passed_confirm_title'))
                    ->modalDescription(__('candidate_exit_statistics.passed_confirm_description'))
                    ->modalSubmitActionLabel(__('candidate_exit_statistics.passed_confirm_yes'))
                    ->modalCancelActionLabel(__('candidate_exit_statistics.passed_confirm_no'))
                    ->visible(fn (CandidateExitStatistic $record): bool => self::canHandleResultAction($record, 'passed')
                        && self::hasResultStatus($record, passed: false))
                    ->action(function (CandidateExitStatistic $record): void {
                        abort_unless(self::changeResult($record, 'passed', passed: true), 409);
                        $entry = CustomFormEntry::query()->find($record->custom_form_entry_id);

                        if ($entry !== null) {
                            WorkflowStageMessages::notifyResultStage($entry);
                        }

                        WorkflowActionFeedback::send(
                            Notification::make()->success(),
                            $entry
                                ? WorkflowActionFeedback::title($entry, 'passed', __('candidate_exit_statistics.notifications.passed'))
                                : __('candidate_exit_statistics.notifications.passed'),
                        );
                    }),

                Action::make('edit_result')
                    ->label(__('candidate_exit_statistics.actions.edit'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('candidate_exit_statistics.pending_modal.heading'))
                    ->modalDescription(__('candidate_exit_statistics.pending_modal.description'))
                    ->modalSubmitActionLabel(__('candidate_exit_statistics.pending_modal.submit'))
                    ->modalCancelActionLabel(__('candidate_exit_statistics.pending_modal.cancel'))
                    ->visible(function (CandidateExitStatistic $record): bool {
                        $entry = CustomFormEntry::query()->find($record->custom_form_entry_id);

                        return self::canHandleResultAction($record, 'edit_result')
                            && ($entry === null || ! CandidateEntranceStatisticsTable::hasStudentPassedNotification($entry))
                            && self::hasResultStatus($record, passed: true);
                    })
                    ->action(function (CandidateExitStatistic $record): void {
                        abort_unless(self::changeResult($record, 'edit_result', passed: false), 409);
                        $entry = $record->customFormEntry?->fresh();

                        WorkflowActionFeedback::send(
                            Notification::make()->success(),
                            $entry
                                ? WorkflowActionFeedback::title($entry, 'pending', __('candidate_exit_statistics.notifications.pending'))
                                : __('candidate_exit_statistics.notifications.pending'),
                        );
                    }),

            ])
            ->pushRecordActions([
                WorkflowCandidateIdActions::make(CandidateExitStatisticResource::class),
                WorkflowCustomStageActions::make(CandidateExitStatisticResource::class),
            ])
            ->toolbarActions([
                BulkAction::make('bulk_passed')
                    ->label(__('candidate_exit_statistics.statuses.passed'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->button()
                    ->visible(fn (): bool => self::hasAuthorizedResultAction('bulk_passed'))
                    ->requiresConfirmation()
                    ->modalHeading(__('candidate_exit_statistics.passed_confirm_title'))
                    ->modalDescription(__('candidate_exit_statistics.passed_confirm_description'))
                    ->modalSubmitActionLabel(__('candidate_exit_statistics.passed_confirm_yes'))
                    ->modalCancelActionLabel(__('candidate_exit_statistics.passed_confirm_no'))
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records): void {
                        abort_unless(FilamentActionPermissions::canAccessWorkflowActions(CandidateExitStatisticResource::class), 403);

                        $passedCount = 0;
                        $affectedEntries = [];

                        $records->each(function (CandidateExitStatistic $record) use (&$passedCount, &$affectedEntries): void {
                            if (! self::changeResult($record, 'bulk_passed', passed: true, skipUnauthorized: true)) {
                                return;
                            }
                            $entry = CustomFormEntry::query()->find($record->custom_form_entry_id);

                            if ($entry !== null) {
                                WorkflowStageMessages::notifyResultStage($entry);
                                $affectedEntries[] = $entry;
                            }
                            $passedCount++;
                        });

                        $summary = __('candidate_exit_statistics.notifications.bulk_passed', ['count' => $passedCount]);
                        $title = count($affectedEntries) === $passedCount
                            ? WorkflowActionFeedback::bulkTitle($affectedEntries, 'passed', $summary)
                            : $summary;
                        WorkflowActionFeedback::send(
                            Notification::make()->body($title !== $summary ? $summary : null)->success(),
                            $title,
                        );
                    }),

                BulkAction::make('bulk_pending')
                    ->label(__('candidate_exit_statistics.actions.edit'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('danger')
                    ->button()
                    ->visible(fn (): bool => self::hasAuthorizedResultAction('bulk_pending'))
                    ->requiresConfirmation()
                    ->modalHeading(__('candidate_exit_statistics.pending_modal.heading'))
                    ->modalDescription(__('candidate_exit_statistics.pending_modal.description'))
                    ->modalSubmitActionLabel(__('candidate_exit_statistics.pending_modal.submit'))
                    ->modalCancelActionLabel(__('candidate_exit_statistics.pending_modal.cancel'))
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records): void {
                        abort_unless(FilamentActionPermissions::canAccessWorkflowActions(CandidateExitStatisticResource::class), 403);

                        $editedCount = 0;
                        $affectedEntries = [];

                        $records->each(function (CandidateExitStatistic $record) use (&$editedCount, &$affectedEntries): void {
                            if (! self::changeResult($record, 'bulk_pending', passed: false, skipUnauthorized: true)) {
                                return;
                            }
                            if ($entry = $record->customFormEntry?->fresh()) {
                                $affectedEntries[] = $entry;
                            }
                            $editedCount++;
                        });

                        WorkflowActionFeedback::send(
                            Notification::make()
                                ->body(__('candidate_exit_statistics.notifications.bulk_pending', ['count' => $editedCount]))
                                ->success(),
                            count($affectedEntries) === $editedCount
                                ? WorkflowActionFeedback::bulkTitle($affectedEntries, 'pending', __('candidate_exit_statistics.notifications.pending'))
                                : __('candidate_exit_statistics.notifications.pending'),
                        );
                    }),
            ]);
    }

    public static function hasResultStatus(CandidateExitStatistic $record, bool $passed): bool
    {
        $entry = $record->customFormEntry;

        return $entry !== null && WorkflowStageProgression::enabled($entry)
            ? (bool) data_get($entry->data, 'workflow_progress.result_passed', false) === $passed
            : strtolower((string) $record->candidate_status) === ($passed ? 'passed' : 'pending');
    }

    public static function canHandleResultAction(CandidateExitStatistic $record, string $action): bool
    {
        return FilamentActionPermissions::canForWorkflowStage(
            CandidateExitStatisticResource::class,
            $action,
            $record->customFormEntry,
            WorkflowStageType::AwaitingResults,
        );
    }

    protected static function hasAuthorizedResultAction(string $action): bool
    {
        if (! FilamentActionPermissions::canAccessWorkflowActions(CandidateExitStatisticResource::class)) {
            return false;
        }

        if (FilamentActionPermissions::canForResource(CandidateExitStatisticResource::class, $action)) {
            return true;
        }

        $passed = $action !== 'bulk_passed';

        return CandidateExitStatisticResource::getEloquentQuery()->lazy()->contains(
            fn (CandidateExitStatistic $record): bool => self::hasResultStatus($record, $passed)
                && $record->customFormEntry !== null
                && WorkflowStageMessages::hasConfiguredWorkflow($record->customFormEntry)
                && self::canHandleResultAction($record, $action),
        );
    }

    /** Lock the application and its statistic before authorizing a result change. */
    protected static function changeResult(CandidateExitStatistic $record, string $action, bool $passed, bool $skipUnauthorized = false): bool
    {
        return DB::transaction(function () use ($record, $action, $passed, $skipUnauthorized): bool {
            $entryId = CandidateExitStatisticResource::getEloquentQuery()
                ->whereKey($record->getKey())->value('custom_form_entry_id');
            $entry = CustomFormEntry::query()->lockForUpdate()->find($entryId);
            $current = CandidateExitStatisticResource::getEloquentQuery()
                ->lockForUpdate()->find($record->getKey());
            if ($current !== null) {
                $current->setRelation('customFormEntry', $entry);
            }
            if ($current === null || (string) $current->custom_form_entry_id !== (string) $entry?->getKey()
                || ! self::canHandleResultAction($current, $action)) {
                abort_unless($skipUnauthorized, 403);

                return false;
            }

            if (! self::hasResultStatus($current, ! $passed)
                || (! $passed && $entry !== null && CandidateEntranceStatisticsTable::hasStudentPassedNotification($entry))) {
                return false;
            }

            $record->setRawAttributes($current->getAttributes(), true)->unsetRelations();
            $record->setRelation('customFormEntry', $entry);
            if ($passed) {
                self::markPassed($record);
            } else {
                self::markCandidatePending($record);
            }

            return true;
        });
    }

    /** Apply an imported result through the same authorization and locking as Bulk Passed. */
    public static function markImportedPassed(CandidateExitStatistic $record): bool
    {
        return self::changeResult($record, 'bulk_passed', passed: true, skipUnauthorized: true);
    }

    public static function downloadExcel(iterable $records, ?array $columnKeys = null)
    {
        $filename = 'candidate-exit-statistics-'.now()->format('Y-m-d-His').'.xlsx';
        $path = storage_path('app/'.uniqid('candidate-exit-statistics-', true).'.xlsx');

        $columnKeys ??= array_keys(self::exportColumnDefinitions());

        self::writeXlsx($path, [
            [
                'name' => 'Clean Data',
                'rows' => self::excelRows($records, $columnKeys),
            ],
            [
                'name' => 'Database Export',
                'rows' => self::cleanDataRows($records, $columnKeys),
            ],
        ]);

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    protected static function markPassed(CandidateExitStatistic $record): void
    {
        $oldValues = [
            'candidate_status' => $record->candidate_status,
            'candidate_reviewed_at' => $record->candidate_reviewed_at,
        ];

        $record->forceFill([
            'candidate_status' => 'passed',
            'candidate_reviewed_at' => now(),
        ])->saveQuietly();

        $entry = CustomFormEntry::query()->find($record->custom_form_entry_id);

        if ($entry !== null && WorkflowStageMessages::hasConfiguredWorkflow($entry)) {
            $data = is_array($entry->data) ? $entry->data : [];
            $now = now();

            $ordered = WorkflowStageProgression::enabled($entry);
            if (! $ordered) {
                $data['candidate_status'] = 'passed';
                $data['registration_status'] = 'passed';
            }
            $data['exam_result'] = 'passed';
            $data['result_status'] = 'passed';
            $data['candidate_reviewed_at'] = $now->toDateTimeString();

            $updates = [
                'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'updated_at' => $now,
            ];
            if (! $ordered) {
                $updates['review_status'] = 'passed';
                $updates['reviewed_at'] = $now;
            }
            DB::table('custom_form_entries')->where('id', $entry->getKey())->update($updates);

            $entry->refresh();
            if (WorkflowStageProgression::enabled($entry)) {
                WorkflowStageProgression::passed($entry);
            }
            CandidateStatisticsSynchronizer::syncPassedEntry($entry);
        }

        AuditLogger::log(
            action: 'passed',
            auditable: $record,
            oldValues: $oldValues,
            newValues: [
                'candidate_status' => 'passed',
                'candidate_reviewed_at' => $record->candidate_reviewed_at,
            ],
            description: 'Candidate entrance statistic marked as passed',
            metadata: ['module' => 'Candidate Entrance Statistics'],
        );
    }

    public static function markCandidatePending(CandidateExitStatistic $record): void
    {
        $oldValues = [
            'candidate_status' => $record->candidate_status,
            'candidate_reviewed_at' => $record->candidate_reviewed_at,
        ];

        $record->forceFill([
            'candidate_status' => 'pending',
            'candidate_reviewed_at' => null,
        ])->saveQuietly();

        $entry = CustomFormEntry::query()->find($record->custom_form_entry_id);

        if ($entry !== null) {
            $data = is_array($entry->data) ? $entry->data : [];
            $data['candidate_status'] = 'pending';
            $data['candidate_reviewed_at'] = null;

            DB::table('custom_form_entries')
                ->where('id', $entry->getKey())
                ->update([
                    'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ]);

            $entry->refresh();
            CandidateStatisticsSynchronizer::syncPendingEntry($entry);
        }

        AuditLogger::log(
            action: 'updated',
            auditable: $record,
            oldValues: $oldValues,
            newValues: [
                'candidate_status' => 'pending',
                'candidate_reviewed_at' => $record->candidate_reviewed_at,
            ],
            description: 'Candidate entrance statistic changed back to pending',
            metadata: ['module' => 'Candidate Entrance Statistics'],
        );
    }

    protected static function applyGlobalSearch(Builder $query, string $search): void
    {
        $query->where(function (Builder $query) use ($search): void {
            CaseInsensitiveSearch::applyAny($query, [
            'form_type',
            'academic_year',
            'user_type',
            'seat_number',
            'first_name_kh',
            'last_name_kh',
            'first_name_en',
            'last_name_en',
            'gender',
            'major',
            'candidate_status',
            ], $search);
            $query->orWhereHas('customFormEntry', fn (Builder $entry): Builder => CandidateNumber::applySearch($entry, 'candidate_id', $search));
            $query->orWhereHas('customFormEntry.customForm', fn (Builder $form): Builder => FormEntryData::applyFormNameSearch($form, $search));
            $query->orWhere(fn (Builder $dates): Builder => CaseInsensitiveSearch::applyDate($dates, 'date_of_birth', $search));
            $query->orWhere(fn (Builder $dates): Builder => CaseInsensitiveSearch::applyDate($dates, 'candidate_reviewed_at', $search));
            $query->orWhere(fn (Builder $gender): Builder => CaseInsensitiveSearch::applyMapped($gender, 'gender', $search, (array) __('candidate_exit_statistics.options.gender')));
            $query->orWhere(fn (Builder $major): Builder => CaseInsensitiveSearch::applyMapped($major, 'major', $search, FormEntryData::majorSearchOptions()));
            $query->orWhere(fn (Builder $type): Builder => CaseInsensitiveSearch::applyMapped($type, 'user_type', $search, UserTypeOptions::options()));
            $query->orWhere(fn (Builder $form): Builder => CaseInsensitiveSearch::applyMapped($form, 'form_type', $search, (array) __('candidate_exit_statistics.options.form_type')));
            $query->orWhere(fn (Builder $status): Builder => FormEntryData::applyResultStatusSearch($status, 'candidate_status', $search, 'customFormEntry'));
        });
    }

    protected static function excelRows(iterable $records, array $columnKeys): array
    {
        $rows = [self::excelHeadings($columnKeys)];
        $rowNumber = 1;

        foreach ($records as $record) {
            if ($record instanceof CandidateExitStatistic) {
                $rows[] = self::exportRow($record, $rowNumber++, $columnKeys);
            }
        }

        return $rows;
    }

    protected static function cleanDataRows(iterable $records, array $columnKeys): array
    {
        $rows = [self::cleanDataHeadings($columnKeys)];
        $rowNumber = 1;

        foreach ($records as $record) {
            if ($record instanceof CandidateExitStatistic) {
                $rows[] = self::cleanDataRow($record, $rowNumber++, $columnKeys);
            }
        }

        return $rows;
    }

    public static function exportColumnDefinitions(): array
    {
        return [
            'row_number' => [
                'label' => __('candidate_exit_statistics.no'),
                'field_key' => 'row_number',
                'value' => fn (CandidateExitStatistic $record, int $rowNumber): string => (string) $rowNumber,
                'clean' => fn (CandidateExitStatistic $record, int $rowNumber): string => (string) $rowNumber,
            ],
            'candidate_id' => [
                'label' => __('candidate_entrance_statistics.student_id'),
                'field_key' => 'candidate_id',
                'value' => fn (CandidateExitStatistic $record): string => CandidateNumber::format($record->customFormEntry?->candidate_id),
                'clean' => fn (CandidateExitStatistic $record): string => CandidateNumber::format($record->customFormEntry?->candidate_id),
            ],
            'form_type' => [
                'label' => __('candidate_exit_statistics.fields.form_type'),
                'field_key' => 'form_type',
                'value' => fn (CandidateExitStatistic $record): string => self::optionLabel('form_type', $record->form_type),
                'clean' => fn (CandidateExitStatistic $record): string => (string) $record->form_type,
            ],
            'academic_year' => [
                'label' => __('candidate_exit_statistics.fields.academic_year'),
                'field_key' => 'academic_year',
                'value' => fn (CandidateExitStatistic $record): string => (string) $record->academic_year,
                'clean' => fn (CandidateExitStatistic $record): string => (string) $record->academic_year,
            ],
            'user_type' => [
                'label' => __('candidate_exit_statistics.fields.user_type'),
                'field_key' => 'user_type',
                'value' => fn (CandidateExitStatistic $record): string => CandidateTypeResolver::label($record->user_type),
                'clean' => fn (CandidateExitStatistic $record): string => (string) $record->user_type,
            ],
            'seat_number' => [
                'label' => __('candidate_exit_statistics.fields.seat_number'),
                'field_key' => 'seat_number',
                'value' => fn (CandidateExitStatistic $record): string => (string) $record->seat_number,
                'clean' => fn (CandidateExitStatistic $record): string => (string) $record->seat_number,
            ],
            'first_name_kh' => [
                'label' => __('exam_results.first_name_khmer'),
                'field_key' => 'first_name_kh',
                'value' => fn (CandidateExitStatistic $record): string => (string) ($record->first_name_kh ?? ''),
                'clean' => fn (CandidateExitStatistic $record): string => (string) ($record->first_name_kh ?? ''),
            ],
            'last_name_kh' => [
                'label' => __('exam_results.last_name_khmer'),
                'field_key' => 'last_name_kh',
                'value' => fn (CandidateExitStatistic $record): string => (string) ($record->last_name_kh ?? ''),
                'clean' => fn (CandidateExitStatistic $record): string => (string) ($record->last_name_kh ?? ''),
            ],
            'first_name_en' => [
                'label' => __('exam_results.first_name_latin'),
                'field_key' => 'first_name_en',
                'value' => fn (CandidateExitStatistic $record): string => (string) ($record->first_name_en ?? ''),
                'clean' => fn (CandidateExitStatistic $record): string => (string) ($record->first_name_en ?? ''),
            ],
            'last_name_en' => [
                'label' => __('exam_results.last_name_latin'),
                'field_key' => 'last_name_en',
                'value' => fn (CandidateExitStatistic $record): string => (string) ($record->last_name_en ?? ''),
                'clean' => fn (CandidateExitStatistic $record): string => (string) ($record->last_name_en ?? ''),
            ],
            'gender' => [
                'label' => __('candidate_exit_statistics.fields.gender'),
                'field_key' => 'gender',
                'value' => fn (CandidateExitStatistic $record): string => self::optionLabel('gender', $record->gender),
                'clean' => fn (CandidateExitStatistic $record): string => (string) $record->gender,
            ],
            'major' => [
                'label' => __('candidate_exit_statistics.fields.major'),
                'field_key' => 'major',
                'value' => fn (CandidateExitStatistic $record): string => FormEntryData::majorLabel(['major' => $record->major]),
                'clean' => fn (CandidateExitStatistic $record): string => (string) $record->major,
            ],
            'date_of_birth' => [
                'label' => __('candidate_exit_statistics.fields.date_of_birth'),
                'field_key' => 'date_of_birth',
                'value' => fn (CandidateExitStatistic $record): string => LocalizedDate::dayMonthYear($record->date_of_birth),
                'clean' => fn (CandidateExitStatistic $record): string => LocalizedDate::dayMonthYear($record->date_of_birth),
            ],
            'candidate_status' => [
                'label' => __('candidate_exit_statistics.fields.candidate_status'),
                'field_key' => 'candidate_status',
                'value' => fn (CandidateExitStatistic $record): string => self::resultStatusLabel($record, $record->candidate_status),
                'clean' => fn (CandidateExitStatistic $record): string => (string) $record->candidate_status,
            ],
        ];
    }

    protected static function exportRow(CandidateExitStatistic $record, int $rowNumber, array $columnKeys): array
    {
        $definitions = self::exportColumnDefinitions();

        return collect($columnKeys)
            ->filter(fn (string $key): bool => array_key_exists($key, $definitions))
            ->map(fn (string $key): string => $definitions[$key]['value']($record, $rowNumber))
            ->values()
            ->all();
    }

    protected static function cleanDataRow(CandidateExitStatistic $record, int $rowNumber, array $columnKeys): array
    {
        $definitions = self::exportColumnDefinitions();

        return collect($columnKeys)
            ->filter(fn (string $key): bool => array_key_exists($key, $definitions))
            ->map(fn (string $key): string => $definitions[$key]['clean']($record, $rowNumber))
            ->values()
            ->all();
    }

    protected static function excelHeadings(array $columnKeys): array
    {
        $definitions = self::exportColumnDefinitions();

        return collect($columnKeys)
            ->filter(fn (string $key): bool => array_key_exists($key, $definitions))
            ->map(fn (string $key): string => $definitions[$key]['label'])
            ->values()
            ->all();
    }

    protected static function cleanDataHeadings(array $columnKeys): array
    {
        $definitions = self::exportColumnDefinitions();

        return collect($columnKeys)
            ->filter(fn (string $key): bool => array_key_exists($key, $definitions))
            ->map(fn (string $key): string => $definitions[$key]['field_key'])
            ->values()
            ->all();
    }

    protected static function writeXlsx(string $path, array $sheets): void
    {
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', self::contentTypesXml($sheets));
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml', self::workbookXml($sheets));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml($sheets));
        $zip->addFromString('xl/styles.xml', self::stylesXml());

        foreach (array_values($sheets) as $index => $sheet) {
            $zip->addFromString(
                'xl/worksheets/sheet'.($index + 1).'.xml',
                self::worksheetXml($sheet['rows'])
            );
        }

        $zip->close();
    }

    protected static function worksheetXml(array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetData>';

        foreach ($rows as $rowIndex => $row) {
            $excelRow = $rowIndex + 1;
            $xml .= '<row r="'.$excelRow.'">';

            foreach (array_values($row) as $columnIndex => $value) {
                $cell = self::columnName($columnIndex + 1).$excelRow;
                $xml .= '<c r="'.$cell.'" s="1" t="inlineStr"><is><t>'.self::xmlValue($value).'</t></is></c>';
            }

            $xml .= '</row>';
        }

        return $xml.'</sheetData></worksheet>';
    }

    protected static function columnName(int $index): string
    {
        $name = '';

        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)).$name;
            $index = intdiv($index, 26);
        }

        return $name;
    }

    protected static function xmlValue(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }

    protected static function contentTypesXml(array $sheets): string
    {
        $overrides = collect(array_keys($sheets))
            ->map(fn (int $index): string => '<Override PartName="/xl/worksheets/sheet'.($index + 1).'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>')
            ->implode('');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .$overrides
            .'</Types>';
    }

    protected static function workbookXml(array $sheets): string
    {
        $sheetXml = collect(array_values($sheets))
            ->map(fn (array $sheet, int $index): string => '<sheet name="'.self::xmlValue(self::sheetName($sheet['name'])).'" sheetId="'.($index + 1).'" r:id="rId'.($index + 1).'"/>')
            ->implode('');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheetXml.'</sheets>'
            .'</workbook>';
    }

    protected static function workbookRelsXml(array $sheets): string
    {
        $relationships = collect(array_keys($sheets))
            ->map(fn (int $index): string => '<Relationship Id="rId'.($index + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.($index + 1).'.xml"/>')
            ->implode('');

        $styleRelationId = count($sheets) + 1;

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$relationships
            .'<Relationship Id="rId'.$styleRelationId.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    protected static function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/><family val="2"/></font><font><sz val="11"/><name val="Khmer OS Siemreap"/><family val="2"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }

    protected static function sheetName(string $name): string
    {
        return substr($name, 0, 31);
    }

    protected static function joinName(?string $firstName, ?string $lastName): string
    {
        return trim(implode(' ', array_filter([(string) $firstName, (string) $lastName], fn (string $value): bool => $value !== '')));
    }

    protected static function resultStatusLabel(CandidateExitStatistic $record, ?string $status): string
    {
        if ($status === 'passed' && $record->customFormEntry) {
            return WorkflowStageMessages::passedResultStatusLabel($record->customFormEntry)
                ?? self::optionLabel('candidate_status', $status);
        }

        if (blank($status) || $status === 'pending') {
            $entry = $record->customFormEntry;

            return ($entry ? WorkflowStageMessages::waitingResultStatusLabel($entry) : null)
                ?? self::optionLabel('candidate_status', 'pending');
        }

        return self::optionLabel('candidate_status', $status);
    }

    protected static function optionLabel(string $group, ?string $value): string
    {
        if (blank($value)) {
            return '-';
        }

        return (string) (__('candidate_exit_statistics.options.'.$group.'.'.$value) ?: $value);
    }

    protected static function entryFormTypeLabel(CandidateExitStatistic $record): string
    {
        $form = $record->customFormEntry?->customForm;

        return $form?->display_name ?: self::optionLabel('form_type', $record->form_type);
    }

    protected static function dynamicReviewStatusOptions(?Builder $query = null): array
    {
        return ($query ?? CandidateExitStatisticResource::getEloquentQuery())
            ->get()
            ->map(fn (CandidateExitStatistic $record): string => self::resultStatusLabel($record, $record->candidate_status ?: 'pending'))
            ->unique()
            ->sort()
            ->mapWithKeys(fn (string $label): array => ['label:'.sha1($label) => $label])
            ->all();
    }

    protected static function applyReviewStatusFilter(Builder $query, string $status): Builder
    {
        if (! str_starts_with($status, 'label:')) {
            return $status === 'pending'
                ? $query->where(fn (Builder $pending): Builder => $pending->whereNull('candidate_status')->orWhere('candidate_status', '')->orWhere('candidate_status', 'pending'))
                : $query->where('candidate_status', $status);
        }

        $ids = (clone $query)->get()
            ->filter(fn (CandidateExitStatistic $record): bool => 'label:'.sha1(self::resultStatusLabel($record, $record->candidate_status ?: 'pending')) === $status)
            ->modelKeys();

        return $query->whereKey($ids);
    }

    protected static function dynamicFormTypeOptions(?Builder $query = null): array
    {
        $formIds = ($query ?? CandidateExitStatisticResource::getEloquentQuery())
            ->reorder()
            ->whereHas('customFormEntry')
            ->with('customFormEntry:id,custom_form_id')
            ->get(['custom_form_entry_id'])
            ->pluck('customFormEntry.custom_form_id')
            ->filter()
            ->unique()
            ->values();

        return CustomForm::query()
            ->where('is_active', true)
            ->where('slug', '!=', 'profile')
            ->whereIn('id', $formIds)
            ->orderBy('id')
            ->get(['id', 'name'])
            ->mapWithKeys(fn (CustomForm $form): array => [
                self::formFilterValue((int) $form->id) => $form->display_name,
            ])
            ->all();
    }

    protected static function applyFormTypeFilter(Builder $query, string $formType): Builder
    {
        if (str_starts_with($formType, 'form:')) {
            $formId = (int) substr($formType, 5);

            if ($formId > 0) {
                return $query->whereHas(
                    'customFormEntry',
                    fn (Builder $entryQuery): Builder => $entryQuery->where('custom_form_id', $formId),
                );
            }
        }

        return $query->where('form_type', $formType);
    }

    protected static function formFilterValue(int $formId): string
    {
        return 'form:' . $formId;
    }

    protected static function distinctOptions(string $column, ?Builder $query = null): array
    {
        $values = ($query ?? CandidateExitStatisticResource::getEloquentQuery())
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->orderBy($column)
            ->pluck($column, $column)
            ->all();

        if ($column !== 'user_type') {
            if ($column === 'major') {
                return collect($values)
                    ->mapWithKeys(fn (string $value): array => [
                        $value => FormEntryData::majorLabel(['major' => $value]),
                    ])
                    ->all();
            }

            return $values;
        }

        return collect($values)
            ->mapWithKeys(fn (string $value): array => [$value => CandidateTypeResolver::label($value)])
            ->all();
    }

    protected static function academicYearOptions(?Builder $query = null): array
    {
        return collect(self::distinctOptions('academic_year', $query))
            ->filter(fn ($year): bool => filled($year) && trim((string) $year) !== '-')
            ->sortDesc(SORT_NATURAL)
            ->all();
    }
}
