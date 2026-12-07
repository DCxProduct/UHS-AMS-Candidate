<?php

namespace Chanthoeun\FilamentDocumentBuilder\Resources\DocumentTemplateResource\Actions;

use App\Support\FilamentActionPermissions;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Chanthoeun\FilamentDocumentBuilder\Models\DocumentTemplate;
use Chanthoeun\FilamentDocumentBuilder\Resources\DocumentTemplateResource;
use Chanthoeun\FilamentDocumentBuilder\Services\DocumentRenderer;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

class PreviewDocumentTemplateAction
{
    public static function make(): Action
    {
        return Action::make('preview_pdf')
            ->label(__('filament-document-builder::document-builder.labels.preview_pdf'))
            ->icon('heroicon-o-eye')
            ->color('info')
            ->visible(fn (): bool => FilamentActionPermissions::canForResource(DocumentTemplateResource::class, 'preview_pdf'))
            ->action(function (DocumentTemplate $record) {
                FilamentActionPermissions::abortUnlessCanForResource(DocumentTemplateResource::class, 'preview_pdf');

                if (empty($record->model_class)) {
                    Notification::make()
                        ->title(__('filament-document-builder::document-builder.labels.no_model_selected_title'))
                        ->body(__('filament-document-builder::document-builder.labels.no_model_selected_body'))
                        ->warning()
                        ->send();

                    return;
                }

                $data = [];

                if (class_exists($record->model_class)) {
                    $query = $record->model_class::query();
                    if (is_a($record->model_class, CustomFormEntry::class, true) && filled($record->custom_form_id)) {
                        $query->where('custom_form_id', $record->custom_form_id);
                    }

                    // A layout preview does not require a saved application or create a sample record.
                    $data = $query->first() ?? [];
                }

                $renderer = app(DocumentRenderer::class);
                $pdf = $renderer->renderPreview($record, $data);

                return response()->streamDownload(function () use ($pdf) {
                    echo $pdf->output();
                }, 'preview.pdf');
            });
    }
}
