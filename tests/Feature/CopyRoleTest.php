<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\SystemUsers\SystemUserResource;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Support\FilamentActionPermissions;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\CreateRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ListRoles;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ViewRole;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CopyRoleTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_PERMISSIONS = ['ViewAny:SystemUser', 'DownloadExcel:SystemUser', 'ViewAny:CustomFormEntry', 'Update:CustomFormEntry'];

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        FilamentActionPermissions::sync();
        $admin = Role::findOrCreate('admin', 'web');
        $actor = $this->actor('copy_admin');
        $actor->assignRole($admin);
        $this->actingAs($actor);
    }

    public function test_copy_opens_an_unsaved_draft_with_source_labels_permissions_and_form_restrictions(): void
    {
        $source = $this->source();
        $beforeRoles = Role::count();
        $beforeGrants = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray();
        $page = Livewire::withQueryParams(['copyFrom' => (string) $source->id])->test(CreateRole::class)
            ->assertSuccessful()
            ->assertFormSet([
                'name' => 'finance_officer_copy', 'label_en' => 'Finance Officer (Copy)',
                'name_kh' => 'មន្ត្រីហិរញ្ញវត្ថុ (ចម្លង)', 'role_type_key' => 'staff', 'guard_name' => 'web',
                'restrict_custom_form_access' => true, 'allowed_custom_form_ids' => [101, 205],
            ])
            ->assertSee('Copied from Finance Officer');
        $this->assertEqualsCanonicalizing(['ViewAny:SystemUser', 'DownloadExcel:SystemUser'], $page->get('data.'.SystemUserResource::class));
        $this->assertEqualsCanonicalizing(['ViewAny:CustomFormEntry', 'Update:CustomFormEntry'], $page->get('data.'.CustomFormEntryResource::class));
        $this->assertSame($beforeRoles, Role::count());
        $this->assertEquals($beforeGrants, DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toArray());
    }

    public function test_confirming_the_copy_uses_normal_creation_without_changing_the_source_or_assigning_users(): void
    {
        $source = $this->source();
        $staff = $this->actor('source_staff');
        $staff->assignRole($source);
        $before = $source->fresh()->getAttributes();
        $permissionsBefore = $source->permissions->pluck('name')->all();
        Livewire::withQueryParams(['copyFrom' => (string) $source->id])->test(CreateRole::class)
            ->fillForm(['name' => 'finance_backup', 'label_en' => 'Finance Backup'])
            ->call('create')->assertHasNoFormErrors();

        $copy = Role::where('name', 'finance_backup')->sole();
        $this->assertSame('Finance Backup', $copy->label_en);
        $this->assertTrue($copy->restrict_custom_form_access);
        $this->assertSame([101, 205], $copy->allowed_custom_form_ids);
        $this->assertEqualsCanonicalizing(self::SOURCE_PERMISSIONS, $copy->permissions->pluck('name')->all());
        $this->assertSame($before, $source->fresh()->getAttributes());
        $this->assertEqualsCanonicalizing($permissionsBefore, $source->fresh()->permissions->pluck('name')->all());
        $this->assertTrue($staff->fresh()->hasRole($source));
        $this->assertFalse($staff->fresh()->hasRole($copy));
        $this->assertSame(0, DB::table('model_has_roles')->where('role_id', $copy->id)->count());
        $audit = AuditLog::where('action', 'copied')->latest('id')->firstOrFail();
        $this->assertSame($source->id, $audit->metadata['source_role_id']);
        $this->assertSame($copy->id, $audit->metadata['target_id']);
        $this->assertEqualsCanonicalizing(self::SOURCE_PERMISSIONS, $audit->new_values['permissions']);
    }

    public function test_copy_role_is_available_on_existing_edit_view_and_list_pages(): void
    {
        $source = $this->source();
        $expected = RoleResource::getUrl('create', ['copyFrom' => $source->id]);
        foreach ([EditRole::class, ViewRole::class] as $page) {
            $component = Livewire::test($page, ['record' => $source->id])->assertActionVisible('copy_role');
            $this->assertSame($expected, $component->instance()->getAction('copy_role')->getUrl());
        }
        Livewire::test(ListRoles::class)->assertTableActionVisible('copy_role', $source);
    }

    public function test_repeated_copies_suggest_unique_keys_that_fit_the_existing_length_limit(): void
    {
        $source = $this->source(str_repeat('x', 255));
        $page = Livewire::withQueryParams(['copyFrom' => (string) $source->id])->test(CreateRole::class);
        $firstKey = $page->get('data.name');
        $this->assertSame(255, mb_strlen($firstKey));
        $this->assertStringEndsWith('_copy', $firstKey);
        Role::create(['name' => $firstKey, 'label_en' => 'Existing Copy', 'guard_name' => 'web', 'role_type_key' => 'staff']);
        $secondKey = Livewire::withQueryParams(['copyFrom' => (string) $source->id])->test(CreateRole::class)->get('data.name');
        $this->assertSame(255, mb_strlen($secondKey));
        $this->assertStringEndsWith('_copy_2', $secondKey);
        $this->assertNotSame($firstKey, $secondKey);
    }

    public function test_main_admin_and_other_guard_roles_cannot_be_copied_even_by_an_admin(): void
    {
        $admin = Role::where('name', 'admin')->sole();
        Livewire::test(ViewRole::class, ['record' => $admin->id])->assertActionHidden('copy_role');
        Livewire::withQueryParams(['copyFrom' => (string) $admin->id])->test(CreateRole::class)->assertForbidden();
        $apiRole = Role::create(['name' => 'api_reader', 'guard_name' => 'api']);
        Livewire::withQueryParams(['copyFrom' => (string) $apiRole->id])->test(CreateRole::class)->assertForbidden();
    }

    public function test_copy_requires_existing_create_permission_and_source_role_access(): void
    {
        $source = $this->source();
        foreach ([['ViewAny:Role', 'View:Role'], ['ViewAny:Role', 'Create:Role']] as $index => $grants) {
            $actor = $this->actor('copy_denied_'.$index);
            foreach ($grants as $grant) {
                $actor->givePermissionTo(Permission::findOrCreate($grant, 'web'));
            }
            $this->actingAs($actor);
            $this->assertFalse(RoleResource::canCopyRole($source));
            Livewire::withQueryParams(['copyFrom' => (string) $source->id])->test(CreateRole::class)->assertForbidden();
        }
    }

    public function test_existing_create_and_update_permissions_can_copy_without_a_new_permission(): void
    {
        $source = $this->source();
        $actor = $this->actor('copy_creator');
        foreach (['ViewAny:Role', 'Create:Role', 'Update:Role'] as $grant) {
            $actor->givePermissionTo(Permission::findOrCreate($grant, 'web'));
        }
        $this->actingAs($actor);
        Livewire::withQueryParams(['copyFrom' => (string) $source->id])->test(CreateRole::class)
            ->assertSuccessful()->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('roles', ['name' => 'finance_officer_copy']);
    }

    public function test_invalid_or_missing_copy_source_does_not_create_a_role(): void
    {
        $count = Role::count();
        foreach (['99999999', 'invalid', ['1'], '99999999999999999999999999'] as $sourceId) {
            Livewire::withQueryParams(['copyFrom' => $sourceId])->test(CreateRole::class)->assertNotFound();
        }
        $this->assertSame($count, Role::count());
    }

    private function source(string $name = 'finance_officer'): Role
    {
        foreach ([101, 205] as $id) {
            CustomForm::forceCreate(['id' => $id, 'name' => 'Application '.$id, 'slug' => 'copy-role-application-'.$id, 'is_active' => true]);
        }
        $role = Role::create([
            'name' => $name, 'label_en' => 'Finance Officer', 'name_kh' => 'មន្ត្រីហិរញ្ញវត្ថុ',
            'guard_name' => 'web', 'role_type_key' => 'staff', 'restrict_custom_form_access' => true,
            'allowed_custom_form_ids' => [101, 205],
        ]);
        foreach ([...self::SOURCE_PERMISSIONS, 'Legacy:Unrelated'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $role;
    }

    private function actor(string $name): User
    {
        return User::forceCreate([
            'name' => $name, 'username' => $name, 'email' => $name.'@example.test',
            'password' => 'password', 'registration_type' => 'admin', 'date_of_birth' => '1990-01-01', 'is_active' => true,
        ]);
    }
}
