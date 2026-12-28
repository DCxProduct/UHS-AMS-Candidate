<?php

namespace App\Filament\Admin\Resources\SystemUsers\Pages;

use App\Filament\Admin\Resources\SystemUsers\SystemUserResource;
use App\Support\UserTypeOptions;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

class EditSystemUser extends EditRecord
{
    protected static string $resource = SystemUserResource::class;

    public function getTitle(): string | Htmlable
    {
        return __('filament-panels::resources/pages/edit-record.title', [
            'label' => $this->getRecordTitle(),
        ]);
    }

    public function getHeading(): string | Htmlable
    {
        return $this->getTitle();
    }

    public function getRecordTitle(): string
    {
        return (string) (
            $this->record->email
            ?: $this->record->phone
            ?: $this->record->name
            ?: __('system_users.resource_label')
        );
    }

    protected function getRedirectUrl(): string
    {
        return SystemUserResource::getUrl('index');
    }

    public function getMaxContentWidth(): Width | string | null
    {
        return Width::Full;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->label(__('system_users.actions.delete'))
                ->visible(fn (): bool => ! $this->record->isProtectedAdminAccount())
                ->action(fn () => $this->record->forceDelete()),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $latinName = trim((string) ($this->record->findLinkedLoginUser()?->name_latin ?? ''));
        $latinNameParts = preg_split('/\s+/', $latinName, 2, PREG_SPLIT_NO_EMPTY) ?: [];
        $data['first_name_latin'] ??= $this->record->first_name_latin ?: ($latinNameParts[0] ?? null);
        $data['last_name_latin'] ??= $this->record->last_name_latin ?: ($latinNameParts[1] ?? null);

        $roles = $data['roles'] ?? [];

        if (is_string($roles)) {
            $decoded = json_decode($roles, true);
            $roles = is_array($decoded) ? $decoded : [$roles];
        }

        $candidateType = collect(is_array($roles) ? $roles : [])
            ->filter(fn ($role): bool => filled($role))
            ->map(fn ($role): string => trim((string) $role))
            ->first(fn (string $role): bool => ! in_array(strtolower($role), ['student', 'candidate'], true));

        $data['candidate_type'] = $candidateType
            ? UserTypeOptions::resolveSystemRole($candidateType)
            : UserTypeOptions::resolveSystemRole(null);

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $candidateType = UserTypeOptions::resolveSystemRole($data['candidate_type'] ?? null);

        $data['roles'] = UserTypeOptions::assignableSystemRoles($candidateType);

        unset($data['role_ids']);
        unset($data['candidate_type']);



        unset($data['name'], $data['username']);

        $data['email'] = blank($data['email'] ?? null)
            ? null
            : trim((string) $data['email']);

        $data['phone'] = blank($data['phone'] ?? null)
            ? null
            : preg_replace('/[^0-9]/', '', (string) $data['phone']);

        $data['permissions'] = null;
        $data['is_active'] = ($this->record->is(auth()->user()) || $this->record->findLinkedLoginUser()?->is(auth()->user()))
            ? (bool) $this->record->is_active
            : (bool) ($data['is_active'] ?? true);

        return $data;
    }

    protected function afterSave(): void
    {
        $this->record->syncLoginUser();
    }
}
