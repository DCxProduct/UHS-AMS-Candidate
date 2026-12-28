<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\SystemUsers\SystemUserResource;
use App\Models\Role;
use App\Models\User;
use App\Support\FilamentActionPermissions;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ViewRole;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RolePermissionsUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        FilamentActionPermissions::sync();
        $admin = Role::findOrCreate('admin', 'web');
        $user = User::forceCreate([
            'name' => 'Role UI admin', 'username' => 'role_ui_admin', 'email' => 'role-ui@example.test',
            'registration_type' => 'admin', 'date_of_birth' => '1990-01-01', 'password' => 'password', 'is_active' => true,
        ]);
        $user->assignRole($admin);
        $this->actingAs($user);
    }

    public function test_matrix_renders_exactly_the_existing_permission_options_and_state_paths_in_both_languages(): void
    {
        $role = Role::create(['name' => 'existing_reviewer', 'label_en' => 'Existing Reviewer', 'name_kh' => 'អ្នកពិនិត្យ', 'role_type_key' => 'staff', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::findOrCreate('ViewAny:CustomFormEntry', 'web'));
        foreach (['en', 'km'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::test(EditRole::class, ['record' => $role->id]);
            $page->assertSee(__('system_users.role_menu.menu_feature'))
                ->assertSee(__('system_users.role_menu.other_actions'))
                ->assertSeeHtml('class="uhs-role-navigation"');
            $xpath = $this->xpath($page->html());
            $fields = collect($page->instance()->form->getFlatFields())
                ->filter(fn ($field): bool => $field instanceof CheckboxList && class_exists($field->getName()));
            $this->assertNotEmpty($fields);
            foreach ($fields as $field) {
                $inputs = $xpath->query('//tr[contains(@class, "uhs-permission-row")]//input[@type="checkbox"]');
                $values = [];
                foreach ($inputs as $input) {
                    if ($input->getAttribute('wire:model.live') === $field->getStatePath()) {
                        $values[] = $input->getAttribute('value');
                    }
                }
                $this->assertEqualsCanonicalizing(array_keys($field->getOptions()), $values, $field->getName());
                $this->assertSame(count($values), count(array_unique($values)), 'Each permission must appear once.');
            }
        }
    }

    public function test_rendering_and_saving_unchanged_matrix_preserves_roles_permissions_and_grants(): void
    {
        $role = Role::create(['name' => 'existing_reviewer', 'label_en' => 'Existing Reviewer', 'role_type_key' => 'staff', 'guard_name' => 'web']);
        foreach (['ViewAny:SystemUser', 'DownloadExcel:SystemUser'] as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        // Hydrate the same schema first, so normal existing defaults are already initialized.
        $page = Livewire::test(EditRole::class, ['record' => $role->id]);
        $roles = Role::orderBy('id')->get()->map->except(['created_at', 'updated_at'])->all();
        $permissions = Permission::orderBy('id')->get()->toArray();
        $grants = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $page->call('$refresh')->call('save')->assertHasNoFormErrors();
        $this->assertSame($roles, Role::orderBy('id')->get()->map->except(['created_at', 'updated_at'])->all());
        $this->assertSame($permissions, Permission::orderBy('id')->get()->toArray());
        $this->assertEquals($grants, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_admin_permission_matrix_remains_read_only(): void
    {
        $admin = Role::where('name', 'admin')->sole();
        $page = Livewire::test(ViewRole::class, ['record' => $admin->id])->assertSuccessful();
        $inputs = $this->xpath($page->html())->query('//tr[contains(@class, "uhs-permission-row")]//input[@type="checkbox"]');
        $this->assertGreaterThan(0, $inputs->length);
        foreach ($inputs as $input) {
            $this->assertTrue($input->hasAttribute('disabled'));
        }
        $this->assertSame(RoleResource::getUrl('view', ['record' => $admin]), RoleResource::roleNavigationUrl($admin));
    }

    public function test_existing_per_menu_select_all_and_deselect_all_actions_keep_their_save_behavior(): void
    {
        $role = Role::create(['name' => 'menu_editor', 'label_en' => 'Menu Editor', 'role_type_key' => 'staff', 'guard_name' => 'web']);
        $otherPermission = Permission::findOrCreate('ViewAny:CustomFormEntry', 'web');
        $role->givePermissionTo($otherPermission);
        $page = Livewire::test(EditRole::class, ['record' => $role->id]);
        $field = collect($page->instance()->form->getFlatFields())->first(fn ($field): bool => $field instanceof CheckboxList && $field->getName() === SystemUserResource::class);
        $options = array_keys($field->getOptions());
        $page->callFormComponentAction(SystemUserResource::class, 'selectAll')
            ->assertHasNoActionErrors()->call('save')->assertHasNoFormErrors();
        $this->assertEqualsCanonicalizing([...$options, $otherPermission->name], $role->fresh()->permissions->pluck('name')->all());

        $page->callFormComponentAction(SystemUserResource::class, 'deselectAll')
            ->assertHasNoActionErrors()->call('save')->assertHasNoFormErrors();
        $this->assertSame([$otherPermission->name], $role->fresh()->permissions->pluck('name')->all());
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
