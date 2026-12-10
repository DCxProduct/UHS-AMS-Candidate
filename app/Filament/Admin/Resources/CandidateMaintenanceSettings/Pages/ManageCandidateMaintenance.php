<?php

namespace App\Filament\Admin\Resources\CandidateMaintenanceSettings\Pages;

use App\Filament\Admin\Resources\CandidateMaintenanceSettings\CandidateMaintenanceSettingResource;
use App\Models\CandidateMaintenanceSetting;
use Filament\Resources\Pages\Page;

class ManageCandidateMaintenance extends Page
{
    protected static string $resource = CandidateMaintenanceSettingResource::class;

    protected string $view = 'filament.resources.guide-books.manage';

    public function mount(): void
    {
        abort_unless(static::getResource()::canViewAny(), 403);
        $setting = CandidateMaintenanceSetting::findOrFail(1);
        $page = static::getResource()::canEdit($setting) ? 'edit' : 'view';
        $this->redirect(static::getResource()::getUrl($page, ['record' => $setting]));
    }
}
