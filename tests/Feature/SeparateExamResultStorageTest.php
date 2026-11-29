<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\ExamResults\ExamResultResource;
use App\Filament\Admin\Resources\ExitExamResults\ExitExamResultResource;
use App\Models\ExamResult;
use App\Models\ExitExamResult;
use App\Support\PassedResultMenuOptions;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SeparateExamResultStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
    }

    public function test_upgrade_backfills_each_table_and_rollback_preserves_application_history(): void
    {
        $migration = $this->migration();
        $migration->down();
        $entrance = $this->entry($this->form(PassedResultMenuOptions::EXAM_RESULTS));
        $exit = $this->entry($this->form(PassedResultMenuOptions::EXIT_EXAM_RESULTS));
        $pending = $this->entry($this->form(PassedResultMenuOptions::EXAM_RESULTS), 'pending');
        DB::table('custom_form_entries')->where('id', $exit)->update(['passed_exit_deleted_at' => now()->subDay()]);
        $before = DB::table('custom_form_entries')->orderBy('id')->get()->toArray();

        $migration->up();

        $this->assertSame('exam_results', (new ExamResult)->getTable());
        $this->assertSame('exit_exam_results', (new ExitExamResult)->getTable());
        $this->assertDatabaseHas('exam_results', ['id' => $entrance]);
        $this->assertDatabaseHas('exit_exam_results', ['id' => $exit]);
        $this->assertDatabaseMissing('exam_results', ['id' => $pending]);
        $this->assertDatabaseCount('exam_results', 1);
        $this->assertDatabaseCount('exit_exam_results', 1);
        $this->assertNotNull(ExitExamResult::query()->findOrFail($exit)->passed_exit_deleted_at);
        $this->assertFalse(ExitExamResultResource::getEloquentQuery()->whereKey($exit)->exists());
        $this->assertEquals($before, DB::table('custom_form_entries')->orderBy('id')->get()->toArray());

        $migration->down();
        $this->assertEquals($before, DB::table('custom_form_entries')->orderBy('id')->get()->toArray());
        $migration->up();
        $this->assertDatabaseHas('exam_results', ['id' => $entrance]);
        $this->assertDatabaseCount('exit_exam_results', 1);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_raw_workflow_updates_release_and_refresh_only_the_correct_result_table(): void
    {
        $form = $this->form(PassedResultMenuOptions::EXIT_EXAM_RESULTS);
        $id = $this->entry($form, 'pending');
        $this->assertDatabaseMissing('exit_exam_results', ['id' => $id]);

        DB::table('custom_form_entries')->where('id', $id)->update([
            'review_status' => 'passed',
            'data' => json_encode(['candidate_status' => 'passed', 'first_name_en' => 'Released']),
        ]);
        $this->assertSame('Released', data_get(ExitExamResult::query()->findOrFail($id)->data, 'first_name_en'));
        $this->assertDatabaseMissing('exam_results', ['id' => $id]);

        DB::table('custom_form_entries')->where('id', $id)->update([
            'data' => json_encode(['candidate_status' => 'pending', 'first_name_en' => 'Reopened']),
        ]);
        $this->assertSame('Reopened', data_get(ExitExamResult::query()->findOrFail($id)->data, 'first_name_en'));
        $this->assertFalse(ExitExamResultResource::getEloquentQuery()->whereKey($id)->exists());

        DB::table('custom_form_entries')->where('id', $id)->delete();
        $this->assertDatabaseMissing('exit_exam_results', ['id' => $id]);
    }

    public function test_form_routing_moves_legacy_results_and_keeps_frozen_result_destinations(): void
    {
        $form = $this->form(PassedResultMenuOptions::EXAM_RESULTS);
        $legacy = $this->entry($form);
        $frozen = $this->entry($form, snapshot: [
            'schema_version' => 1, 'has_workflow' => true,
            'passed_result_menu' => PassedResultMenuOptions::EXAM_RESULTS, 'stages' => [],
        ]);

        $form->update(['passed_result_menu' => PassedResultMenuOptions::EXIT_EXAM_RESULTS]);

        $this->assertDatabaseHas('exit_exam_results', ['id' => $legacy]);
        $this->assertDatabaseMissing('exam_results', ['id' => $legacy]);
        $this->assertDatabaseHas('exam_results', ['id' => $frozen]);
        $this->assertDatabaseMissing('exit_exam_results', ['id' => $frozen]);
        $form->update(['is_active' => false]);
        $this->assertFalse(ExamResultResource::getEloquentQuery()->whereKey($frozen)->exists());
        $form->update(['is_active' => true]);
        $this->assertTrue(ExamResultResource::getEloquentQuery()->whereKey($frozen)->exists());
    }

    public function test_result_pages_read_their_own_tables_and_transaction_rollbacks_restore_both_stores(): void
    {
        $id = $this->entry($this->form(PassedResultMenuOptions::EXAM_RESULTS));
        $this->assertStringNotContainsString('custom_form_entries', ExamResultResource::getEloquentQuery()->toSql());
        $this->assertStringNotContainsString('custom_form_entries', ExitExamResultResource::getEloquentQuery()->toSql());
        $before = ExamResult::query()->findOrFail($id)->getAttributes();

        DB::beginTransaction();
        DB::table('custom_form_entries')->where('id', $id)->update(['review_note' => 'Changed in a transaction']);
        $this->assertSame('Changed in a transaction', ExamResult::query()->findOrFail($id)->review_note);
        DB::rollBack();

        $this->assertSame($before, ExamResult::query()->findOrFail($id)->getAttributes());
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_29_000002_create_separate_exam_result_tables.php');
    }

    private function form(string $menu): CustomForm
    {
        return CustomForm::query()->create([
            'name' => 'Separated results', 'slug' => 'separate-results-'.uniqid(),
            'is_active' => true, 'passed_result_menu' => $menu,
        ]);
    }

    private function entry(CustomForm $form, string $status = 'passed', ?array $snapshot = null): int
    {
        return DB::table('custom_form_entries')->insertGetId([
            'custom_form_id' => $form->id, 'review_status' => $status,
            'data' => json_encode(['candidate_status' => $status, 'registration_status' => $status]),
            'workflow_snapshot' => $snapshot === null ? null : json_encode($snapshot),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
