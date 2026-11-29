<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\CandidateEntranceStatistics\CandidateEntranceStatisticResource;
use App\Models\CandidateEntranceStatistic;
use App\Models\WorkflowNotification;
use App\Support\EntranceStatisticsQuery;
use App\Support\StatisticsMenuOptions;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SeparateEntranceStatisticsStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
    }

    public function test_upgrade_and_rollback_preserve_applications_and_copy_their_original_ids_and_fields(): void
    {
        $migration = $this->migration();
        $migration->down();
        $entrance = $this->entry($this->form());
        $hidden = $this->entry($this->form(), ['entrance_statistics_deleted_at' => now()->subDay()]);
        $exit = $this->entry($this->form(StatisticsMenuOptions::EXIT_EXAM_STATISTICS));
        $profile = $this->form();
        $profile->update(['slug' => 'profile']);
        $profileEntry = $this->entry($profile);
        $before = DB::table('custom_form_entries')->orderBy('id')->get()->toArray();

        $migration->up();

        $this->assertSame('candidate_entrance_statistics', (new CandidateEntranceStatistic)->getTable());
        $this->assertDatabaseHas('candidate_entrance_statistics', ['id' => $entrance]);
        $this->assertDatabaseHas('candidate_entrance_statistics', ['id' => $hidden]);
        $this->assertDatabaseMissing('candidate_entrance_statistics', ['id' => $exit]);
        $this->assertDatabaseMissing('candidate_entrance_statistics', ['id' => $profileEntry]);
        $this->assertDatabaseCount('candidate_entrance_statistics', 2);
        $this->assertSame(
            EntranceStatisticsQuery::apply(CustomFormEntry::query())->pluck('id')->all(),
            CandidateEntranceStatisticResource::getEloquentQuery()->pluck('id')->all(),
        );
        $source = (array) DB::table('custom_form_entries')->find($entrance);
        foreach ((array) DB::table('candidate_entrance_statistics')->find($entrance) as $column => $value) {
            $this->assertSame($source[$column], $value, $column);
        }
        $this->assertEquals($before, DB::table('custom_form_entries')->orderBy('id')->get()->toArray());
        $migration->down();
        $this->assertEquals($before, DB::table('custom_form_entries')->orderBy('id')->get()->toArray());
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_raw_application_updates_quiet_saves_and_deletes_keep_the_dedicated_table_in_sync(): void
    {
        $id = $this->entry($this->form());
        DB::table('custom_form_entries')->where('id', $id)->update([
            'candidate_id' => 'STAT-0042', 'review_status' => 'passed',
            'data' => json_encode(['candidate_status' => 'passed', 'first_name_en' => 'Released']),
        ]);
        $statistics = CandidateEntranceStatistic::query()->findOrFail($id);
        $this->assertSame('STAT-0042', $statistics->candidate_id);
        $this->assertSame('Released', data_get($statistics->data, 'first_name_en'));

        CustomFormEntry::query()->findOrFail($id)->forceFill(['review_note' => 'Quiet application edit'])->saveQuietly();
        $this->assertSame('Quiet application edit', $statistics->fresh()->review_note);
        $this->assertStringNotContainsString('custom_form_entries', CandidateEntranceStatisticResource::getEloquentQuery()->toSql());
        DB::table('custom_form_entries')->where('id', $id)->delete();
        $this->assertDatabaseMissing('candidate_entrance_statistics', ['id' => $id]);
    }

    public function test_statistics_model_writes_keep_the_original_application_lifecycle(): void
    {
        $form = $this->form();
        $statistics = CandidateEntranceStatistic::query()->create([
            'custom_form_id' => $form->id, 'data' => ['candidate_status' => 'pending'],
        ]);
        $this->assertDatabaseHas('custom_form_entries', ['id' => $statistics->id, 'custom_form_id' => $form->id]);
        $this->assertDatabaseHas('candidate_entrance_statistics', ['id' => $statistics->id]);
        $snapshot = $statistics->workflow_snapshot;

        $statistics->forceFill(['review_status' => 'approved', 'review_note' => 'Saved from statistics'])->saveQuietly();
        $this->assertSame('candidate_entrance_statistics', $statistics->getTable());
        $this->assertDatabaseHas('custom_form_entries', ['id' => $statistics->id, 'review_note' => 'Saved from statistics']);
        $this->assertSame($snapshot, $statistics->fresh()->workflow_snapshot);
        $this->assertDatabaseCount('custom_form_entries', 1);
    }

    public function test_legacy_payment_changes_are_reflected_without_changing_the_application(): void
    {
        $form = $this->form();
        $form->update(['requires_payment' => true]);
        $id = $this->entry($form);
        $this->assertDatabaseHas('candidate_entrance_statistics', ['id' => $id]);
        $this->assertFalse(CandidateEntranceStatisticResource::getEloquentQuery()->whereKey($id)->exists());
        $before = (array) DB::table('custom_form_entries')->find($id);
        $payment = DB::table('payments')->insertGetId([
            'form_id' => $form->id, 'custom_form_entry_id' => $id, 'status_payt' => 'paid',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertTrue(CandidateEntranceStatisticResource::getEloquentQuery()->whereKey($id)->exists());
        DB::table('payments')->where('id', $payment)->update(['status_payt' => 'unpaid']);
        $this->assertFalse(CandidateEntranceStatisticResource::getEloquentQuery()->whereKey($id)->exists());
        DB::table('ams_payment_requests')->insert([
            'custom_form_entry_id' => $id, 'payment_status' => 'paid',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertTrue(CandidateEntranceStatisticResource::getEloquentQuery()->whereKey($id)->exists());
        $this->assertSame($before, (array) DB::table('custom_form_entries')->find($id));
    }

    public function test_statistics_edits_cannot_replace_the_frozen_workflow_or_its_progress(): void
    {
        $form = $this->form();
        $workflow = WorkflowNotification::query()->create([
            'name' => 'Frozen entrance statistics workflow',
            'stages' => array_map(fn (string $type): array => ['type' => 'stage', 'data' => [
                'stage_type' => $type, 'stage_name' => $type,
                'responsible_role' => ['admin'], 'notification_channels' => [],
            ]], ['form_submission', 'awaiting_results', 'completed']),
        ]);
        $workflow->forms()->attach($form);
        $record = CandidateEntranceStatistic::query()->forceCreate([
            'custom_form_id' => $form->id, 'review_status' => 'pending',
            'data' => ['candidate_status' => 'pending', 'registration_status' => 'pending'],
        ]);
        $snapshot = $record->fresh()->workflow_snapshot;
        $progress = data_get($record->fresh()->data, 'workflow_progress');
        $this->assertTrue($snapshot['has_workflow']);
        $this->assertIsArray($progress);

        $record->forceFill([
            'workflow_snapshot' => ['has_workflow' => false],
            'data' => ['candidate_status' => 'pending', 'workflow_progress' => ['finished' => true]],
        ])->save();

        $source = CustomFormEntry::query()->findOrFail($record->id);
        $this->assertSame($snapshot, $source->workflow_snapshot);
        $this->assertSame($progress, data_get($source->data, 'workflow_progress'));
        $this->assertSame($snapshot, $record->fresh()->workflow_snapshot);
        $this->assertSame($progress, data_get($record->fresh()->data, 'workflow_progress'));
    }

    public function test_form_routing_moves_legacy_records_and_respects_frozen_workflow_routes(): void
    {
        $form = $this->form();
        $legacy = $this->entry($form);
        $frozen = $this->entry($form, ['workflow_snapshot' => json_encode([
            'schema_version' => 1, 'has_workflow' => true, 'requires_payment' => false,
            'statistics_menu' => StatisticsMenuOptions::ENTRANCE_EXAM_STATISTICS, 'stages' => [],
        ])]);
        $form->update(['statistics_menu' => StatisticsMenuOptions::EXIT_EXAM_STATISTICS]);
        $this->assertDatabaseMissing('candidate_entrance_statistics', ['id' => $legacy]);
        $this->assertDatabaseHas('candidate_entrance_statistics', ['id' => $frozen]);
        $form->update(['statistics_menu' => StatisticsMenuOptions::ENTRANCE_EXAM_STATISTICS]);
        $this->assertDatabaseHas('candidate_entrance_statistics', ['id' => $legacy]);
    }

    public function test_transaction_rollback_restores_application_and_statistics_together(): void
    {
        $id = $this->entry($this->form());
        DB::beginTransaction();
        DB::table('custom_form_entries')->where('id', $id)->update(['review_note' => 'Rolled back edit']);
        $this->assertDatabaseHas('candidate_entrance_statistics', ['id' => $id, 'review_note' => 'Rolled back edit']);
        DB::rollBack();
        $this->assertDatabaseHas('custom_form_entries', ['id' => $id, 'review_note' => null]);
        $this->assertDatabaseHas('candidate_entrance_statistics', ['id' => $id, 'review_note' => null]);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_29_000004_create_candidate_entrance_statistics_table.php');
    }

    private function form(string $menu = StatisticsMenuOptions::ENTRANCE_EXAM_STATISTICS): CustomForm
    {
        return CustomForm::query()->create([
            'name' => 'Separated entrance statistics', 'slug' => 'separate-entrance-'.uniqid(),
            'is_active' => true, 'statistics_menu' => $menu, 'requires_payment' => false,
        ]);
    }

    private function entry(CustomForm $form, array $overrides = []): int
    {
        return DB::table('custom_form_entries')->insertGetId([
            'custom_form_id' => $form->id, 'review_status' => 'approved',
            'data' => json_encode(['candidate_status' => 'pending', 'registration_status' => 'approved']),
            'created_at' => now(), 'updated_at' => now(), ...$overrides,
        ]);
    }
}
