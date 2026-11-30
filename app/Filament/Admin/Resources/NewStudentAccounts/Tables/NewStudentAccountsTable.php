<?php

namespace App\Filament\Admin\Resources\NewStudentAccounts\Tables;

use App\Filament\Admin\Resources\NewStudentAccounts\NewStudentAccountResource;
use App\Models\NewStudentAccount;
use App\Support\AccountDataClear;
use App\Support\CaseInsensitiveSearch;
use App\Support\LocalizedDate;
use App\Support\LocalizedNumber;
use App\Support\NotificationLanguage;
use App\Support\StudentAccountArchive;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class NewStudentAccountsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->selectable(fn (): bool => AccountDataClear::allowed(NewStudentAccountResource::class, 'clear_data')
                || AccountDataClear::allowed(NewStudentAccountResource::class, 'restore_any'))
            ->filters([
                SelectFilter::make('account_state')
                    ->label(__('account_clear_data.status'))
                    ->native(false)
                    ->searchable()
                    ->preload()
                    ->options(['deleted' => __('account_clear_data.deleted')])
                    ->placeholder(__('filament-forms::components.select.placeholder'))
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? 'current') {
                        'deleted' => $query->whereNotNull('new_student_accounts.archived_at'),
                        default => $query->whereNull('new_student_accounts.archived_at'),
                    }),
                SelectFilter::make('is_active')
                    ->label(__('new_student_accounts.fields.is_active'))
                    ->placeholder(__('new_student_accounts.filters.all'))
                    ->options([
                        '1' => __('new_student_accounts.filters.active'),
                        '0' => __('new_student_accounts.filters.inactive'),
                    ])
                    ->native(false)
                    ->searchable()
                    ->preload()
                    ->query(fn (Builder $query, array $data): Builder => match ((string) ($data['value'] ?? '')) {
                        '1' => $query->where('is_active', true),
                        '0' => $query->where('is_active', false),
                        default => $query,
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(4)
            ->deferFilters(false)
            ->filtersApplyAction(fn (Action $action): Action => $action->hidden())
            ->searchPlaceholder(__('new_student_accounts.search'))
            ->defaultSort('id', 'desc')
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->recordUrl(fn (NewStudentAccount $record): ?string => $record->archived_at === null && NewStudentAccountResource::canEdit($record)
                ? NewStudentAccountResource::getUrl('edit', ['record' => $record])
                : null)
            ->columns([
                TextColumn::make('row_number')
                    ->label(__('new_student_accounts.fields.row_number'))
                    ->rowIndex()
                    ->formatStateUsing(fn ($state): string => LocalizedNumber::digits($state))
                    ->alignCenter()
                    ->width('60px'),
                TextColumn::make('student_id')
                    ->label(__('new_student_accounts.fields.student_id'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label(__('new_student_accounts.fields.email'))
                    ->placeholder('-')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone')
                    ->label(__('new_student_accounts.fields.phone'))
                    ->placeholder('-')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('first_name_latin')
                    ->label(__('new_student_accounts.fields.first_name_latin'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('last_name_latin')
                    ->label(__('new_student_accounts.fields.last_name_latin'))
                    ->searchable()
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label(__('new_student_accounts.fields.is_active'))
                    ->boolean()
                    ->alignCenter()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('new_student_accounts.fields.created_at'))
                    ->formatStateUsing(fn ($state): string => LocalizedDate::dayMonthYear($state))
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::applyDate($query, $query->getModel()->qualifyColumn('created_at'), $search))
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label(__('new_student_accounts.fields.updated_at'))
                    ->formatStateUsing(fn ($state): string => LocalizedDate::dayMonthYear($state))
                    ->searchable(query: fn (Builder $query, string $search): Builder => CaseInsensitiveSearch::applyDate($query, $query->getModel()->qualifyColumn('updated_at'), $search))
                    ->sortable(),
            ])
            ->toolbarActions([
                BulkAction::make('restore')
                    ->label(__('account_clear_data.restore'))
                    ->icon('heroicon-o-arrow-uturn-left')->color('success')
                    ->visible(fn ($livewire): bool => AccountDataClear::allowed(NewStudentAccountResource::class, 'restore_any')
                        && data_get($livewire->tableFilters, 'account_state.value') === 'deleted')
                    ->requiresConfirmation()
                    ->modalDescription(__('account_clear_data.restore_students_help'))
                    ->action(fn (Collection $records, $livewire) => $livewire->restoreSelectedAccounts($records->modelKeys()))
                    ->deselectRecordsAfterCompletion(),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()
                        ->label(__('new_student_accounts.actions.edit'))
                        ->visible(fn (NewStudentAccount $record): bool => $record->archived_at === null),
                    Action::make('activate_account')
                        ->label(__('new_student_accounts.actions.activate'))
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->authorize(fn (NewStudentAccount $record): bool => NewStudentAccountResource::can('activateAccount', $record))
                        ->visible(fn (NewStudentAccount $record): bool => $record->archived_at === null && ! $record->is_active)
                        ->action(function (NewStudentAccount $record): void {
                            abort_unless(NewStudentAccountResource::can('activateAccount', $record), 403);
                            StudentAccountArchive::setActive($record, true);

                            Notification::make()
                                ->title(NotificationLanguage::trans('new_student_accounts.notifications.activated'))
                                ->success()
                                ->send();
                        }),
                    Action::make('deactivate_account')
                        ->label(__('new_student_accounts.actions.deactivate'))
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->authorize(fn (NewStudentAccount $record): bool => NewStudentAccountResource::can('deactivateAccount', $record))
                        ->visible(fn (NewStudentAccount $record): bool => $record->archived_at === null && $record->is_active)
                        ->action(function (NewStudentAccount $record): void {
                            abort_unless(NewStudentAccountResource::can('deactivateAccount', $record), 403);
                            StudentAccountArchive::setActive($record, false);

                            Notification::make()
                                ->title(NotificationLanguage::trans('new_student_accounts.notifications.deactivated'))
                                ->success()
                                ->send();
                        }),
                ])
                    ->label('')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->tooltip(__('new_student_accounts.actions.actions'))
                    ->visible(fn (NewStudentAccount $record): bool => $record->archived_at === null),
            ]);
    }
}
