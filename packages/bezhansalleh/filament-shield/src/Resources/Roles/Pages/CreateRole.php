<?php

declare(strict_types=1);

namespace BezhanSalleh\FilamentShield\Resources\Roles\Pages;

use App\Support\AdminRolePermissions;
use App\Support\AuditLogger;
use App\Support\UserTypeOptions;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Forms\Components\CheckboxList;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Override;

class CreateRole extends CreateRecord
{
    public Collection $permissions;

    public ?string $copiedRoleName = null;

    #[Locked]
    public ?int $copiedRoleId = null;

    protected static string $resource = RoleResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->copiedRoleName !== null
            ? __('system_users.role_menu.copy_review', ['role' => $this->copiedRoleName])
            : parent::getSubheading();
    }

    protected function afterFill(): void
    {
        $this->copiedRoleName = null;
        $this->copiedRoleId = null;
        $sourceId = request()->query('copyFrom');
        if ($sourceId === null) {
            return;
        }
        $sourceId = (is_string($sourceId) || is_int($sourceId))
            ? filter_var($sourceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        abort_if($sourceId === false, 404);

        $source = RoleResource::getEloquentQuery()->findOrFail($sourceId);
        abort_unless(RoleResource::canCopyRole($source), 403);

        $name = $this->uniqueCopyKey((string) $source->name);
        $data = [
            ...($this->data ?? []),
            'name' => $name,
            'label_en' => Str::limit(__('system_users.role_menu.copy_name', ['name' => $source->label_en ?: $source->name], 'en'), 255, ''),
            'name_kh' => filled($source->name_kh)
                ? Str::limit(__('system_users.role_menu.copy_name', ['name' => $source->name_kh], 'km'), 255, '')
                : null,
            'guard_name' => $source->guard_name,
            'role_type_key' => $source->role_type_key ?: (UserTypeOptions::isCandidateManagedRole($source->name) ? 'user' : 'staff'),
            'restrict_custom_form_access' => (bool) $source->restrict_custom_form_access,
            'allowed_custom_form_ids' => $source->allowed_custom_form_ids ?? [],
        ];
        if (Utils::isTenancyEnabled()) {
            $teamKey = Utils::getTenantModelForeignKey();
            $data[$teamKey] = $source->getAttribute($teamKey);
        }

        $permissions = $source->permissions()->pluck('name')->all();
        foreach ($this->form->getFlatFields() as $field) {
            if ($field instanceof CheckboxList && $field->getName() !== 'allowed_custom_form_ids') {
                $data[$field->getName()] = array_values(array_intersect(array_keys($field->getOptions()), $permissions));
            }
        }

        $this->form->fill($data);
        $this->copiedRoleName = $source->localized_name;
        $this->copiedRoleId = (int) $source->getKey();
    }

    private function uniqueCopyKey(string $sourceName): string
    {
        $model = RoleResource::getModel();
        $counter = 1;
        do {
            $suffix = $counter === 1 ? '_copy' : '_copy_'.$counter;
            $name = Str::substr($sourceName, 0, 255 - strlen($suffix)).$suffix;
            $counter++;
        } while ($model::query()->where('name', $name)->exists());

        return $name;
    }

    #[Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->permissions = collect($data)
            ->filter(fn (mixed $permission, string $key): bool => ! in_array($key, ['name', 'label_en', 'name_kh', 'role_type_key', 'guard_name', 'select_all', 'restrict_custom_form_access', 'allowed_custom_form_ids', Utils::getTenantModelForeignKey()], true))
            ->values()
            ->flatten()
            ->unique();

        if (Utils::isTenancyEnabled() && Arr::has($data, Utils::getTenantModelForeignKey()) && filled($data[Utils::getTenantModelForeignKey()])) {
            return Arr::only($data, ['name', 'label_en', 'name_kh', 'role_type_key', 'guard_name', 'restrict_custom_form_access', 'allowed_custom_form_ids', Utils::getTenantModelForeignKey()]);
        }

        return Arr::only($data, ['name', 'label_en', 'name_kh', 'role_type_key', 'guard_name', 'restrict_custom_form_access', 'allowed_custom_form_ids']);
    }

    protected function afterCreate(): void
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

            $this->record->syncPermissions($permissionModels);
        }

        AuditLogger::log(
            action: $this->copiedRoleId ? 'copied' : 'permissions_updated',
            auditable: $this->record,
            newValues: [
                'permissions' => $permissionModels->pluck('name')->values()->all(),
            ],
            description: $this->copiedRoleId ? 'Created a copy of role #'.$this->copiedRoleId : 'Assigned permissions to new role',
            metadata: ['module' => 'Roles', 'source_role_id' => $this->copiedRoleId],
        );
    }
}
