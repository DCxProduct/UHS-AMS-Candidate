<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\AuditLogs\AuditLogResource;
use App\Filament\Admin\Resources\SystemUsers\SystemUserResource;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\AdminMenuOverview;
use App\Filament\Widgets\AdminOperationsOverview;
use App\Filament\Widgets\AdminSidebarFormsTable;
use App\Filament\Widgets\AdminStatsOverview;
use App\Filament\Widgets\CandidateMenuOverview;
use App\Filament\Widgets\CandidateSidebarFormsTable;
use App\Filament\Widgets\CandidateStatsOverview;
use App\Filament\Widgets\CashierStatsOverview;
use App\Models\AmsPaymentRequest;
use App\Models\AuditLogBackupOperation;
use App\Models\Role;
use App\Models\SystemUser;
use App\Models\User;
use App\Support\FilamentActionPermissions;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\Pages\ListCustomFormEntries;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

class AdminDashboardOverviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        Http::fake();
        Mail::fake();
        FilamentActionPermissions::sync();
        $this->actingAs($this->actor('admin'));
    }

    public function test_admin_dashboard_keeps_existing_widgets_and_links_to_existing_management_pages(): void
    {
        $this->assertSame([
            AdminOperationsOverview::class, AdminStatsOverview::class, AdminMenuOverview::class, AdminSidebarFormsTable::class,
        ], (new Dashboard)->getWidgets());
        Livewire::test(Dashboard::class)->assertSuccessful()
            ->assertActionVisible('create_system_user')->assertActionHasUrl('create_system_user', SystemUserResource::getUrl('create'))
            ->assertActionHasUrl('system_users', SystemUserResource::getUrl('index'))
            ->assertActionHasUrl('roles', RoleResource::getUrl('index'))
            ->assertActionHasUrl('audit_logs', AuditLogResource::getUrl('index'));
    }

    public function test_other_roles_keep_their_widgets_and_cannot_mount_the_admin_overview(): void
    {
        foreach (['registrar_manager', 'cashier_manager', 'candidate', 'viewer'] as $role) {
            $this->actingAs($this->actor($role));
            $expected = match ($role) {
                'registrar_manager' => [AdminStatsOverview::class, AdminMenuOverview::class, AdminSidebarFormsTable::class],
                'cashier_manager' => [CashierStatsOverview::class, AdminMenuOverview::class],
                'candidate' => [CandidateStatsOverview::class, CandidateMenuOverview::class, CandidateSidebarFormsTable::class],
                default => [],
            };
            $this->assertSame($expected, (new Dashboard)->getWidgets());
            $this->assertFalse(AdminOperationsOverview::canView());
            Livewire::test(AdminOperationsOverview::class)->assertForbidden();
            Livewire::test(Dashboard::class)->assertActionHidden('create_system_user')
                ->assertActionHidden('system_users')->assertActionHidden('roles')->assertActionHidden('audit_logs');
        }
    }

    public function test_account_cards_follow_system_users_scope_and_links_apply_the_existing_active_filter(): void
    {
        foreach ([['active_staff', ['registrar_manager'], true], ['inactive_staff', ['cashier_manager'], false], ['candidate_mirror', ['candidate'], true]] as [$name, $roles, $active]) {
            SystemUser::forceCreate(['name' => $name, 'username' => $name, 'password' => 'TestPassword123!', 'roles' => $roles, 'is_active' => $active]);
        }
        SystemUser::forceCreate(['name' => 'Deleted', 'username' => 'deleted_staff', 'password' => 'TestPassword123!', 'roles' => ['registrar_manager'], 'deleted_at' => now()]);
        $cards = $this->data()['cards'];
        $this->assertSame([2, 1, 1], array_column(array_slice($cards, 0, 3), 'count'));
        $this->assertSame(SystemUserResource::getUrl('index', ['tableFilters' => ['is_active' => ['value' => '1']]]), $cards[1]['url']);
        $this->assertSame(SystemUserResource::getUrl('index', ['tableFilters' => ['is_active' => ['value' => '0']]]), $cards[2]['url']);
        $this->assertSame(RoleResource::roleNavigationItems()->count(), $cards[3]['count']);
    }

    public function test_review_queue_groups_pending_applications_and_escapes_form_names_in_both_languages(): void
    {
        $form = CustomForm::create(['name' => '<script>Example</script>', 'slug' => 'dashboard-review', 'is_active' => true]);
        $entries = [];
        foreach ([null, '', 'pending', 'draft', 'approved', 'rejected'] as $status) {
            $entries[] = $this->entry($form, $status);
        }
        $this->entry(CustomForm::create(['name' => 'Inactive form', 'slug' => 'inactive-dashboard-review', 'is_active' => false]), 'pending');
        $this->entry(CustomForm::create(['name' => 'Profile', 'slug' => 'profile', 'is_active' => true]), 'pending');
        $hidden = $this->entry($form, 'pending');
        $hidden->forceFill(['form_entries_deleted_at' => now()])->save();
        $draft = $this->entry($form, 'pending');
        $draft->forceFill(['data' => ['registration_status' => 'draft']])->save();
        $data = $this->data();
        $this->assertCount(1, $data['reviews']);
        $this->assertSame(3, (int) $data['reviews'][0]['count']);
        parse_str(parse_url($data['reviews'][0]['url'], PHP_URL_QUERY), $parameters);
        $this->assertSame((string) $form->id, $parameters['form_id']);
        Livewire::withQueryParams($parameters)->test(ListCustomFormEntries::class)
            ->assertCanSeeTableRecords([$entries[0], $entries[1], $entries[2], $entries[4], $entries[5]])
            ->assertCanNotSeeTableRecords([$entries[3], $hidden, $draft]);
        Livewire::withQueryParams([]);
        foreach (['en', 'km'] as $locale) {
            app()->setLocale($locale);
            Livewire::test(AdminOperationsOverview::class)->assertSuccessful()
                ->assertSee(__('dashboard.operations.pending_work'))->assertSee('<script>Example</script>')
                ->assertDontSeeHtml('<script>Example</script>')->assertDontSee('Inactive form');
        }
    }

    public function test_ams_and_backup_summaries_show_saved_results_without_hiding_failures(): void
    {
        $form = CustomForm::create(['name' => 'Sync form', 'slug' => 'dashboard-sync', 'is_active' => true]);
        $first = $this->entry($form, 'approved');
        $second = $this->entry($form, 'approved');
        AmsPaymentRequest::create(['custom_form_entry_id' => $first->id, 'sync_status' => 'synced', 'synced_at' => '2026-12-28 10:00:00', 'updated_at' => '2026-12-28 10:00:00']);
        AmsPaymentRequest::create(['custom_form_entry_id' => $second->id, 'sync_status' => 'failed', 'last_error' => 'private-error-never-show', 'updated_at' => '2026-12-29 10:00:00']);
        DB::table('ams_selection_result_syncs')->insert(['custom_form_entry_id' => $first->id, 'acknowledgement' => '{}', 'created_at' => '2026-12-28 11:00:00', 'updated_at' => '2026-12-28 11:00:00']);
        $backup = AuditLogBackupOperation::create(['type' => 'backup', 'status' => 'completed', 'record_count' => 23, 'size_bytes' => 100]);
        AuditLogBackupOperation::create(['type' => 'backup', 'status' => 'failed']);
        $restore = AuditLogBackupOperation::create(['type' => 'restore', 'status' => 'failed', 'backup_id' => $backup->id]);
        $data = $this->data();
        $this->assertSame('failed', $data['integrations'][0]['status']);
        $this->assertSame('2026-12-28 10:00:00', $data['integrations'][0]['synced_at']);
        $this->assertSame('synced', $data['integrations'][1]['status']);
        $this->assertSame($backup->id, $data['backup']->id);
        $this->assertSame($restore->id, $data['restore']->id);
        Livewire::test(AdminOperationsOverview::class)->assertSee('Failed')->assertDontSee('private-error-never-show');
    }

    public function test_missing_optional_tables_and_empty_history_are_handled_without_invented_success(): void
    {
        $data = $this->data();
        $this->assertSame(['no_history', 'no_history'], array_column($data['integrations'], 'status'));
        $this->assertNull($data['backup']);
        $this->assertNull($data['restore']);
        Schema::drop('audit_log_backup_chunks');
        Schema::drop('audit_log_backup_operations');
        Schema::drop('ams_payment_requests');
        Schema::drop('ams_selection_result_syncs');
        Livewire::test(AdminOperationsOverview::class)->assertSuccessful()->assertSee(__('dashboard.operations.no_integration_history'));
    }

    public function test_opening_and_refreshing_the_dashboard_do_not_write_records_or_contact_other_systems(): void
    {
        $form = CustomForm::create(['name' => 'Read-only check', 'slug' => 'dashboard-read-only', 'is_active' => true]);
        $entry = $this->entry($form, 'pending');
        AmsPaymentRequest::create(['custom_form_entry_id' => $entry->id, 'sync_status' => 'pending', 'attempts' => 2]);
        $before = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $before[$table] = DB::table($table)->get()->all();
        }
        Livewire::test(Dashboard::class)->assertSuccessful()->call('$refresh')->assertSuccessful();
        Livewire::test(AdminOperationsOverview::class)->assertSuccessful()->call('$refresh')->assertSuccessful();
        foreach ($before as $table => $records) {
            $this->assertEquals($records, DB::table($table)->get()->all(), 'Dashboard changed '.$table);
        }
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    private function data(): array
    {
        return (new ReflectionMethod(AdminOperationsOverview::class, 'getViewData'))->invoke(new AdminOperationsOverview);
    }

    private function actor(string $role): User
    {
        $name = 'dashboard_'.$role;
        $user = User::forceCreate(['name' => $name, 'username' => $name, 'email' => $name.'@example.test', 'date_of_birth' => '2000-01-01', 'password' => 'TestPassword123!', 'registration_type' => $role === 'candidate' ? 'student' : 'admin', 'is_active' => true]);
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    private function entry(CustomForm $form, ?string $status): CustomFormEntry
    {
        return CustomFormEntry::forceCreate(['custom_form_id' => $form->id, 'created_by' => auth()->id(), 'review_status' => $status, 'data' => ['registration_status' => $status]]);
    }
}
