<?php

namespace App\Filament\Admin\Resources\ClosingDates\Pages;

use App\Filament\Admin\Resources\ClosingDates\ClosingDateResource;
use App\Support\AuditLogger;
use App\Support\FilamentActionPermissions;
use App\Support\NotOpenNotice;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Arr;

class ListClosingDates extends ListRecords
{
    protected static string $resource = ClosingDateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->notOpenNoticeAction(),
            CreateAction::make()
                ->label(__('closing_dates.create')),
            Action::make('clear_data')
                ->label(__('app.clear_data'))
                ->color('danger')
                ->visible(fn (): bool => FilamentActionPermissions::canForResource(ClosingDateResource::class, 'clear_data'))
                ->requiresConfirmation()
                ->modalHeading(__('app.clear_data'))
                ->modalDescription(__('closing_dates.clear_data_confirm'))
                ->modalSubmitActionLabel(__('app.clear_data'))
                ->modalCancelActionLabel(__('app.cancel'))
                ->alpineClickHandler(<<<'JS'
                    const table = document.querySelector('.fi-ta');
                    const tableData = table?._x_dataStack?.find((data) => data.selectedRecords instanceof Set);

                    $wire.mountAction('clear_data', {
                        selectedRecordKeys: tableData ? [...tableData.selectedRecords] : [],
                        isTrackingDeselectedRecords: tableData ? tableData.isTrackingDeselectedRecords : false,
                        deselectedRecordKeys: tableData ? [...tableData.deselectedRecords] : [],
                    });
                JS)
                ->action(fn (array $arguments) => $this->clearDataFromTableSelection(
                    $arguments['selectedRecordKeys'] ?? [],
                    (bool) ($arguments['isTrackingDeselectedRecords'] ?? false),
                    $arguments['deselectedRecordKeys'] ?? [],
                )),
        ];
    }

    protected function notOpenNoticeAction(): Action
    {
        return Action::make('not_open_notice')
            ->label(__('not_open_notice.settings'))
            ->icon('heroicon-o-calendar-days')
            ->visible(fn (): bool => FilamentActionPermissions::canForResource(ClosingDateResource::class, 'update'))
            ->modalHeading(__('not_open_notice.settings'))
            ->modalDescription(__('not_open_notice.description'))
            ->modalSubmitActionLabel(__('app.save'))
            ->fillForm(fn (): array => [...NotOpenNotice::withDefaults(NotOpenNotice::settings()), 'is_active' => (bool) (NotOpenNotice::settings()['is_active'] ?? true)])
            ->schema([
                Grid::make(['default' => 2])->schema([
                    TextInput::make('heading_en')
                        ->label(__('submission_next_steps.heading_en'))->maxLength(255),
                    TextInput::make('heading_km')
                        ->label(__('submission_next_steps.heading_km'))->maxLength(255),
                    TextInput::make('title_en')
                        ->label(__('candidate_submit_popup_settings.fields.title_en'))
                        ->placeholder(__('app.application_not_open_title'))->maxLength(255),
                    TextInput::make('title_km')
                        ->label(__('candidate_submit_popup_settings.fields.title_km'))
                        ->placeholder(__('app.application_not_open_title'))->maxLength(255),
                    Textarea::make('message_en')
                        ->label(__('not_open_notice.message_en'))->rows(5)->maxLength(10000),
                    Textarea::make('message_km')
                        ->label(__('not_open_notice.message_km'))->rows(5)->maxLength(10000),
                    TextInput::make('button_label_en')
                        ->label(__('not_open_notice.button_label_en'))
                        ->placeholder(__('navigation.dashboard'))->maxLength(100),
                    TextInput::make('button_label_km')
                        ->label(__('not_open_notice.button_label_km'))
                        ->placeholder(__('navigation.dashboard'))->maxLength(100),
                ]),
                Toggle::make('is_active')->label(__('not_open_notice.enabled'))->default(true),
            ])
            ->action(function (array $data): void {
                FilamentActionPermissions::abortUnlessCanForResource(ClosingDateResource::class, 'update');
                $settings = Arr::only($data, ['is_active', ...NotOpenNotice::TEXT_FIELDS]);
                $setting = NotOpenNotice::updateSettings($settings);
                $settings = $setting->settings;
                AuditLogger::log(
                    action: 'updated',
                    auditable: $setting,
                    newValues: ['not_open_notice' => $settings],
                    description: 'Updated shared candidate notice before application opening',
                    metadata: ['module' => 'Closing Dates'],
                );
                Notification::make()->title(__('not_open_notice.saved'))->success()->send();
            });
    }

    public function clearDataFromTableSelection(
        array $selectedRecordKeys = [],
        bool $isTrackingDeselectedRecords = false,
        array $deselectedRecordKeys = [],
    ): void {
        FilamentActionPermissions::abortUnlessCanForResource(ClosingDateResource::class, 'clear_data');

        $query = $this->getFilteredTableQuery();

        if ($isTrackingDeselectedRecords) {
            if (filled($deselectedRecordKeys)) {
                $query->whereKeyNot($deselectedRecordKeys);
            }
        } elseif (filled($selectedRecordKeys)) {
            $query->whereKey($selectedRecordKeys);
        }

        $count = $query->toBase()->delete();

        AuditLogger::log(
            action: 'cleared',
            description: 'Cleared Closing Dates ('.$count.' records)',
            metadata: ['module' => 'Closing Dates'],
        );

        $this->selectedTableRecords = [];
        $this->deselectedTableRecords = [];
        $this->isTrackingDeselectedTableRecords = false;
        $this->resetPage();
        $this->flushCachedTableRecords();
        $this->dispatch('$refresh');
    }
}
