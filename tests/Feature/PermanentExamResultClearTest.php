<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\ExamResults\Pages\ListExamResults;
use App\Filament\Admin\Resources\ExitExamResults\Pages\ListExitExamResults;
use App\Models\Role;
use App\Models\User;
use App\Support\MenuRecordVisibility;
use App\Support\PassedResultMenuOptions;
use App\Support\PassedResultStorage;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PermanentExamResultClearTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        Http::fake();
        Mail::fake();
        $admin = User::query()->forceCreate([
            'registration_type' => 'admin', 'name' => 'Result administrator',
            'username' => 'permanent-result-admin', 'email' => 'result-admin@example.test',
            'date_of_birth' => '2000-01-01', 'password' => 'test-password', 'is_active' => true,
        ]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
    }

    public static function menus(): array
    {
        return [
            'entrance' => [PassedResultMenuOptions::EXAM_RESULTS, ListExamResults::class],
            'exit' => [PassedResultMenuOptions::EXIT_EXAM_RESULTS, ListExitExamResults::class],
        ];
    }

    #[DataProvider('menus')]
    public function test_ui_clear_deletes_selected_results_without_changing_workflow_data_and_never_recreates_them(string $menu, string $page): void
    {
        [$form, $id] = $this->fixture($menu);
        [, $keep] = $this->fixture($menu);
        $otherMenu = $menu === PassedResultMenuOptions::EXAM_RESULTS ? PassedResultMenuOptions::EXIT_EXAM_RESULTS : PassedResultMenuOptions::EXAM_RESULTS;
        [, $opposite] = $this->fixture($otherMenu);
        $before = (array) DB::table('custom_form_entries')->find($id);
        $record = PassedResultStorage::query($menu)->findOrFail($id);

        Livewire::test($page)->assertCanSeeTableRecords([$record])
            ->call('clearDataFromTableSelection', [$id])
            ->assertCanNotSeeTableRecords([$record]);

        $this->assertDatabaseMissing($menu, ['id' => $id]);
        $this->assertDatabaseHas($menu, ['id' => $keep]);
        $this->assertDatabaseHas($otherMenu, ['id' => $opposite]);
        $column = MenuRecordVisibility::deletionColumn('hidden_from_'.$menu);
        $after = (array) DB::table('custom_form_entries')->find($id);
        $this->assertNotNull($after[$column]);
        unset($before[$column], $after[$column]);
        $this->assertSame($before, $after);

        DB::table('custom_form_entries')->where('id', $id)->update(['review_note' => 'Later application update']);
        $form->update(['is_active' => false]);
        $form->update(['is_active' => true]);
        $this->assertDatabaseMissing($menu, ['id' => $id]);
        $this->assertFalse(MenuRecordVisibility::includingCleared(fn (): bool => PassedResultStorage::query($menu)->whereKey($id)->exists()));
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    #[DataProvider('menus')]
    public function test_clear_respects_filters_and_selected_all_exclusions(string $menu, string $page): void
    {
        [, $first] = $this->fixture($menu, 'MATCH_ONE');
        [, $excluded] = $this->fixture($menu, 'MATCH_TWO');
        [, $outside] = $this->fixture($menu, 'OUTSIDE');

        $component = Livewire::test($page)->searchTable('MATCH_');
        $component->call('clearDataFromTableSelection', [$outside]);
        $this->assertDatabaseHas($menu, ['id' => $outside]);
        $component->call('clearDataFromTableSelection', [], true, [$excluded]);
        $this->assertDatabaseMissing($menu, ['id' => $first]);
        $this->assertDatabaseHas($menu, ['id' => $excluded]);
        $this->assertDatabaseHas($menu, ['id' => $outside]);
    }

    #[DataProvider('menus')]
    public function test_upgrade_purges_previously_hidden_results_and_preserves_applications(string $menu, string $page): void
    {
        $storage = require database_path('migrations/2026_11_29_000002_create_separate_exam_result_tables.php');
        $storage->rebuildTriggers();
        [, $cleared] = $this->fixture($menu);
        [, $visible] = $this->fixture($menu);
        $column = MenuRecordVisibility::deletionColumn('hidden_from_'.$menu);
        DB::table('custom_form_entries')->where('id', $cleared)->update([$column => now()->subDay()]);
        $before = DB::table('custom_form_entries')->orderBy('id')->get()->toArray();
        $this->assertDatabaseHas($menu, ['id' => $cleared]);

        $migration = require database_path('migrations/2026_11_29_000003_permanently_clear_exam_result_records.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseMissing($menu, ['id' => $cleared]);
        $this->assertDatabaseHas($menu, ['id' => $visible]);
        $this->assertEquals($before, DB::table('custom_form_entries')->orderBy('id')->get()->toArray());
        DB::table('custom_form_entries')->where('id', $cleared)->update(['review_note' => 'Cannot resurrect results']);
        $this->assertDatabaseMissing($menu, ['id' => $cleared]);
        $migration->down();
        $this->assertDatabaseMissing($menu, ['id' => $cleared]);
    }

    #[DataProvider('menus')]
    public function test_legacy_json_clears_stay_deleted_after_application_data_is_edited(string $menu, string $page): void
    {
        $storage = require database_path('migrations/2026_11_29_000002_create_separate_exam_result_tables.php');
        $storage->rebuildTriggers();
        [, $id] = $this->fixture($menu);
        $data = ['candidate_status' => 'passed', 'registration_status' => 'passed'];
        DB::table('custom_form_entries')->where('id', $id)->update([
            'data' => json_encode([...$data, 'hidden_from_'.$menu => true]),
        ]);
        $migration = require database_path('migrations/2026_11_29_000003_permanently_clear_exam_result_records.php');
        $migration->up();
        $this->assertDatabaseMissing($menu, ['id' => $id]);
        $column = MenuRecordVisibility::deletionColumn('hidden_from_'.$menu);
        $this->assertNotNull(DB::table('custom_form_entries')->where('id', $id)->value($column));

        DB::table('custom_form_entries')->where('id', $id)->update(['data' => json_encode($data)]);
        $this->assertDatabaseMissing($menu, ['id' => $id]);
    }

    #[DataProvider('menus')]
    public function test_failed_transaction_restores_the_result_and_its_visibility_marker(string $menu, string $page): void
    {
        [, $id] = $this->fixture($menu);
        $before = (array) DB::table('custom_form_entries')->find($id);
        DB::beginTransaction();
        $this->assertSame(1, PassedResultStorage::clear(PassedResultStorage::query($menu)->whereKey($id), $menu));
        $this->assertDatabaseMissing($menu, ['id' => $id]);
        DB::rollBack();

        $this->assertDatabaseHas($menu, ['id' => $id]);
        $this->assertSame($before, (array) DB::table('custom_form_entries')->find($id));
    }

    private function fixture(string $menu, string $name = 'Passed candidate'): array
    {
        $form = CustomForm::query()->create([
            'name' => 'Permanent results', 'slug' => 'permanent-results-'.uniqid(),
            'is_active' => true, 'passed_result_menu' => $menu,
        ]);
        $id = DB::table('custom_form_entries')->insertGetId([
            'custom_form_id' => $form->id, 'created_by' => auth()->id(), 'review_status' => 'passed',
            'data' => json_encode(['candidate_status' => 'passed', 'registration_status' => 'passed', 'first_name_en' => $name]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$form, $id];
    }
}
