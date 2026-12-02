<?php

namespace App\Filament\Actions;

use App\Support\CandidateFormPdfPreview;
use Closure;
use Filament\Actions\Action;

class PreviewCandidateFormAction
{
    public static function make(Closure $form, Closure $data, ?Closure $entry = null): Action
    {
        return Action::make('preview_pdf')
            ->label(__('candidate_form_preview.button'))
            ->icon('heroicon-o-eye')
            ->color('info')
            ->visible(fn (): bool => CandidateFormPdfPreview::isCandidate() && $form() !== null)
            ->action(fn () => app(CandidateFormPdfPreview::class)->download($form(), $data(), $entry ? $entry() : null));
    }
}
