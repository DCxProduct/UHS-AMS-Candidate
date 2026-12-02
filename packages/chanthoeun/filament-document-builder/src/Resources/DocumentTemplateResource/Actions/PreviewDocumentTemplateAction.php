<?php

namespace Chanthoeun\FilamentDocumentBuilder\Resources\DocumentTemplateResource\Actions;

use App\Support\FilamentActionPermissions;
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
                    $sampleRecord = $record->model_class::first();

                    if ($sampleRecord) {
                        $data = $sampleRecord;
                    } else {
                        Notification::make()
                            ->title(__('filament-document-builder::document-builder.labels.no_records_found_title'))
                            ->body(__('filament-document-builder::document-builder.labels.no_records_found_body', [
                                'model' => $record->model_class,
                            ]))
                            ->warning()
                            ->send();

                        return;
                    }
                }

                $renderer = app(DocumentRenderer::class);
                $pdf = $renderer->renderPreview($record, $data);

                return response()->streamDownload(function () use ($pdf) {
                    echo $pdf->output();
                }, 'preview.pdf');
            });
    }
}
