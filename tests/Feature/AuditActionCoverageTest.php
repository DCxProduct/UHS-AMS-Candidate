<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Filament\Admin\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Admin\Resources\SystemUsers\SystemUserResource;
use App\Models\AuditLog;
use App\Models\MessagingSetting;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowNotification;
use App\Support\AuditLogger;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Livewire\Component;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class AuditActionCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
    }

    public function test_finance_custom_roles_and_candidate_changes_are_audited_without_new_permissions(): void
    {
        foreach (['finance', 'finance_officer_copy', 'candidate'] as $index => $role) {
            $actor = $this->actor($role, 'actor_'.$index, $role === 'candidate' ? 'user' : 'admin');
            $this->actingAs($actor);
            $actor->forceFill(['phone' => '01011110'.$index])->save();
            $log = AuditLog::latest('id')->firstOrFail();
            $this->assertSame($actor->id, $log->actor_id);
            $this->assertStringContainsString($role, $log->actor_role);
            $this->assertSame($actor->id, $log->metadata['target_id']);
            $this->assertSame('01011110'.$index, $log->new_values['phone']);
            $this->assertFalse(AuditLogResource::canViewAny());
        }
    }

    public function test_settings_crud_has_before_after_and_never_stores_encrypted_or_plain_secrets(): void
    {
        $this->actingAs($this->actor());
        $setting = MessagingSetting::forceCreate(['mail_host' => 'old.example.test', 'plasgate_private_key' => 'private-value']);
        $created = AuditLog::latest('id')->firstOrFail();
        $this->assertSame('created', $created->action);
        $this->assertSame(MessagingSetting::class, $created->metadata['target_type']);
        $this->assertArrayNotHasKey('plasgate_private_key', $created->new_values);
        $setting->update(['mail_host' => 'new.example.test', 'mail_password' => 'secret-value']);
        $changed = AuditLog::latest('id')->firstOrFail();
        $this->assertSame('old.example.test', $changed->old_values['mail_host']);
        $this->assertSame('new.example.test', $changed->new_values['mail_host']);
        $this->assertArrayNotHasKey('mail_password', $changed->new_values);
        $setting->delete();
        $this->assertSame('deleted', AuditLog::latest('id')->value('action'));
        $this->assertStringNotContainsString('private-value', AuditLog::all()->toJson());
        $this->assertStringNotContainsString('secret-value', AuditLog::all()->toJson());
    }

    public function test_application_json_changes_are_readable_with_nested_secrets_removed(): void
    {
        $this->actingAs($this->actor());
        $form = CustomForm::forceCreate(['name' => 'Audit application', 'slug' => 'audit-application', 'is_active' => true]);
        $entry = CustomFormEntry::forceCreate([
            'custom_form_id' => $form->id, 'data' => ['name' => 'Old', 'password' => 'old-secret'],
        ]);
        $entry->update(['data' => ['name' => 'New', 'nested' => ['token' => 'new-secret', 'status' => 'pending']]]);
        $audit = AuditLog::where('action', 'updated')->latest('id')->firstOrFail();
        $this->assertSame(['name' => 'Old'], $audit->old_values['data']);
        $this->assertSame(['name' => 'New', 'nested' => ['status' => 'pending']], $audit->new_values['data']);
        $this->assertSame($entry->id, $audit->metadata['target_id']);
        $this->assertStringNotContainsString('old-secret', AuditLog::all()->toJson());
        $this->assertStringNotContainsString('new-secret', AuditLog::all()->toJson());
    }

    public function test_rolled_back_changes_do_not_leave_successful_model_audits(): void
    {
        $this->actingAs($this->actor());
        $count = AuditLog::count();
        DB::beginTransaction();
        MessagingSetting::forceCreate(['mail_host' => 'rolled-back.test']);
        DB::rollBack();
        $this->assertSame($count, AuditLog::count());
        $this->assertDatabaseMissing('messaging_settings', ['mail_host' => 'rolled-back.test']);
    }

    public function test_auth_events_and_bookkeeping_never_create_audit_records(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor);
        $before = AuditLog::count();
        Event::dispatch(new Login('web', $actor, true));
        $actor->forceFill(['remember_token' => 'rotated-token'])->save();
        AuditLogger::log('login');
        Event::dispatch(new Logout('web', $actor));
        AuditLogger::log('logout');
        $this->assertSame($before, AuditLog::count());
    }

    public function test_authenticated_business_action_records_selection_and_filters_once(): void
    {
        $this->actingAs($this->actor('finance'));
        Livewire::test(AuditActionHarness::class)
            ->set('selectedTableRecords', ['12', '34'])
            ->set('tableFilters', ['status' => 'pending'])
            ->callAction('process_batch');
        $audit = AuditLog::where('action', 'executed')->sole();
        $this->assertSame('process_batch', $audit->metadata['action_name']);
        $this->assertSame(['12', '34'], $audit->metadata['selected_ids']);
        $this->assertSame(['status' => 'pending'], $audit->metadata['filters']);
    }

    public function test_failed_actions_are_not_reported_as_completed(): void
    {
        $this->actingAs($this->actor('finance'));
        Livewire::test(AuditActionHarness::class)->callAction('failed');
        $this->assertDatabaseMissing('audit_logs', ['action' => 'executed']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'downloaded']);
    }

    public function test_explicit_action_audit_is_kept_without_a_second_fallback_record(): void
    {
        $this->actingAs($this->actor('finance'));
        Livewire::test(AuditActionHarness::class)->callAction('domain_action');
        $this->assertSame(1, AuditLog::where('action', 'verified')->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'executed']);
    }

    public function test_protected_file_delivery_is_audited_after_success_and_denials_are_not_logged_as_downloads(): void
    {
        $this->actingAs($this->actor('finance'));
        Route::middleware('web')->get('/audit-download-test', fn () => response()->streamDownload(fn () => print ('test'), 'test.txt'));
        Route::middleware('web')->get('/audit-download-denied', fn () => abort(403));
        $this->get('/audit-download-test')->assertOk();
        $this->get('/audit-download-denied')->assertForbidden();
        $this->assertSame(1, AuditLog::where('action', 'downloaded')->count());
    }

    public function test_livewire_file_actions_and_direct_download_methods_never_log_file_contents(): void
    {
        $this->actingAs($this->actor('finance'));
        Livewire::test(AuditActionHarness::class)->callAction('preview_pdf')->assertFileDownloaded('report.txt');
        $this->assertSame(1, AuditLog::where('action', 'downloaded')->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'executed']);
        Livewire::test(AuditActionHarness::class)->call('downloadReport')->assertFileDownloaded('report.txt');
        $this->assertSame(2, AuditLog::where('action', 'downloaded')->count());
        $this->assertStringNotContainsString('file-contents-must-not-be-audited', AuditLog::all()->toJson());
    }

    public function test_export_without_a_file_is_not_reported_as_a_successful_download(): void
    {
        $this->actingAs($this->actor('finance'));
        Livewire::test(AuditActionHarness::class)->callAction('download_empty');
        $this->assertDatabaseMissing('audit_logs', ['action' => 'downloaded']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'executed']);
    }

    public function test_failing_after_hook_does_not_leave_a_completed_action_audit(): void
    {
        $this->actingAs($this->actor('finance'));
        $this->expectException(\RuntimeException::class);
        try {
            Livewire::test(AuditActionHarness::class)->callAction('after_failure');
        } finally {
            $this->assertDatabaseMissing('audit_logs', ['action' => 'executed']);
        }
    }

    public function test_login_and_logout_buttons_are_excluded_even_on_non_authentication_components(): void
    {
        $this->actingAs($this->actor('finance'));
        $before = AuditLog::count();
        Livewire::test(AuditActionHarness::class)->callAction('logout');
        $this->assertSame($before, AuditLog::count());
    }

    public function test_role_permissions_audit_includes_the_previous_and_new_grants(): void
    {
        $this->actingAs($this->actor());
        $role = Role::create(['name' => 'existing_reviewer', 'label_en' => 'Reviewer', 'guard_name' => 'web', 'role_type_key' => 'staff']);
        $role->givePermissionTo(Permission::findOrCreate('ViewAny:SystemUser', 'web'));
        Permission::findOrCreate('DownloadExcel:SystemUser', 'web');
        Livewire::test(EditRole::class, ['record' => $role->id])
            ->fillForm([SystemUserResource::class => ['ViewAny:SystemUser', 'DownloadExcel:SystemUser']])
            ->call('save')->assertHasNoFormErrors();
        $audit = AuditLog::where('action', 'permissions_updated')->latest('id')->firstOrFail();
        $this->assertSame(['ViewAny:SystemUser'], $audit->old_values['permissions']);
        $this->assertEqualsCanonicalizing(['ViewAny:SystemUser', 'DownloadExcel:SystemUser'], $audit->new_values['permissions']);
        $this->assertSame($role->id, $audit->metadata['target_id']);
    }

    public function test_authorized_audit_viewer_sees_custom_roles_without_a_details_button(): void
    {
        $this->actingAs($this->actor('finance_officer_copy'));
        AuditLogger::log('updated', oldValues: ['status' => 'pending'], newValues: ['status' => 'approved'], description: '<script>unsafe</script>');
        $audit = AuditLog::latest('id')->firstOrFail();
        $this->actingAs($this->actor('admin', 'viewer'));
        Livewire::test(ListAuditLogs::class)->assertCanSeeTableRecords([$audit])
            ->assertTableActionDoesNotExist('audit_details', record: $audit);
        $this->assertSame(['status' => 'pending'], $audit->fresh()->old_values);
        $this->assertSame(['status' => 'approved'], $audit->fresh()->new_values);
    }

    public function test_relationship_only_assignments_are_audited_after_form_synchronization(): void
    {
        $this->actingAs($this->actor());
        $workflow = WorkflowNotification::create(['name' => 'Audit relationship', 'stages' => []]);
        $form = CustomForm::forceCreate(['name' => 'Assigned form', 'slug' => 'audit-assigned-form', 'is_active' => true]);
        Route::middleware('web')->post('/audit-assign-test', function () use ($workflow, $form) {
            $workflow->save();
            $workflow->forms()->sync([$form->id]);

            return response('Saved');
        });
        $this->post('/audit-assign-test')->assertOk();
        $audit = AuditLog::where('action', 'relationships_updated')->latest('id')->firstOrFail();
        $this->assertSame([], $audit->old_values['forms']);
        $this->assertSame([$form->id], $audit->new_values['forms']);
        $this->assertSame($workflow->id, $audit->metadata['target_id']);
    }

    private function actor(string $role = 'admin', string $name = 'audit_actor', string $type = 'admin'): User
    {
        $model = Role::findOrCreate($role, 'web');
        $user = User::forceCreate([
            'name' => $name, 'username' => $name, 'email' => $name.'@example.test', 'password' => 'password',
            'registration_type' => $type, 'date_of_birth' => '1990-01-01', 'is_active' => true,
        ]);
        $user->assignRole($model);

        return $user;
    }
}

class AuditActionHarness extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public array $selectedTableRecords = [];

    public array $tableFilters = [];

    public function process_batchAction(): Action
    {
        return Action::make('process_batch')->action(fn () => null);
    }

    public function failedAction(): Action
    {
        return Action::make('failed')->action(fn (Action $action) => $action->failure());
    }

    public function domain_actionAction(): Action
    {
        return Action::make('domain_action')->action(fn () => AuditLogger::log('verified'));
    }

    public function preview_pdfAction(): Action
    {
        return Action::make('preview_pdf')->action(fn () => $this->downloadReport());
    }

    public function downloadReport(): StreamedResponse
    {
        return response()->streamDownload(fn () => print ('file-contents-must-not-be-audited'), 'report.txt');
    }

    public function download_emptyAction(): Action
    {
        return Action::make('download_empty')->action(fn () => null);
    }

    public function after_failureAction(): Action
    {
        return Action::make('after_failure')->action(fn () => null)->after(fn () => throw new \RuntimeException('After hook failed'));
    }

    public function logoutAction(): Action
    {
        return Action::make('logout')->action(fn () => null);
    }

    public function render(): string
    {
        return '<div><x-filament-actions::modals /></div>';
    }
}
