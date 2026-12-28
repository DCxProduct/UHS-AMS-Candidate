<?php

namespace App\Support;

use App\Filament\Admin\Resources\NewStudentAccounts\NewStudentAccountResource;
use App\Models\AccountIdentity;
use App\Models\NewStudentAccount;
use App\Models\StudentLogin;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class StudentAccountArchive
{
    public static function setActive(NewStudentAccount $account, bool $active): void
    {
        self::change($account, $active ? 'activateAccount' : 'deactivateAccount', static function (NewStudentAccount $locked) use ($active): array {
            if ($active && $locked->archived_at !== null) {
                throw ValidationException::withMessages([
                    'account' => __('new_student_accounts.notifications.restore_before_activation'),
                ]);
            }

            return $locked->is_active === $active ? [] : ['is_active' => $active];
        });
    }

    /** Keep authoritative archive state while the surrounding save holds its locks. */
    public static function protectState(Model $account): void
    {
        if ((! $account instanceof NewStudentAccount && ! $account instanceof StudentLogin)
            || ! Schema::hasColumn('new_student_accounts', 'archived_at')
            || ! Schema::hasColumn('new_student_accounts', 'auth_id')) {
            return;
        }
        if (! $account->exists) {
            if ($account->getAttribute('archived_at') !== null) {
                $account->setAttribute('is_active', false);
            }

            return;
        }

        $query = DB::table('new_student_accounts');
        if ($account instanceof StudentLogin) {
            $query->where('auth_id', $account->getKey());
        } else {
            $query->where('id', $account->getKey());
        }
        $authId = (clone $query)->value('auth_id');
        self::lockIdentity($authId);
        $stored = $query->lockForUpdate()->first(['archived_at']);
        if ($stored === null) {
            return;
        }

        $account->setAttribute('archived_at', $stored->archived_at);
        if ($stored->archived_at !== null) {
            $account->setAttribute('is_active', false);
        }
    }

    private static function change(NewStudentAccount $account, string $action, Closure $changes): void
    {
        DB::transaction(static function () use ($account, $action, $changes): void {
            $authId = DB::table('new_student_accounts')->where('id', $account->getKey())->value('auth_id');
            self::lockIdentity($authId);
            $locked = NewStudentAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
            abort_unless(auth()->user()?->registration_type === 'admin'
                && NewStudentAccountResource::can($action, $locked), 403);

            $attributes = $changes($locked);
            if ($attributes !== []) {
                DB::table('new_student_accounts')->where('id', $locked->getKey())
                    ->update([...$attributes, 'updated_at' => now()]);
                AuditLogger::log(
                    action: $attributes['is_active'] ? 'activated' : 'deactivated',
                    auditable: $locked,
                    oldValues: $locked->only(array_keys($attributes)),
                    newValues: $attributes,
                );
            }
        });
        $account->refresh();
    }

    private static function lockIdentity(mixed $authId): void
    {
        if ($authId !== null) {
            AccountIdentity::query()->whereKey($authId)->lockForUpdate()->firstOrFail();
        }
    }
}
