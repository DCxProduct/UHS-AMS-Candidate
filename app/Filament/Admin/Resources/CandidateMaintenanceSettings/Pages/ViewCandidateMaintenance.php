<?php

namespace App\Filament\Admin\Resources\CandidateMaintenanceSettings\Pages;

use App\Filament\Admin\Resources\CandidateMaintenanceSettings\CandidateMaintenanceSettingResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewCandidateMaintenance extends ViewRecord
{
    protected static string $resource = CandidateMaintenanceSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')->label(__('candidate_maintenance.preview'))
                ->url(route('candidate-maintenance.preview'))->openUrlInNewTab(),
            EditAction::make(),
        ];
    }
}
