<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Payments\Pages\ListPayments;
use App\Filament\Admin\Resources\PaymentStatusLists\PaymentStatusListResource;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\AdminMenuOverview;
use App\Filament\Widgets\AdminOperationsOverview;
use App\Filament\Widgets\AdminSidebarFormsTable;
use App\Filament\Widgets\AdminStatsOverview;
use App\Filament\Widgets\CandidateMenuOverview;
use App\Filament\Widgets\CandidateStatsOverview;
use App\Filament\Widgets\CashierStatsOverview;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use App\Support\FilamentActionPermissions;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StaffDashboardPresentationTest extends TestCase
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
    }

    public static function staffRoles(): array
    {
        return array_map(fn (string $role): array => [$role], [
            'cashier', 'cashier_manager', 'cashier_officer',
            'registrar', 'registrar_manager', 'registrar_officer',
        ]);
    }

    #[DataProvider('staffRoles')]
    public function test_staff_ui_keeps_existing_counts_links_permissions_and_all_database_records(string $role): void
    {
        $actor = $this->actor($role, [
            'ViewAny:PaymentStatusList', 'ViewAny:Payment', 'ViewAny:CandidateEntranceStatistic',
            'ViewAny:ExamResult', 'ViewAny:ExitExamResult', 'ViewAny:ClosingDate', 'ViewAny:CustomFormEntry',
        ]);
        $this->actingAs($actor);
        $form = CustomForm::create(['name' => 'Existing applications', 'slug' => 'staff-ui-check', 'is_active' => true, 'requires_payment' => true]);
        $entries = [];
        foreach (['pending', 'approved', 'passed', 'rejected', 'draft'] as $status) {
            $entries[] = CustomFormEntry::forceCreate([
                'custom_form_id' => $form->id, 'review_status' => $status,
                'data' => ['registration_status' => $status],
            ]);
        }
        Payment::create(['receipt_number' => 'STAFF-UI-001', 'custom_form_entry_id' => $entries[1]->id,
            'form_id' => $form->id, 'status_payt' => 'paid', 'amount_usd' => 5, 'datetime_pay' => now()]);
        $cashier = str_starts_with($role, 'cashier');
        $statsClass = $cashier ? CashierStatsOverview::class : AdminStatsOverview::class;
        $stats = (new ReflectionMethod($statsClass, 'getStats'))->invoke(new $statsClass);
        $this->assertSame($cashier ? ['2', '1', '1'] : ['4', '2', '1', '1'], array_map(fn ($stat) => $stat->getValue(), $stats));
        $this->assertSame(
            $cashier ? [CashierStatsOverview::class, AdminMenuOverview::class] : [AdminStatsOverview::class, AdminMenuOverview::class, AdminSidebarFormsTable::class],
            (new Dashboard)->getWidgets(),
        );
        $this->assertSame('uhs-staff-dashboard', (new Dashboard)->getExtraBodyAttributes()['class']);
        $this->assertArrayNotHasKey('class', (new ListPayments)->getExtraBodyAttributes());
        $before = $this->databaseSnapshot();
        foreach (['en', 'km'] as $locale) {
            app()->setLocale($locale);
            $data = $this->menuData();
            $this->assertTrue($data['staff_layout']);
            $page = Livewire::test(AdminMenuOverview::class)->assertSuccessful()
                ->assertSeeHtml('class="uhs-operations uhs-staff-overview"')
                ->assertDontSeeHtml('class="uhs-admin-overview"');
            foreach ($data['items'] as $item) {
                $page->assertSee($item['label'])->assertSee($item['display_count'])
                    ->assertSeeHtml('href="'.e($item['url']).'"');
            }
            Livewire::test($statsClass)->assertSuccessful();
            Livewire::test(Dashboard::class)->assertSuccessful()->call('$refresh')->assertSuccessful()
                ->assertActionHidden('create_system_user')->assertActionHidden('audit_logs')->assertActionHidden('roles');
        }
        $this->assertEquals($before, $this->databaseSnapshot());
        $after = (new ReflectionMethod($statsClass, 'getStats'))->invoke(new $statsClass);
        $this->assertSame(array_map(fn ($stat) => $stat->getValue(), $stats), array_map(fn ($stat) => $stat->getValue(), $after));
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_staff_module_table_keeps_resource_permissions_and_handles_an_empty_menu(): void
    {
        $actor = $this->actor('cashier_officer', ['ViewAny:PaymentStatusList']);
        $this->actingAs($actor);
        $data = $this->menuData();
        $this->assertSame([PaymentStatusListResource::getUrl('index')], array_column($data['items'], 'url'));
        Livewire::test(AdminMenuOverview::class)->assertSee(PaymentStatusListResource::getNavigationLabel());
        $actor->revokePermissionTo('ViewAny:PaymentStatusList');
        $this->actingAs($actor->fresh());
        $this->assertSame([], $this->menuData()['items']);
        Livewire::test(AdminMenuOverview::class)->assertSuccessful()->assertSee(__('dashboard.no_tracking_description'));
    }

    public function test_admin_candidate_and_other_menus_do_not_use_the_staff_layout(): void
    {
        foreach (['admin', 'candidate', 'viewer'] as $role) {
            $this->actingAs($this->actor($role));
            $this->assertArrayNotHasKey('class', (new Dashboard)->getExtraBodyAttributes());
            Livewire::test(Dashboard::class)->assertSuccessful()->assertDontSeeHtml('class="uhs-operations uhs-staff-overview"');
            if ($role === 'admin') {
                $this->assertContains(AdminOperationsOverview::class, (new Dashboard)->getWidgets());
                Livewire::test(AdminMenuOverview::class)->assertSeeHtml('class="uhs-admin-overview"');
            } elseif ($role === 'candidate') {
                Livewire::test(CandidateMenuOverview::class)->assertSeeHtml('class="uhs-admin-overview"');
            }
        }
    }

    public function test_admin_role_keeps_admin_layout_when_the_account_also_has_a_cashier_role(): void
    {
        $actor = $this->actor('admin');
        $actor->assignRole(Role::findOrCreate('cashier_manager', 'web'));
        $this->actingAs($actor);
        $this->assertArrayNotHasKey('class', (new Dashboard)->getExtraBodyAttributes());
        $this->assertFalse($this->menuData()['staff_layout']);
        $this->assertContains(AdminOperationsOverview::class, (new Dashboard)->getWidgets());
    }

    public function test_candidate_statistics_stay_personal_and_the_dashboard_does_not_change_records(): void
    {
        $candidate = $this->actor('candidate');
        $other = $this->actor('viewer');
        $this->actingAs($candidate);
        $form = CustomForm::create(['name' => 'Candidate applications', 'slug' => 'candidate-ui-check', 'is_active' => true]);
        foreach (['pending', 'approved', 'passed', 'rejected', 'draft'] as $status) {
            CustomFormEntry::forceCreate(['custom_form_id' => $form->id, 'created_by' => $candidate->id,
                'review_status' => $status, 'data' => ['registration_status' => $status]]);
        }
        CustomFormEntry::forceCreate(['custom_form_id' => $form->id, 'created_by' => $other->id, 'review_status' => 'pending']);
        $profile = CustomForm::create(['name' => 'Profile', 'slug' => 'profile', 'is_active' => true]);
        CustomFormEntry::forceCreate(['custom_form_id' => $profile->id, 'created_by' => $candidate->id, 'review_status' => 'pending']);
        $stats = (new ReflectionMethod(CandidateStatsOverview::class, 'getStats'))->invoke(new CandidateStatsOverview);
        $this->assertSame(['4', '2', '1', '1'], array_map(fn ($stat) => $stat->getValue(), $stats));
        $before = $this->databaseSnapshot();
        foreach (['en', 'km'] as $locale) {
            app()->setLocale($locale);
            Livewire::test(Dashboard::class)->assertSuccessful()->call('$refresh')->assertSuccessful();
            Livewire::test(CandidateStatsOverview::class)->assertSuccessful()->call('$refresh')->assertSuccessful();
            Livewire::test(CandidateMenuOverview::class)->assertSuccessful()->call('$refresh')->assertSuccessful();
        }
        $this->assertEquals($before, $this->databaseSnapshot());
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    private function menuData(): array
    {
        return (new ReflectionMethod(AdminMenuOverview::class, 'getViewData'))->invoke(new AdminMenuOverview);
    }

    private function databaseSnapshot(): array
    {
        $snapshot = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $snapshot[$table] = DB::table($table)->get()->all();
        }

        return $snapshot;
    }

    private function actor(string $role, array $permissions = []): User
    {
        $name = 'staff_ui_'.$role;
        $user = User::forceCreate(['name' => $name, 'username' => $name, 'email' => $name.'@example.test',
            'registration_type' => $role === 'candidate' ? 'student' : 'admin',
            'password' => 'TestPassword123!', 'date_of_birth' => '2000-01-01', 'is_active' => true]);
        $user->assignRole(Role::findOrCreate($role, 'web'));
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }
}
