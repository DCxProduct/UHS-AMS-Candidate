<?php

namespace Chanthoeun\FilamentDocumentBuilder\Resources\DocumentTemplateResource\Pages;

use Chanthoeun\FilamentDocumentBuilder\Resources\DocumentTemplateResource;
use Chanthoeun\FilamentDocumentBuilder\Resources\DocumentTemplateResource\Actions\PreviewDocumentTemplateAction;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditDocumentTemplate extends EditRecord
{
    protected static string $resource = DocumentTemplateResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (isset($data['custom_form_id'])) {
            $data['custom_form_id'] = $data['custom_form_id'] ? (int) $data['custom_form_id'] : null;
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            PreviewDocumentTemplateAction::make(),
            Actions\DeleteAction::make(),
        ];
    }
}
