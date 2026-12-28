<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Filament\Admin\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Admin\Resources\AuditLogs\Widgets\AuditLogBackupHistory;
use App\Models\AuditLog;
use App\Models\AuditLogBackupOperation;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogBackupService;
use App\Support\StaffRoles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AuditLogsClearDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        $this->actingAs($this->staff(canClear: true));
    }

    public function test_clear_permanently_deletes_audit_history_and_logs_the_cleanup(): void
    {
        $log = $this->audit('Payments', 'created');
        $component = Livewire::test(ListAuditLogs::class)
            ->assertActionVisible('clearAuditLogs')
            ->assertCanSeeTableRecords([$log]);
        $this->assertTrue($component->instance()->getAction('clearAuditLogs')->isConfirmationRequired());

        $component->callAction('clearAuditLogs')->assertCanNotSeeTableRecords([$log]);

        $this->assertNull($log->fresh());
        $this->assertFalse(AuditLogResource::getEloquentQuery()->whereKey($log->id)->exists());
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'cleared',
            'module' => 'Audit Logs',
            'actor_id' => auth()->id(),
            'records_cleared_at' => null,
        ]);

    }

    public function test_clear_respects_active_filters_and_keeps_logs_outside_the_visible_scope(): void
    {
        $matching = $this->audit('Payments', 'created');
        $differentAction = $this->audit('Payments', 'updated');
        $differentModule = $this->audit('Custom Forms', 'created');
        $candidate = $this->audit('Payments', 'created', 'student');
        $archivedMatching = $this->audit('Payments', 'created');
        $archivedMatching->forceFill(['records_cleared_at' => now()->subMonth()])->save();
        $archivedDifferentModule = $this->audit('Custom Forms', 'created');
        $archivedDifferentModule->forceFill(['records_cleared_at' => now()->subMonth()])->save();

        Livewire::test(ListAuditLogs::class)
            ->filterTable('audit_log_filters', ['module' => 'Payments', 'action' => 'created'])
            ->assertCanSeeTableRecords([$matching, $candidate])
            ->assertCanNotSeeTableRecords([$differentAction, $differentModule, $archivedMatching])
            ->callAction('clearAuditLogs')
            ->assertCanNotSeeTableRecords([$matching]);

        $this->assertNull($matching->fresh());
        $this->assertNull($archivedMatching->fresh());
        $this->assertNull($differentAction->fresh()->records_cleared_at);
        $this->assertNull($differentModule->fresh()->records_cleared_at);
        $this->assertNull($candidate->fresh());
        $this->assertNotNull($archivedDifferentModule->fresh()->records_cleared_at);
        $this->assertDatabaseCount('audit_logs', 4);
        $this->assertSame(3, AuditLogResource::getEloquentQuery()->count());
    }

    public function test_clear_permanently_deletes_logs_for_every_audited_staff_role(): void
    {
        $logs = collect(StaffRoles::AUDITED)->map(fn (string $role): AuditLog => $this->audit('Payments', 'created', $role));

        Livewire::test(ListAuditLogs::class)
            ->assertCanSeeTableRecords($logs)
            ->callAction('clearAuditLogs')
            ->assertCanNotSeeTableRecords($logs);

        foreach ($logs as $log) {
            $this->assertDatabaseMissing('audit_logs', ['id' => $log->id]);
        }
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'cleared',
            'description' => 'Cleared Audit Logs data ('.count(StaffRoles::AUDITED).' records)',
        ]);
    }

    public function test_upgrade_permanently_deletes_previously_cleared_logs_and_preserves_active_history(): void
    {
        $active = $this->audit('Payments', 'created');
        $cleared = $this->audit('Custom Forms', 'updated');
        $clearedCandidate = $this->audit('Payments', 'created', 'student');
        foreach ([$cleared, $clearedCandidate] as $log) {
            $log->forceFill(['records_cleared_at' => now()->subMonth()])->save();
        }
        $before = $active->fresh()->getAttributes();

        $migration = require database_path('migrations/2026_11_29_000001_permanently_delete_previously_cleared_audit_logs.php');
        $migration->up();
        $migration->up();
        $migration->down();

        $this->assertDatabaseMissing('audit_logs', ['id' => $cleared->id]);
        $this->assertDatabaseMissing('audit_logs', ['id' => $clearedCandidate->id]);
        $this->assertSame($before, $active->fresh()->getAttributes());
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_audit_view_permission_does_not_grant_clear_data(): void
    {
        auth()->logout();
        $viewer = $this->staff(canClear: false);
        $this->actingAs($viewer);
        $log = $this->audit('Payments', 'created');
        $before = $log->fresh()->getAttributes();

        $component = Livewire::test(ListAuditLogs::class)
            ->assertActionHidden('clearAuditLogs');
        $action = $component->instance()->getAction('clearAuditLogs')->getActionFunction();
        try {
            $action();
            $this->fail('Clear Data must reject an unauthorized direct invocation.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertFalse($viewer->can('ClearData:AuditLog'));
        $this->assertSame($before, $log->fresh()->getAttributes());
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_audit_log_backup_and_restore_are_available_below_the_table(): void
    {
        $missing = $this->audit('Payments', 'created');
        $existing = $this->audit('Custom Forms', 'updated');
        $original = $missing->fresh()->getAttributes();
        $auditPage = Livewire::test(ListAuditLogs::class)
            ->assertSeeInOrder(['Payments', 'Backup & Restore History'])
            ->assertSee('No backup or restore history to display.');

        $history = Livewire::test(AuditLogBackupHistory::class)
            ->assertSee('Date and time')
            ->assertSee('Encryption')
            ->assertTableActionVisible('backupAuditLogs')
            ->callTableAction('backupAuditLogs')
            ->assertNotified('Audit log backup saved');

        $backup = AuditLogBackupOperation::query()->sole();
        $payload = DB::table('audit_log_backup_chunks')->where('backup_id', $backup->id)->sole()->payload;
        $this->assertStringNotContainsString('Original audit evidence', $payload);
        $this->assertSame(strlen($payload), $backup->size_bytes);
        $this->assertSame(2, $backup->record_count);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backed_up', 'actor_id' => auth()->id()]);

        $auditPage->filterTable('audit_log_filters', ['module' => 'Payments'])
            ->callAction('clearAuditLogs')
            ->assertCanNotSeeTableRecords([$missing]);

        $existing->update(['description' => 'Current audit evidence']);
        $newer = $this->audit('Custom Forms', 'created');
        $history->assertCanSeeTableRecords([$backup])
            ->assertTableActionVisible('restoreAuditLogs', $backup)
            ->callTableAction('restoreAuditLogs', $backup)
            ->assertNotified('Audit log restore completed')
            ->assertDispatchedTo(ListAuditLogs::class, 'audit-logs-changed');

        $auditPage->dispatch('audit-logs-changed')->assertCanSeeTableRecords([$missing]);
        $this->assertSame($original, $missing->fresh()->getAttributes());
        $this->assertSame('Current audit evidence', $existing->fresh()->description);
        $this->assertNotNull($newer->fresh());
        $this->assertDatabaseHas('audit_logs', ['action' => 'restored', 'actor_id' => auth()->id()]);

        $restore = AuditLogBackupOperation::query()->where('type', 'restore')->sole();
        $this->assertSame($backup->id, $restore->backup_id);
        $this->assertSame(1, $restore->record_count);
        $history->assertTableActionHidden('restoreAuditLogs', $restore)
            ->callTableAction('restoreAuditLogs', $backup);
        $this->assertDatabaseHas('audit_log_backup_operations', [
            'backup_id' => $backup->id, 'type' => 'restore', 'status' => 'completed', 'record_count' => 0,
        ]);
    }

    public function test_restore_rolls_back_all_entries_if_the_backup_is_incomplete(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->audit('Payments', 'created');
        }

        $service = app(AuditLogBackupService::class);
        $backup = $service->backup();
        DB::table('audit_logs')->where('module', 'Payments')->delete();
        $chunks = DB::table('audit_log_backup_chunks')->where('backup_id', $backup->id);
        $chunks->where('id', (clone $chunks)->max('id'))->delete();

        Livewire::test(AuditLogBackupHistory::class)
            ->callTableAction('restoreAuditLogs', $backup)
            ->assertNotified('Audit log restore failed');

        $this->assertDatabaseMissing('audit_logs', ['module' => 'Payments']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'restored']);
        $this->assertDatabaseHas('audit_log_backup_operations', [
            'backup_id' => $backup->id, 'type' => 'restore', 'status' => 'failed',
        ]);
    }

    public function test_audit_viewers_can_see_backup_history_without_permission_to_manage_backups(): void
    {
        $backup = app(AuditLogBackupService::class)->backup();
        $this->actingAs($this->staff(canClear: false));

        Livewire::test(AuditLogBackupHistory::class)
            ->assertCanSeeTableRecords([$backup])
            ->assertTableActionHidden('backupAuditLogs')
            ->assertTableActionHidden('restoreAuditLogs', $backup)
            ->call('mountAction', 'backupAuditLogs', [], ['table' => true])
            ->assertSet('mountedActions', [])
            ->call('mountAction', 'restoreAuditLogs', [], ['table' => true, 'recordKey' => (string) $backup->id])
            ->assertSet('mountedActions', []);

        $this->assertDatabaseCount('audit_log_backup_operations', 1);
    }

    private function audit(string $module, string $action, string $actorRole = 'registrar'): AuditLog
    {
        return AuditLog::query()->forceCreate([
            'actor_type' => User::class,
            'actor_id' => auth()->id(),
            'actor_name' => 'Original staff member',
            'actor_role' => $actorRole,
            'module' => $module,
            'action' => $action,
            'description' => 'Original audit evidence',
            'old_values' => ['status' => 'pending'],
            'new_values' => ['status' => 'approved'],
            'metadata' => ['reference' => 12],
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
    }

    private function staff(bool $canClear): User
    {
        $name = $canClear ? 'registrar' : 'audit_viewer';
        $role = Role::findOrCreate($name, 'web');
        $role->givePermissionTo(Permission::findOrCreate('ViewAny:AuditLog', 'web'));
        if ($canClear) {
            $role->givePermissionTo(Permission::findOrCreate('ClearData:AuditLog', 'web'));
        }
        $user = User::query()->forceCreate([
            'registration_type' => 'admin',
            'name' => $name,
            'username' => $name,
            'email' => $name.'@example.test',
            'date_of_birth' => '2000-01-01',
            'password' => 'password',
            'is_active' => true,
        ]);
        $user->assignRole($role);

        return $user;
    }
}
