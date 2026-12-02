<?php

namespace App\Support;

use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Chanthoeun\FilamentCustomForms\Models\CustomFormField;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class StaffApplicationDataEditor
{
    private const PROTECTED_FIELDS = [
        'status', 'review_status', 'review_note', 'reviewed_by', 'reviewed_at',
        'registration_status', 'candidate_status', 'candidate_reviewed_at', 'submitted_at',
        'exam_result', 'result_status',
        'workflow_progress', 'workflow_custom_status', 'workflow_auto_completed',
        'application_received_at', 'application_received_by', 'application_candidate_type',
        'candidate_id', 'candidate_identifier', 'form_selection',
        'payment_status', 'payment_completed', 'paid_at', 'paid_amount',
    ];

    public static function canEdit(CustomFormEntry $entry): bool
    {
        return CustomFormEntryResource::currentUserCanManageForms() && Gate::allows('update', $entry);
    }

    public static function update(CustomFormEntry $entry, array $data): CustomFormEntry
    {
        abort_unless(CustomFormEntryResource::currentUserCanManageForms(), 403);

        return DB::transaction(function () use ($entry, $data): CustomFormEntry {
            $entry = MenuRecordVisibility::visible(CustomFormEntryResource::getEloquentQuery(), CustomFormEntryResource::HIDDEN_FLAG)
                ->lockForUpdate()->findOrFail($entry->getKey());
            Gate::authorize('update', $entry);

            $formIds = [$entry->custom_form_id];
            $selection = data_get($entry->data, 'form_selection');
            if (filled($selection)) {
                $formIds = array_merge($formIds, CustomForm::query()->where('custom_form_id', $entry->custom_form_id)
                    ->where('is_active', true)->where('menu_placement', 'sub_item')
                    ->whereRaw('LOWER(sub_item_type) = ?', [strtolower((string) $selection)])->pluck('id')->all());
            }
            $fields = CustomFormField::query()->whereIn('custom_form_id', $formIds)->pluck('name')->filter()->all();
            $fields = array_diff($fields, self::PROTECTED_FIELDS);
            $original = is_array($entry->data) ? $entry->data : [];
            $updated = array_replace($original, Arr::only($data, $fields));

            // Corrections must not run candidate resubmission or workflow snapshot hooks.
            $entry->data = $updated;
            if ($entry->isDirty('data')) {
                $entry->saveQuietly();
                CandidateStatisticsSynchronizer::syncEntry($entry);
                AuditLogger::log(
                    action: 'updated',
                    auditable: $entry,
                    oldValues: ['data' => $original],
                    newValues: ['data' => $updated],
                    description: 'Staff corrected candidate application data without changing workflow status',
                    metadata: ['module' => 'Custom Form Entries', 'entry_id' => $entry->id, 'custom_form_id' => $entry->custom_form_id],
                );
            }

            return $entry;
        });
    }
}
