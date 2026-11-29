<?php

namespace App\Filament\Admin\Resources\MessagingSettings\Pages;

use App\Filament\Admin\Resources\MessagingSettings\MessagingSettingResource;
use App\Models\MessagingSetting;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Artisan;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * @property MessagingSetting $record
 */
class EditMessagingSetting extends EditRecord
{
    protected static string $resource = MessagingSettingResource::class;

    #[Locked]
    public array $unreadableSecrets = [];

    public function getTitle(): string|Htmlable
    {
        return __('messaging_settings.resource_label');
    }

    public function getBreadcrumb(): string
    {
        return __('messaging_settings.resource_label');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->unreadableSecrets = [];

        foreach (MessagingSetting::SECRETS as $column) {
            try {
                $data[$column] = $this->getRecord()->getAttribute($column);
            } catch (DecryptException) {
                $data[$column] = null;
                $this->unreadableSecrets[] = $column;
            }
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        foreach (MessagingSetting::SECRETS as $column) {
            if (blank($data[$column] ?? null)) {
                try {
                    $this->getRecord()->getAttribute($column);
                    $data[$column] = null;
                } catch (DecryptException) {
                    // An empty recovery field must preserve the original ciphertext.
                    unset($data[$column]);
                }
            }
        }

        return $data;
    }

    protected function afterSave(): void
    {
        MessagingSetting::applyToConfig();

        try {
            Artisan::call('queue:restart');
        } catch (Throwable $exception) {
            report($exception);
        }

        $this->fillForm();
    }

    protected function getRedirectUrl(): ?string
    {
        return null;
    }
}
