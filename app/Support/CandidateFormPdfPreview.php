<?php

namespace App\Support;

use App\Models\User;
use Carbon\Exceptions\InvalidFormatException;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Chanthoeun\FilamentDocumentBuilder\Models\DocumentTemplate;
use Chanthoeun\FilamentDocumentBuilder\Services\DocumentRenderer;
use DateTimeInterface;
use Filament\Forms\Components\DateTimePicker;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CandidateFormPdfPreview
{
    public static function formState(Schema $form): array
    {
        $raw = $form->getRawState();
        $raw = is_array($raw) ? $raw : $raw->toArray();
        $path = $form->getStatePath();
        $state = [];
        if (filled($path)) {
            data_set($state, $path, $raw);
        } else {
            $state = $raw;
        }

        // Use the same field casts as saving, including disabled and nested date fields.
        // Do not run validation or before-dehydration hooks, which would save uploads.
        foreach ($form->getFlatComponents(withActions: false, withHidden: true) as $component) {
            if (! $component instanceof DateTimePicker || ! Arr::has($state, $component->getStatePath())) {
                continue;
            }
            $value = data_get($state, $component->getStatePath());
            try {
                $formatted = $component->getStateToDehydrate($value instanceof DateTimeInterface ? clone $value : $value);
            } catch (InvalidFormatException) {
                continue;
            }
            foreach ($formatted as $fieldPath => $fieldValue) {
                data_set($state, $fieldPath, $fieldValue);
            }
        }

        return filled($path) ? data_get($state, $path, []) : $state;
    }

    public static function isCandidate(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->registration_type === 'student'
            && ! (method_exists($user, 'hasEffectiveStaffRole') && $user->hasEffectiveStaffRole());
    }

    public function download(CustomForm $form, array $data, ?CustomFormEntry $entry = null): ?StreamedResponse
    {
        abort_unless(self::isCandidate(), 403);
        $user = auth()->user();
        $form = CustomForm::query()->findOrFail($form->getKey());
        abort_unless($form->is_active && CustomFormEntryResource::canCurrentUserAccessForm($form), 403);

        if ($entry !== null) {
            $entry = CustomFormEntry::query()->findOrFail($entry->getKey());
            abort_unless((string) $entry->created_by === (string) $user->getKey()
                && (string) $entry->custom_form_id === (string) $form->getKey(), 403);
            Gate::authorize('view', $entry);
        } else {
            Gate::authorize('create', [CustomFormEntry::class, $form]);
        }

        $workflow = ClosingDateWorkflow::checkByCustomFormId($form->getKey());
        abort_unless($workflow['can_open_form'] ?? true, 403);

        $template = DocumentTemplate::query()->where('type', 'custom_form_'.$form->getKey())->first();
        if (! $template || blank($template->content)) {
            Notification::make()->title(__('candidate_form_preview.template_unavailable'))->warning()->send();

            return null;
        }

        // Browser file paths must refer to this candidate's saved files or current temporary uploads.
        $allowedFiles = CustomFormEntry::query()->where('created_by', $user->getKey())->pluck('data')
            ->flatMap(fn ($values): array => Arr::flatten(is_array($values) ? $values : []))
            ->filter(fn ($value): bool => is_string($value))->all();
        $data = $this->prepareData($data, $allowedFiles);
        $preview = $entry ? clone $entry : new CustomFormEntry;
        $preview->forceFill([
            'custom_form_id' => $form->getKey(),
            'created_by' => $user->getKey(),
            'data' => array_replace(is_array($entry?->data) ? $entry->data : [], $data),
        ])->setRelation('customForm', $form)->setRelation('creator', $user);

        $template = clone $template;
        // Global sample-record sources used by staff template previews must not expose other candidates.
        $template->extra_data_sources = [];
        $template->page_settings = array_merge($template->page_settings ?? [], [
            'show_watermark' => false,
            'watermark' => '',
        ]);
        $pdf = app(DocumentRenderer::class)->renderPreview($template, $preview);

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf->output();
        }, 'form-'.$form->getKey().'-preview.pdf');
    }

    private function prepareData(array $data, array $allowedFiles): array
    {
        foreach ($data as $key => $value) {
            if ($value instanceof TemporaryUploadedFile) {
                $mime = $value->getMimeType();
                $data[$key] = in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)
                    && $value->getSize() <= 10 * 1024 * 1024
                    ? 'data:'.$mime.';base64,'.base64_encode($value->get()) : null;
            } elseif (is_array($value)) {
                $data[$key] = $this->prepareData($value, $allowedFiles);
            } elseif (is_string($value) && (preg_match('/\.(jpe?g|png|webp|gif)$/i', $value) || str_starts_with($value, 'data:image/'))
                && ! in_array($value, $allowedFiles, true)) {
                $data[$key] = null;
            } elseif (is_object($value)) {
                $data[$key] = null;
            }
        }

        return $data;
    }
}
