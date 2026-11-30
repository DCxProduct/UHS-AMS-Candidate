<?php

namespace App\Support;

use App\Filament\Admin\Resources\CandidateLists\CandidateListResource;
use App\Filament\Admin\Resources\NewStudentAccounts\NewStudentAccountResource;
use App\Models\AccountIdentity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class AccountDataClear
{
    public static function run(string $resource, Builder $query, string $mode): int
    {
        self::authorize($resource, $mode === 'restore' ? 'restore_any' : 'clear_data');
        Validator::make(['mode' => $mode], ['mode' => ['required', Rule::in(['soft', 'hard', 'restore'])]])->validate();
        $isStudent = $resource === NewStudentAccountResource::class;
        $table = $isStudent ? 'new_student_accounts' : 'users';
        $key = $isStudent ? 'auth_id' : 'id';

        return DB::transaction(function () use ($resource, $query, $mode, $isStudent, $table, $key): int {
            $count = 0;
            // Match the identity-first locking order used by AMS account transfers.
            foreach ((clone $query)->reorder()->orderBy($table.'.id')->get() as $record) {
                $authId = $record->getAttribute($key);
                $identity = AccountIdentity::query()->whereKey($authId)->lockForUpdate()->first();
                if ($identity === null || $identity->storage !== ($isStudent ? 'student' : 'candidate')) {
                    continue;
                }
                $locked = (clone $query)->whereKey($record->getKey())->lockForUpdate()->first();
                if ($locked === null || (! $isStudent && $locked->registration_type !== 'student')) {
                    continue;
                }

                if ($mode === 'hard') {
                    // Import receipts restrict deletion of their student account.
                    if ($isStudent) {
                        DB::table('ams_excel_account_receipts')->where('new_student_account_id', $locked->getKey())->delete();
                    }
                    foreach (['model_has_roles', 'model_has_permissions'] as $pivot) {
                        DB::table(config('permission.table_names.'.$pivot, $pivot))
                            ->where('model_type', User::class)->where('model_id', $authId)->delete();
                    }
                    // Existing FKs retain applications/payments and null their account references.
                    $identity->delete();
                } elseif ($isStudent) {
                    if (($mode === 'restore') !== ($locked->archived_at !== null)) {
                        continue;
                    }
                    // Student archive state also blocks existing sessions and AMS reactivation.
                    DB::table($table)->where('id', $locked->getKey())->update([
                        'archived_at' => $mode === 'soft' ? now() : null,
                        'is_active' => false,
                        'updated_at' => now(),
                    ]);
                } elseif ($mode === 'restore') {
                    if (! $locked->trashed()) {
                        continue;
                    }
                    $locked->restore();
                } else {
                    if ($locked->trashed()) {
                        continue;
                    }
                    $locked->delete();
                }
                $count++;
            }

            AuditLogger::log(
                action: $mode === 'restore' ? 'restored' : 'cleared',
                description: ($mode === 'restore' ? 'Restored' : 'Cleared').' '.$resource::getPluralModelLabel().' ('.$count.' records)',
                metadata: ['module' => $isStudent ? 'New Student Accounts' : 'Candidate Lists', 'mode' => $mode, 'count' => $count],
            );

            return $count;
        });
    }

    public static function allowed(string $resource, string $action): bool
    {
        return in_array($resource, [NewStudentAccountResource::class, CandidateListResource::class], true)
            && auth()->user()?->registration_type === 'admin'
            && $resource::canAccess()
            && FilamentActionPermissions::canForResource($resource, $action);
    }

    private static function authorize(string $resource, string $action): void
    {
        abort_unless(self::allowed($resource, $action), 403);
    }
}
