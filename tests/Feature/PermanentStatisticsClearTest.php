<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\CandidateEntranceStatistics\Pages\ListCandidateEntranceStatistics;
use App\Filament\Admin\Resources\CandidateExitStatistics\Pages\ListCandidateExitStatistics;
use App\Models\CandidateEntranceStatistic;
use App\Models\CandidateExitStatistic;
use App\Models\Role;
use App\Models\User;
use App\Support\CandidateStatisticsSynchronizer;
use App\Support\StatisticsMenuOptions;
use App\Support\StatisticsRecordStorage;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PermanentStatisticsClearTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('app');
        Http::fake();
        Mail::fake();
        $admin = User::query()->forceCreate([
            'registration_type' => 'admin', 'name' => 'Statistics administrator',
            'username' => 'permanent-stats-admin', 'email' => 'stats-admin@example.test',
            'date_of_birth' => '2000-01-01', 'password' => 'test-password', 'is_active' => true,
        ]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
    }

    public static function menus(): array
    {
        return [
            'entrance' => [StatisticsMenuOptions::ENTRANCE_EXAM_STATISTICS, ListCandidateEntranceStatistics::class, 'candidate_entrance_statistics', 'entrance_statistics_deleted_at'],
            'exit' => [StatisticsMenuOptions::EXIT_EXAM_STATISTICS, ListCandidateExitStatistics::class, 'candidate_exit_statistics', StatisticsRecordStorage::EXIT_MARKER],
        ];
    }

    #[DataProvider('menus')]
    public function test_ui_clear_permanently_deletes_only_selected_statistics_and_preserves_application_facts(string $menu, string $page, string $table, string $marker): void
    {
        [$form, $entry, $id] = $this->fixture($menu);
        [, , $keep] = $this->fixture($menu);
        $before = $entry->fresh()->getAttributes();
        $stale = $entry->fresh();
        $component = Livewire::test($page)->assertCanSeeTableRecords([$id]);
        $this->assertTrue($component->instance()->getAction('clear_data')->isConfirmationRequired());
        $component->call('clearDataFromTableSelection', [$id]);
        $this->assertDatabaseMissing($table, ['id' => $id]);
        $this->assertDatabaseHas($table, ['id' => $keep]);
        $after = $entry->fresh()->getAttributes();
        $this->assertNotNull($after[$marker]);
        unset($before[$marker], $after[$marker]);
        $this->assertSame($before, $after);

        CandidateStatisticsSynchronizer::syncEntry($stale);
        $this->assertDatabaseMissing($table, ['id' => $id]);

        $entry->forceFill(['review_note' => 'Later application edit'])->saveQuietly();
        CandidateStatisticsSynchronizer::syncEntry($entry->fresh());
        CandidateStatisticsSynchronizer::syncPendingEntry($entry->fresh());
        CandidateStatisticsSynchronizer::syncForm($form);
        $form->update(['is_active' => false]);
        $form->update(['is_active' => true]);
        $this->assertDatabaseMissing($table, ['id' => $id]);
        if ($menu === StatisticsMenuOptions::EXIT_EXAM_STATISTICS) {
            $this->assertDatabaseMissing($table, ['custom_form_entry_id' => $entry->id]);
        }
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    #[DataProvider('menus')]
    public function test_clear_respects_search_selection_and_selected_all_exclusions(string $menu, string $page, string $table, string $marker): void
    {
        [, , $first] = $this->fixture($menu, 'MATCH_ONE');
        [, , $excluded] = $this->fixture($menu, 'MATCH_TWO');
        [, , $outside] = $this->fixture($menu, 'OUTSIDE');
        $component = Livewire::test($page)->searchTable('MATCH');
        $component->call('clearDataFromTableSelection', [$outside]);
        $this->assertDatabaseHas($table, ['id' => $outside]);
        $component->call('clearDataFromTableSelection', [], true, [$excluded]);
        $this->assertDatabaseMissing($table, ['id' => $first]);
        $this->assertDatabaseHas($table, ['id' => $excluded]);
        $this->assertDatabaseHas($table, ['id' => $outside]);
    }

    #[DataProvider('menus')]
    public function test_upgrade_purges_previously_hidden_statistics_and_blocks_resynchronization(string $menu, string $page, string $table, string $marker): void
    {
        $storage = require database_path('migrations/2026_11_29_000004_create_candidate_entrance_statistics_table.php');
        $storage->rebuildTriggers();
        [, $entry, $id] = $this->fixture($menu);
        [, , $keep] = $this->fixture($menu);
        if ($menu === StatisticsMenuOptions::ENTRANCE_EXAM_STATISTICS) {
            DB::table('custom_form_entries')->where('id', $entry->id)->update(['entrance_statistics_deleted_at' => now()->subDay()]);
        } else {
            DB::table($table)->where('id', $id)->update(['hidden_from_statistics' => true]);
        }
        $before = $entry->fresh()->getAttributes();
        $this->assertDatabaseHas($table, ['id' => $id]);
        $migration = require database_path('migrations/2026_11_29_000005_permanently_clear_statistics_records.php');
        $migration->up();
        $migration->up();
        $this->assertDatabaseMissing($table, ['id' => $id]);
        $this->assertDatabaseHas($table, ['id' => $keep]);
        $after = $entry->fresh()->getAttributes();
        $this->assertNotNull($after[$marker]);
        unset($before[$marker], $after[$marker]);
        $this->assertSame($before, $after);
        CandidateStatisticsSynchronizer::syncEntry($entry->fresh());
        $entry->forceFill(['review_note' => 'Cannot recreate cleared statistics'])->save();
        $this->assertDatabaseMissing($table, ['id' => $id]);
        $migration->down();
        $this->assertDatabaseMissing($table, ['id' => $id]);
    }

    #[DataProvider('menus')]
    public function test_rollback_restores_the_statistics_row_and_clear_marker_together(string $menu, string $page, string $table, string $marker): void
    {
        [, $entry, $id] = $this->fixture($menu);
        DB::beginTransaction();
        $model = $menu === StatisticsMenuOptions::EXIT_EXAM_STATISTICS ? CandidateExitStatistic::class : CandidateEntranceStatistic::class;
        $this->assertSame(1, StatisticsRecordStorage::clear($model::query()->whereKey($id), $menu));
        $this->assertDatabaseMissing($table, ['id' => $id]);
        DB::rollBack();
        $this->assertDatabaseHas($table, ['id' => $id]);
        $this->assertNull($entry->fresh()->getAttribute($marker));
    }

    public function test_exit_statistics_id_is_not_mistaken_for_the_application_id(): void
    {
        [, $entry, $id] = $this->fixture(StatisticsMenuOptions::EXIT_EXAM_STATISTICS);
        DB::table('candidate_exit_statistics')->where('id', $id)->update(['id' => $id + 1000]);
        Livewire::test(ListCandidateExitStatistics::class)->call('clearDataFromTableSelection', [$id + 1000]);
        $this->assertDatabaseMissing('candidate_exit_statistics', ['custom_form_entry_id' => $entry->id]);
        $this->assertNotNull($entry->fresh()->getAttribute(StatisticsRecordStorage::EXIT_MARKER));
    }

    public function test_upgrade_handles_entrance_json_flags_and_exit_timestamp_clears(): void
    {
        $storage = require database_path('migrations/2026_11_29_000004_create_candidate_entrance_statistics_table.php');
        $storage->rebuildTriggers();
        [, $entrance, $entranceId] = $this->fixture(StatisticsMenuOptions::ENTRANCE_EXAM_STATISTICS);
        [, $exit, $exitId] = $this->fixture(StatisticsMenuOptions::EXIT_EXAM_STATISTICS);
        $data = $entrance->fresh()->data;
        DB::table('custom_form_entries')->where('id', $entrance->id)->update([
            'data' => json_encode([...$data, 'hidden_from_review_applications' => true]),
        ]);
        DB::table('candidate_exit_statistics')->where('id', $exitId)->update(['statistics_deleted_at' => now()->subDay()]);

        $migration = require database_path('migrations/2026_11_29_000005_permanently_clear_statistics_records.php');
        $migration->up();

        $this->assertDatabaseMissing('candidate_entrance_statistics', ['id' => $entranceId]);
        $this->assertDatabaseMissing('candidate_exit_statistics', ['id' => $exitId]);
        $this->assertNotNull($entrance->fresh()->entrance_statistics_deleted_at);
        $this->assertNotNull($exit->fresh()->getAttribute(StatisticsRecordStorage::EXIT_MARKER));
        DB::table('custom_form_entries')->where('id', $entrance->id)->update(['data' => json_encode($data)]);
        CandidateStatisticsSynchronizer::syncEntry($exit->fresh());
        $this->assertDatabaseMissing('candidate_entrance_statistics', ['id' => $entranceId]);
        $this->assertDatabaseMissing('candidate_exit_statistics', ['custom_form_entry_id' => $exit->id]);
    }

    private function fixture(string $menu, string $name = 'Passed candidate'): array
    {
        $form = CustomForm::query()->create([
            'name' => 'Permanent statistics', 'slug' => 'permanent-statistics-'.uniqid(),
            'is_active' => true, 'statistics_menu' => $menu, 'requires_payment' => false,
        ]);
        $entry = CustomFormEntry::query()->forceCreate([
            'custom_form_id' => $form->id, 'created_by' => auth()->id(), 'review_status' => 'approved',
            'data' => ['candidate_status' => 'pending', 'registration_status' => 'approved', 'first_name_en' => $name],
        ]);
        CandidateStatisticsSynchronizer::syncEntry($entry);
        $id = $menu === StatisticsMenuOptions::EXIT_EXAM_STATISTICS
            ? CandidateExitStatistic::query()->where('custom_form_entry_id', $entry->id)->sole()->id
            : $entry->id;

        return [$form, $entry, $id];
    }
}
