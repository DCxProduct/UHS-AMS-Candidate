<?php

namespace App\Filament\Admin\Resources\CandidateSubmitPopupSettings\Actions;

use App\Filament\Admin\Resources\CandidateSubmitPopupSettings\Schemas\CandidateSubmitPopupSettingForm;
use Filament\Actions\BulkAction;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class EditPopupSettingsBulkAction
{
    private const CONTENT_FIELDS = [
        'title_en', 'title_km', 'description_en', 'description_km',
        'confirm_label_en', 'confirm_label_km', 'cancel_label_en', 'cancel_label_km', 'is_active',
    ];

    public static function make(): BulkAction
    {
        return BulkAction::make('edit_popups')
            ->label(__('candidate_submit_popup_settings.bulk_edit'))
            ->icon('heroicon-o-pencil-square')
            ->authorize(fn (): bool => auth()->user()?->can('Update:CandidateSubmitPopupSetting') ?? false)
            ->modalHeading(__('candidate_submit_popup_settings.bulk_edit'))
            ->modalDescription(fn (Collection $records): string => __('candidate_submit_popup_settings.bulk_edit_description', [
                'form' => $records->first()?->customForm?->display_name,
                'count' => $records->count(),
            ]))
            ->modalSubmitActionLabel(__('candidate_submit_popup_settings.save_selected'))
            ->modalWidth(Width::FiveExtraLarge)
            ->schema(fn (Schema $schema): Schema => CandidateSubmitPopupSettingForm::configure($schema->operation('edit')))
            ->fillForm(function (Collection $records): array {
                foreach ($records as $record) {
                    Gate::authorize('update', $record);
                }

                return $records->first()?->only(self::CONTENT_FIELDS) ?? [];
            })
            ->databaseTransaction()
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data, BulkAction $action): void {
                abort_if($records->isEmpty(), 422);
                $content = Arr::only($data, self::CONTENT_FIELDS);

                foreach ($records as $record) {
                    Gate::authorize('update', $record);
                    $record->update($content);
                }

                $action->successNotificationTitle(__('candidate_submit_popup_settings.updated_multiple', [
                    'count' => $records->count(),
                ]))->success();
            });
    }
}
