<?php

namespace App\Filament\Admin\Resources\CandidateMaintenanceSettings\Pages;

use App\Filament\Admin\Resources\CandidateMaintenanceSettings\CandidateMaintenanceSettingResource;
use App\Http\Controllers\CandidateMaintenanceController;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Livewire\Attributes\Locked;

class EditCandidateMaintenance extends EditRecord
{
    protected static string $resource = CandidateMaintenanceSettingResource::class;

    #[Locked]
    public string $previewHtml = '';

    public function getTitle(): string
    {
        return __('candidate_maintenance.navigation');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')->label(__('candidate_maintenance.preview'))
                ->authorize(fn (): bool => static::getResource()::canEdit($this->getRecord()))
                ->modalWidth('7xl')->modalSubmitAction(false)
                ->modalCancelActionLabel(__('app.close'))
                ->mountUsing(function (): void {
                    $draft = clone $this->getRecord();
                    $draft->fill($this->form->getState());
                    $this->previewHtml = CandidateMaintenanceController::draftPage($draft);
                })
                ->modalContent(fn () => view('candidate-maintenance.draft-preview', ['html' => $this->previewHtml])),
        ];
    }
}
