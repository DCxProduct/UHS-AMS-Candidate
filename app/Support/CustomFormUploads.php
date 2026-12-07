<?php

namespace App\Support;

use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class CustomFormUploads
{
    public static function configure(FileUpload $upload, int $formId, int $fieldId): FileUpload
    {
        return $upload
            ->directory(fn (?CustomFormEntry $record): string => self::directory($formId, $fieldId, $record))
            ->preserveFilenames(false)
            ->preventFilePathTampering(allowFilePathUsing: fn (string $file, ?CustomFormEntry $record): bool => self::canUsePath($file, $formId, $fieldId, $record))
            // Draft snapshots skip validation, so also check paths during dehydration.
            ->mutateDehydratedStateUsing(function (mixed $state, FileUpload $component, ?CustomFormEntry $record) use ($formId, $fieldId): mixed {
                foreach (Arr::flatten(Arr::wrap($state)) as $file) {
                    if ($file instanceof TemporaryUploadedFile || blank($file)) {
                        continue;
                    }
                    if (! is_string($file) || ! self::canUsePath($file, $formId, $fieldId, $record)) {
                        throw ValidationException::withMessages([
                            $component->getStatePath() => __('filament-forms::validation.tampered_file_path', ['attribute' => $component->getLabel()]),
                        ]);
                    }
                }

                return $state;
            });
    }

    public static function directory(int $formId, int $fieldId, ?CustomFormEntry $record = null): string
    {
        $ownerId = $record?->created_by ?: auth()->id();
        abort_unless(filled($ownerId), 403);
        $formId = (int) ($record?->custom_form_id ?: $formId);
        $base = trim((string) config('filament-custom-forms.uploads.directory', 'custom-form-uploads'), '/');

        return $base.'/candidates/'.(int) $ownerId.'/forms/'.$formId.'/fields/'.$fieldId;
    }

    public static function canUsePath(string $path, int $formId, int $fieldId, ?CustomFormEntry $record = null): bool
    {
        $files = app(CustomFormEntryFiles::class);
        $normalized = $files->normalizePath($path);
        if ($normalized === null) {
            return false;
        }

        $directory = self::directory($formId, $fieldId, $record).'/';
        if (str_starts_with($normalized, $directory)
            && ! str_contains(substr($normalized, strlen($directory)), '/')) {
            return true;
        }

        $ownerId = $record?->created_by ?: auth()->id();
        if (! filled($ownerId)) {
            return false;
        }

        // Keep existing uploads and legitimate prefill from this candidate's Profile.
        // Never authorize a path merely because it exists in the shared upload folder.
        foreach (CustomFormEntry::query()->where('created_by', $ownerId)->cursor() as $ownedEntry) {
            foreach ($files->files($ownedEntry) as $file) {
                if ($file['path'] === $normalized) {
                    return true;
                }
            }
        }

        return false;
    }
}
