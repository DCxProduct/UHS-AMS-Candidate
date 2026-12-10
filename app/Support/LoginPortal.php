<?php

namespace App\Support;

use App\Models\User;

final class LoginPortal
{
    public static function isSystemUser(?User $user): bool
    {
        return $user !== null && ((string) $user->registration_type === 'admin'
            || $user->hasEffectiveRole(StaffRoles::STAFF));
    }

    public static function loginUrl(?User $user): string
    {
        return self::isSystemUser($user) ? '/admin/login' : '/login';
    }
}
