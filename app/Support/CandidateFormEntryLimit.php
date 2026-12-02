<?php

namespace App\Support;

use App\Models\User;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CandidateFormEntryLimit
{
    public static function applies(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->registration_type === 'student'
            && ! $user->hasEffectiveRole(StaffRoles::STAFF);
    }

    public static function existing(int|string|null $formId): ?CustomFormEntry
    {
        if (! self::applies() || ! $formId) {
            return null;
        }

        $columns = array_intersect(['created_by', 'user_id', 'created_by_id'], Schema::getColumnListing('custom_form_entries'));
        if ($columns === []) {
            return null;
        }

        return MenuRecordVisibility::visible(CustomFormEntry::query(), 'hidden_from_form_entries')
            ->where('custom_form_id', $formId)
            ->where(function ($query) use ($columns): void {
                foreach ($columns as $column) {
                    $query->orWhere($column, auth()->id());
                }
            })
            ->latest('id')->first();
    }

    public static function create(int|string $formId, Closure $create): mixed
    {
        if (! self::applies()) {
            return $create();
        }

        return DB::transaction(function () use ($formId, $create) {
            // Lock an existing row so two tabs cannot both pass an empty-entry check.
            auth()->user()->newQuery()->whereKey(auth()->id())->lockForUpdate()->firstOrFail();
            if (self::existing($formId)) {
                $message = __('candidate_form_entries.already_created');
                Notification::make()->title($message)->warning()->send();
                throw ValidationException::withMessages(['custom_form_id' => $message]);
            }

            return $create();
        });
    }
}
