<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Admin\Resources\AuditLogs\Widgets\AuditLogBackupHistory;
use App\Models\AuditLog;
use App\Models\AuditLogBackupOperation;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogBackupService;
use App\Support\FilamentActionPermissions;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AuditLogBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        FilamentActionPermissions::sync();
        $this->actingAs($this->staff(canManage: true));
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

        // Simulate missing history without exposing a Clear Data action.
        DB::table('audit_logs')->where('id', $missing->id)->delete();
        $auditPage->dispatch('audit-logs-changed')->assertCanNotSeeTableRecords([$missing]);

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
        $this->actingAs($this->staff(canManage: false));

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

    public function test_empty_history_can_be_backed_up_and_restored(): void
    {
        DB::table('audit_logs')->delete();
        $service = app(AuditLogBackupService::class);
        $backup = $service->backup();
        $this->assertSame('completed', $backup->status);
        $this->assertSame(0, $backup->record_count);
        $this->assertSame(0, $backup->size_bytes);
        $this->assertDatabaseCount('audit_log_backup_chunks', 0);

        $restore = $service->restore($backup);
        $this->assertSame('completed', $restore->status);
        $this->assertSame(0, $restore->record_count);
        $this->assertDatabaseCount('audit_logs', 2); // Backup and restore activity only.
    }

    public function test_multiple_batches_restore_exact_history_and_repeated_restore_does_not_duplicate_it(): void
    {
        $ids = [];
        for ($i = 0; $i < 123; $i++) {
            $record = $this->audit($i % 2 ? 'Payments' : 'Custom Forms', 'updated');
            $record->forceFill([
                'ip_address' => $i % 2 ? '203.0.113.25' : '2001:db8::5',
                'new_values' => ['name' => 'សុខ ដារា', 'status' => 'approved', 'nested' => ['enabled' => true, 'note' => null]],
            ])->save();
            $ids[] = $record->id;
        }
        $original = DB::table('audit_logs')->whereIn('id', $ids)->orderBy('id')->get()->all();
        $service = app(AuditLogBackupService::class);
        $backup = $service->backup();
        $this->assertSame('completed', $backup->status);
        $this->assertSame(123, $backup->record_count);
        $this->assertSame(3, DB::table('audit_log_backup_chunks')->where('backup_id', $backup->id)->count());
        DB::table('audit_logs')->whereIn('id', $ids)->delete();

        $restore = $service->restore($backup);
        $this->assertSame('completed', $restore->status);
        $this->assertSame(123, $restore->record_count);
        $this->assertEquals($original, DB::table('audit_logs')->whereIn('id', $ids)->orderBy('id')->get()->all());
        $again = $service->restore($backup);
        $this->assertSame('completed', $again->status);
        $this->assertSame(0, $again->record_count);
        $this->assertEquals($original, DB::table('audit_logs')->whereIn('id', $ids)->orderBy('id')->get()->all());
    }

    public function test_backup_failure_rolls_back_partial_chunks_and_preserves_original_history(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->audit('Payments', 'created');
        }
        $before = DB::table('audit_logs')->orderBy('id')->get()->all();
        $encrypter = Crypt::getFacadeRoot();
        $calls = 0;
        Crypt::shouldReceive('encryptString')->twice()->andReturnUsing(function (string $value) use ($encrypter, &$calls): string {
            if (++$calls === 2) {
                throw new \RuntimeException('Simulated backup storage failure.');
            }

            return $encrypter->encryptString($value);
        });

        $backup = app(AuditLogBackupService::class)->backup();
        $this->assertSame('failed', $backup->status);
        $this->assertFalse($backup->canBeRestored());
        $this->assertDatabaseCount('audit_log_backup_chunks', 0);
        $this->assertDatabaseCount('audit_log_backup_operations', 1);
        $this->assertEquals($before, DB::table('audit_logs')->orderBy('id')->get()->all());
    }

    public function test_unreadable_backup_rolls_back_rows_restored_from_earlier_chunks(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->audit('Payments', 'created');
        }
        $service = app(AuditLogBackupService::class);
        $backup = $service->backup();
        DB::table('audit_logs')->where('module', 'Payments')->delete();
        $lastChunk = DB::table('audit_log_backup_chunks')->where('backup_id', $backup->id)->max('id');
        DB::table('audit_log_backup_chunks')->where('id', $lastChunk)->update(['payload' => 'Unreadable backup data']);

        $restore = $service->restore($backup);
        $this->assertSame('failed', $restore->status);
        $this->assertDatabaseMissing('audit_logs', ['module' => 'Payments']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'restored']);
    }

    public function test_backup_and_restore_leave_all_business_tables_and_outgoing_messages_unchanged(): void
    {
        Http::fake();
        Mail::fake();
        $candidate = User::forceCreate([
            'registration_type' => 'student', 'name' => 'Backup check candidate', 'username' => 'backup_candidate',
            'email' => 'backup_candidate@example.test', 'password' => 'CandidatePassword123!',
            'date_of_birth' => '2000-01-01', 'is_active' => true,
        ]);
        $candidate->assignRole(Role::findOrCreate('candidate', 'web'));
        $form = CustomForm::create(['name' => 'Backup workflow check', 'slug' => 'backup-workflow-check', 'is_active' => true]);
        $entry = CustomFormEntry::forceCreate([
            'custom_form_id' => $form->id, 'created_by' => $candidate->id,
            'review_status' => 'approved', 'candidate_id' => 'CAND-BACKUP-001',
            'data' => ['registration_status' => 'approved', 'answer' => 'Existing application answer'],
        ]);
        Payment::create([
            'users_id' => $candidate->id, 'custom_form_entry_id' => $entry->id,
            'receipt_number' => 'BACKUP-CHECK-001', 'amount_usd' => '10.00',
            'status_payt' => 'paid', 'datetime_pay' => now(),
        ]);
        $missing = $this->audit('Payments', 'created');
        $before = $this->businessTables();
        $service = app(AuditLogBackupService::class);
        $backup = $service->backup();
        $this->assertSame('completed', $backup->status);
        $this->assertEquals($before, $this->businessTables());

        DB::table('audit_logs')->where('id', $missing->id)->delete();
        $restore = $service->restore($backup);
        $this->assertSame('completed', $restore->status);
        $this->assertSame(1, $restore->record_count);
        $this->assertEquals($before, $this->businessTables());
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_backup_permission_alone_cannot_open_the_audit_page_or_widget(): void
    {
        $viewer = $this->staff(canManage: false);
        $viewer->roles->first()->revokePermissionTo('ViewAny:AuditLog');
        $viewer->givePermissionTo('ManageBackups:AuditLog');
        $this->actingAs($viewer->fresh());
        Livewire::test(ListAuditLogs::class)->assertForbidden();
        Livewire::test(AuditLogBackupHistory::class)->assertForbidden();
        $this->assertDatabaseCount('audit_log_backup_operations', 0);
    }

    private function businessTables(): array
    {
        $tables = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (! in_array($table, ['audit_logs', 'audit_log_backup_operations', 'audit_log_backup_chunks', 'sqlite_sequence'], true)) {
                $tables[$table] = DB::table($table)->get()->all();
            }
        }

        return $tables;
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

    private function staff(bool $canManage): User
    {
        $name = $canManage ? 'registrar' : 'audit_viewer';
        $role = Role::findOrCreate($name, 'web');
        $role->givePermissionTo(Permission::findOrCreate('ViewAny:AuditLog', 'web'));
        if ($canManage) {
            $role->givePermissionTo(Permission::findOrCreate('ManageBackups:AuditLog', 'web'));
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
