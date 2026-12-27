<?php

namespace App\Filament\Admin\Resources\CandidateSubmitPopupSettings\Pages;

use App\Filament\Admin\Resources\CandidateSubmitPopupSettings\CandidateSubmitPopupSettingResource;
use App\Models\CandidateSubmitPopupSetting;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class CreateCandidateSubmitPopupSetting extends CreateRecord
{
    protected static string $resource = CandidateSubmitPopupSettingResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    protected int $createdRecordsCount = 0;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $defaults = CandidateSubmitPopupSetting::singleton();

        foreach ([
            'title_en', 'title_km', 'description_en', 'description_km',
            'confirm_label_en', 'confirm_label_km', 'cancel_label_en', 'cancel_label_km',
        ] as $field) {
            $data[$field] ??= $defaults->{$field};
        }

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        $formIds = $data['custom_form_ids'];
        $content = Arr::except($data, ['custom_form_ids', 'custom_form_id']);
        $firstRecord = null;

        foreach ($formIds as $formId) {
            $record = parent::handleRecordCreation([...$content, 'custom_form_id' => $formId]);
            $firstRecord ??= $record;
        }

        $this->createdRecordsCount = count($formIds);

        return $firstRecord;
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return $this->createdRecordsCount > 1
            ? __('candidate_submit_popup_settings.created_multiple', ['count' => $this->createdRecordsCount])
            : parent::getCreatedNotificationTitle();
    }

    protected function getRedirectUrl(): string
    {
        return CandidateSubmitPopupSettingResource::getUrl('index');
    }
}
