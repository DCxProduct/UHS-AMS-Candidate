<?php

namespace App\Filament\Admin\Resources\NewStudentAccounts\Pages;

use App\Filament\Admin\Resources\NewStudentAccounts\NewStudentAccountResource;
use App\Filament\Concerns\InteractsWithAccountClearData;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListNewStudentAccounts extends ListRecords
{
    use InteractsWithAccountClearData;

    protected static string $resource = NewStudentAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make(), $this->clearDataAction()];
    }
}
