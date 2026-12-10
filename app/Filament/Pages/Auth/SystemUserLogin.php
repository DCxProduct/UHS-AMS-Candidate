<?php

namespace App\Filament\Pages\Auth;

use Illuminate\Contracts\Support\Htmlable;

class SystemUserLogin extends Login
{
    protected function isSystemUserLogin(): bool
    {
        return true;
    }

    public function getHeading(): string|Htmlable
    {
        return __('login_portals.system_heading');
    }

    protected function loginIdentifierLabel(): string
    {
        return __('login_portals.system_identifier');
    }

    protected function loginIdentifierPlaceholder(): string
    {
        return __('login_portals.system_identifier_placeholder');
    }
}
