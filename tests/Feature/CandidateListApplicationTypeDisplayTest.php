<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\CandidateLists\Pages\ListCandidateLists;
use App\Models\CandidateList;
use App\Models\Role;
use App\Models\SystemUser;
use App\Models\User;
use App\Support\UserTypeOptions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class CandidateListApplicationTypeDisplayTest extends TestCase
{
    use RefreshDatabase;

    private const ASSOCIATE = 'national_entrance_exam_application_associate';

    private const BACHELOR = 'national_entrance_exam_application_bachelor';

    private const MASTER = 'continuing_master_of_science';

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        app()->setLocale('en');
        UserTypeOptions::options();
        $admin = User::create(['registration_type' => 'admin', 'name' => 'Type admin', 'username' => 'type-admin', 'password' => 'password', 'date_of_birth' => '1990-01-01', 'is_active' => true]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
    }

    protected function tearDown(): void
    {
        Filament::setCurrentPanel(null);
        parent::tearDown();
    }

    public function test_legacy_accounts_show_the_application_type_label_and_color_in_both_languages(): void
    {
        $records = [];
        foreach ([self::ASSOCIATE, self::MASTER, self::BACHELOR] as $index => $type) {
            $records[$type] = $this->candidate('legacy-'.$index, legacyType: $type);
        }
        $before = $this->storedAccounts();
        foreach (['en', 'km'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::test(ListCandidateLists::class);
            foreach ($records as $type => $record) {
                $page->assertTableColumnStateSet('candidate_type', UserTypeOptions::formatLabel($type), $record);
                $column = $page->instance()->getTable()->getColumn('candidate_type')->record($record);
                $this->assertSame(UserTypeOptions::colors()[$type], $column->getColor($column->getState()));
            }
        }
        $this->assertSame($before, $this->storedAccounts());
    }

    public function test_type_filter_and_search_use_the_same_legacy_type_as_the_badge(): void
    {
        $associate = $this->candidate('legacy-associate', legacyType: self::ASSOCIATE);
        $master = $this->candidate('legacy-master', legacyType: self::MASTER);
        $current = $this->candidate('current-bachelor', storedTypes: [self::BACHELOR]);
        $generic = $this->candidate('generic', storedTypes: ['candidate']);
        $page = Livewire::test(ListCandidateLists::class);
        $this->assertEqualsCanonicalizing(
            [self::ASSOCIATE, self::MASTER, self::BACHELOR, 'candidate'],
            array_keys($page->instance()->getTable()->getFilter('roles')->getOptions()),
        );
        $page->filterTable('roles', self::ASSOCIATE)
            ->assertCanSeeTableRecords([$associate])->assertCanNotSeeTableRecords([$master, $current, $generic]);
        Livewire::test(ListCandidateLists::class)->searchTable('Master Of Science')
            ->assertCanSeeTableRecords([$master])->assertCanNotSeeTableRecords([$associate, $current, $generic]);
        app()->setLocale('km');
        Livewire::test(ListCandidateLists::class)->searchTable(UserTypeOptions::formatLabel(self::ASSOCIATE))
            ->assertCanSeeTableRecords([$associate])->assertCanNotSeeTableRecords([$master, $current, $generic]);
    }

    public function test_current_type_wins_over_generic_and_legacy_roles_and_uncategorized_accounts_keep_the_fallback(): void
    {
        $current = $this->candidate('current-category', storedTypes: ['candidate', self::MASTER], legacyType: self::BACHELOR);
        $generic = $this->candidate('no-category');
        $page = Livewire::test(ListCandidateLists::class)
            ->assertTableColumnStateSet('candidate_type', UserTypeOptions::formatLabel(self::MASTER), $current)
            ->assertTableColumnStateSet('candidate_type', UserTypeOptions::formatLabel('candidate'), $generic);
        $page->filterTable('roles', self::MASTER)->assertCanSeeTableRecords([$current])->assertCanNotSeeTableRecords([$generic]);
        Livewire::test(ListCandidateLists::class)->filterTable('roles', self::BACHELOR)
            ->assertCanNotSeeTableRecords([$current, $generic]);
    }

    private function candidate(string $username, ?array $storedTypes = null, ?string $legacyType = null): CandidateList
    {
        $record = CandidateList::create([
            'name' => 'Test account', 'username' => $username, 'password' => 'password',
            'candidate_roles' => $storedTypes, 'is_active' => true,
        ]);
        $record->assignRole(Role::findOrCreate('candidate', 'web'));
        if ($legacyType !== null) {
            SystemUser::create(['name' => 'Legacy account', 'username' => $username, 'password' => 'password', 'roles' => [$legacyType], 'is_active' => true]);
        }

        return $record;
    }

    private function storedAccounts(): array
    {
        return [
            DB::table('users')->orderBy('id')->get()->toJson(),
            DB::table('system_users')->orderBy('id')->get()->toJson(),
            DB::table('model_has_roles')->orderBy('model_id')->orderBy('role_id')->get()->toJson(),
        ];
    }
}
