<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AuditLog;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class AuditLogPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:AuditLog');
    }

    public function view(AuthUser $authUser, AuditLog $auditLog): bool
    {
        return $this->viewAny($authUser);
    }

    public function downloadExcel(AuthUser $authUser): bool
    {
        return $this->viewAny($authUser) && $authUser->can('DownloadExcel:AuditLog');
    }

    public function manageBackups(AuthUser $authUser): bool
    {
        return $this->viewAny($authUser) && $authUser->can('ManageBackups:AuditLog');
    }

    public function create(AuthUser $authUser): bool
    {
        return false;
    }

    public function update(AuthUser $authUser, AuditLog $auditLog): bool
    {
        return false;
    }

    public function delete(AuthUser $authUser, AuditLog $auditLog): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }
}
