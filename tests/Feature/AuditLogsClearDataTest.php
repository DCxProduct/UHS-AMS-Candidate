<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Filament\Admin\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\SystemUser;
use App\Models\User;
use App\Support\FilamentActionPermissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AuditLogsClearDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_history_has_no_clear_or_edit_actions_even_for_admin(): void
    {
        Filament::setCurrentPanel('app');
        $user = User::forceCreate([
            'registration_type' => 'admin', 'name' => 'Audit admin', 'username' => 'audit_readonly_admin',
            'email' => 'audit_readonly@example.test', 'password' => 'password', 'date_of_birth' => '1990-01-01', 'is_active' => true,
        ]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($user);
        $log = AuditLog::forceCreate(['module' => 'Payments', 'action' => 'updated', 'actor_name' => 'Staff']);
        $before = $log->fresh()->getAttributes();
        Livewire::test(ListAuditLogs::class)
            ->assertCanSeeTableRecords([$log])
            ->assertActionDoesNotExist('clearAuditLogs')
            ->assertTableActionDoesNotExist('audit_details', record: $log)
            ->assertTableActionDoesNotExist('edit', record: $log)
            ->assertTableActionDoesNotExist('delete', record: $log)
            ->call('mountAction', 'clearAuditLogs')->assertActionNotMounted();
        foreach (['update', 'delete', 'forceDelete', 'restore'] as $ability) {
            $this->assertFalse(Gate::allows($ability, $log));
        }
        $this->assertFalse(Gate::allows('create', AuditLog::class));
        $this->assertFalse($user->can('ClearData:AuditLog'));
        $this->assertFalse(AuditLogResource::canCreate());
        $this->assertFalse(AuditLogResource::canEdit($log));
        $this->assertFalse(AuditLogResource::canDelete($log));
        $this->assertFalse(AuditLogResource::canDeleteAny());
        $this->assertSame($before, $log->fresh()->getAttributes());
    }

    public function test_permission_sync_retires_audit_mutation_grants_and_exposes_excel_export(): void
    {
        $role = Role::findOrCreate('legacy_audit_operator', 'web');
        $legacy = Permission::findOrCreate('ClearData:AuditLog', 'web');
        $unrelated = Permission::findOrCreate('ClearData:Payment', 'web');
        $role->givePermissionTo([$legacy, $unrelated]);
        FilamentActionPermissions::sync();
        $this->assertDatabaseMissing('permissions', ['name' => 'ClearData:AuditLog']);
        $this->assertTrue($role->fresh()->hasPermissionTo('ManageBackups:AuditLog'));
        $this->assertDatabaseHas('role_has_permissions', ['role_id' => $role->id, 'permission_id' => $legacy->id]);
        $this->assertTrue($role->fresh()->hasPermissionTo('ClearData:Payment'));
        $this->assertContains('DownloadExcel:AuditLog', FilamentActionPermissions::all());
        $this->assertNotContains('ClearData:AuditLog', FilamentActionPermissions::all());
        $this->assertSame(['viewAny', 'downloadExcel', 'manageBackups'], FilamentActionPermissions::resourcePolicyMethods()[AuditLogResource::class]);
    }

    public function test_audit_permission_upgrades_preserve_role_and_direct_user_grants(): void
    {
        foreach ([
            'export' => ['DownloadCsv:AuditLog', 'DownloadExcel:AuditLog'],
            'backup' => ['ClearData:AuditLog', 'ManageBackups:AuditLog'],
        ] as $kind => [$oldName, $newName]) {
            foreach ([false, true] as $merge) {
                if (! $merge) {
                    Permission::query()->where('name', $newName)->where('guard_name', 'web')->first()?->delete();
                }
                $old = Permission::findOrCreate($oldName, 'web');
                $existing = Permission::query()->where('name', $newName)->where('guard_name', 'web')->first();
                $suffix = $kind.'_'.($merge ? 'merge' : 'rename');
                $role = Role::findOrCreate('legacy_csv_'.$suffix, 'web');
                $role->givePermissionTo($old);
                $user = User::forceCreate([
                    'registration_type' => 'admin', 'name' => 'CSV user '.$suffix, 'username' => 'csv_user_'.$suffix,
                    'email' => 'csv_'.$suffix.'@example.test', 'password' => 'password', 'date_of_birth' => '1990-01-01', 'is_active' => true,
                ]);
                $user->givePermissionTo($old);
                if ($existing) {
                    $role->givePermissionTo($existing);
                    $user->givePermissionTo($existing);
                }
                FilamentActionPermissions::sync();
                FilamentActionPermissions::sync();
                $new = Permission::findByName($newName, 'web');
                $this->assertSame($existing?->id ?? $old->id, $new->id);
                $this->assertTrue($role->fresh()->hasPermissionTo($newName));
                $this->assertTrue($user->fresh()->hasPermissionTo($newName));
                $this->assertDatabaseMissing('permissions', ['name' => $oldName, 'guard_name' => 'web']);
                $this->assertSame(1, DB::table('role_has_permissions')->where('role_id', $role->id)->where('permission_id', $new->id)->count());
                $this->assertSame(1, DB::table('model_has_permissions')->where('model_id', $user->id)->where('model_type', $user->getMorphClass())->where('permission_id', $new->id)->count());
            }
        }
    }

    public function test_legacy_staff_permission_mirrors_keep_excel_access_after_login_sync(): void
    {
        Role::findOrCreate('registrar', 'web');
        Permission::findOrCreate('DownloadCsv:AuditLog', 'web');
        Permission::findOrCreate('ClearData:AuditLog', 'web');
        Permission::findOrCreate('ViewAny:AuditLog', 'web');
        $staff = SystemUser::forceCreate([
            'name' => 'Existing exporter', 'username' => 'existing_exporter', 'email' => 'existing_exporter@example.test',
            'phone' => '010800900', 'password' => 'ExistingPassword123!', 'is_active' => true,
            'roles' => ['registrar'], 'permissions' => ['ViewAny:AuditLog', 'DownloadCsv:AuditLog', 'ClearData:AuditLog'],
        ]);
        FilamentActionPermissions::sync();
        $staff->syncLoginUser();
        $login = User::where('username', 'existing_exporter')->sole();
        $id = $login->id;
        $password = $login->password;
        $this->assertTrue($login->hasPermissionTo('DownloadExcel:AuditLog'));
        $this->assertTrue($login->hasPermissionTo('ManageBackups:AuditLog'));
        $this->assertFalse($login->can('ClearData:AuditLog'));
        $this->assertTrue($login->hasPermissionTo('ViewAny:AuditLog'));
        $staff->syncLoginUser();
        SystemUser::syncStaffLoginUsers();
        $this->assertSame($id, $login->fresh()->id);
        $this->assertSame($password, $login->fresh()->password);
        $this->assertTrue($login->fresh()->hasRole('registrar'));
        $this->assertContains('DownloadExcel:AuditLog', $staff->fresh()->permissions);
        $this->assertNotContains('DownloadCsv:AuditLog', $staff->fresh()->permissions);
        $this->assertContains('ManageBackups:AuditLog', $staff->fresh()->permissions);
        $this->assertNotContains('ClearData:AuditLog', $staff->fresh()->permissions);
    }
}
