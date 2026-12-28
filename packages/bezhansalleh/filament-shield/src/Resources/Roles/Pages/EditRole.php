<?php

declare(strict_types=1);

namespace BezhanSalleh\FilamentShield\Resources\Roles\Pages;

use App\Support\AdminRolePermissions;
use App\Support\AuditLogger;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Override;

class EditRole extends EditRecord
{
    public Collection $permissions;

    private array $previousPermissions = [];

    protected static string $resource = RoleResource::class;

    protected function beforeFill(): void
    {
        if (AdminRolePermissions::isAdmin($this->record)) {
            AdminRolePermissions::sync($this->record, FilamentShield::getEntitiesPermissions() ?? []);
        }
    }

    protected function getActions(): array
    {
        return [
            RoleResource::copyRoleAction()->record($this->record),
            DeleteAction::make()
                ->visible(fn (): bool => ! RoleResource::isAdminRole($this->record)),
        ];
    }

    #[Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->previousPermissions = $this->record->permissions()->pluck('name')->sort()->values()->all();
        if (AdminRolePermissions::isAdmin($this->record)) {
            $data['name'] = $this->record->getRawOriginal('name');
            $data['guard_name'] = $this->record->getRawOriginal('guard_name');
            $this->permissions = collect();
        } else {
            $this->permissions = collect($data)
                ->filter(fn (mixed $permission, string $key): bool => ! in_array($key, ['name', 'label_en', 'name_kh', 'role_type_key', 'guard_name', 'select_all', 'restrict_custom_form_access', 'allowed_custom_form_ids', Utils::getTenantModelForeignKey()], true))
                ->values()
                ->flatten()
                ->unique();
        }

        if (Utils::isTenancyEnabled() && Arr::has($data, Utils::getTenantModelForeignKey()) && filled($data[Utils::getTenantModelForeignKey()])) {
            return Arr::only($data, ['name', 'label_en', 'name_kh', 'role_type_key', 'guard_name', 'restrict_custom_form_access', 'allowed_custom_form_ids', Utils::getTenantModelForeignKey()]);
        }

        return Arr::only($data, ['name', 'label_en', 'name_kh', 'role_type_key', 'guard_name', 'restrict_custom_form_access', 'allowed_custom_form_ids']);
    }

    protected function afterSave(): void
    {
        if (AdminRolePermissions::isAdmin($this->record)) {
            AdminRolePermissions::sync($this->record, FilamentShield::getEntitiesPermissions() ?? []);
            $permissionModels = $this->record->permissions()->get();
        } else {
            $permissionModels = collect();
            $this->permissions->each(function (string $permission) use ($permissionModels): void {
                $permissionModels->push(Utils::getPermissionModel()::firstOrCreate([
                    'name' => $permission,
                    'guard_name' => $this->data['guard_name'],
                ]));
            });

            // @phpstan-ignore-next-line
            $this->record->syncPermissions($permissionModels);
        }

        $currentPermissions = $permissionModels->pluck('name')->sort()->values()->all();
        if ($this->previousPermissions === $currentPermissions) {
            return;
        }
        AuditLogger::log(
            action: 'permissions_updated',
            auditable: $this->record,
            oldValues: ['permissions' => $this->previousPermissions],
            newValues: [
                'permissions' => $currentPermissions,
            ],
            description: 'Role permissions updated',
            metadata: ['module' => 'Roles'],
        );
    }
}
