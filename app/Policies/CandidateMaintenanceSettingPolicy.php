<?php

namespace App\Policies;

use App\Models\CandidateMaintenanceSetting;
use App\Models\User;
use App\Support\LoginPortal;
use Illuminate\Foundation\Auth\User as AuthUser;

class CandidateMaintenanceSettingPolicy
{
    public function viewAny(AuthUser $user): bool
    {
        return $user instanceof User && LoginPortal::isSystemUser($user) && $user->can('ViewAny:CandidateMaintenanceSetting');
    }

    public function view(AuthUser $user, CandidateMaintenanceSetting $setting): bool
    {
        return $this->viewAny($user);
    }

    public function update(AuthUser $user, CandidateMaintenanceSetting $setting): bool
    {
        return $this->viewAny($user) && $user->can('Update:CandidateMaintenanceSetting');
    }

    public function create(AuthUser $user): bool
    {
        return false;
    }

    public function delete(AuthUser $user, CandidateMaintenanceSetting $setting): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $user): bool
    {
        return false;
    }
}
