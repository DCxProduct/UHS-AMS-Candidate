<?php

namespace App\Filament\Admin\Resources\GuideBooks\Pages;

use App\Filament\Admin\Resources\GuideBooks\GuideBookResource;
use App\Models\GuideBook;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;

class EditGuideBook extends EditRecord
{
    protected static string $resource = GuideBookResource::class;

    public function getTitle(): string
    {
        return __('guide_books.'.$this->getRecord()->audience.'_guide');
    }

    public static function audienceActions(): array
    {
        return collect([GuideBook::SYSTEM, GuideBook::CANDIDATE])->map(fn (string $audience): Action => Action::make($audience.'GuideBook')->label(__('guide_books.'.$audience.'_guide'))
            ->color($audience === GuideBook::SYSTEM ? 'danger' : 'primary')->url(GuideBookResource::getUrl('index', ['audience' => $audience])))->all();
    }

    protected function getHeaderActions(): array
    {
        return static::audienceActions();
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // The record's audience is fixed; changing a title/file must never move it to the other portal.
        unset($data['audience']);

        return $data;
    }
}
