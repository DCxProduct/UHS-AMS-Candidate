<?php

use App\Support\MenuRecordVisibility;
use App\Support\StatisticsRecordStorage;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('custom_form_entries', StatisticsRecordStorage::EXIT_MARKER)) {
            Schema::table('custom_form_entries', function (Blueprint $table): void {
                $table->timestamp(StatisticsRecordStorage::EXIT_MARKER)->nullable()->index();
            });
        }

        $storage = require __DIR__.'/2026_11_29_000004_create_candidate_entrance_statistics_table.php';
        $storage->rebuildTriggers(excludeCleared: true);

        // Persist legacy JSON-only entrance clears before removing their statistics rows.
        CustomFormEntry::query()->whereNull('entrance_statistics_deleted_at')
            ->whereNot(fn (Builder $query): Builder => MenuRecordVisibility::visible($query, 'hidden_from_review_applications'))
            ->toBase()->update(['entrance_statistics_deleted_at' => now()]);
        $retained = MenuRecordVisibility::visible(CustomFormEntry::query(), 'hidden_from_review_applications')->select('id');
        DB::table('candidate_entrance_statistics')->whereNotIn('id', $retained->toBase())->delete();

        // Exit statistics use their own primary keys; correlate to the application explicitly.
        $clearedExit = DB::table('candidate_exit_statistics')->select('custom_form_entry_id')
            ->whereNotNull('custom_form_entry_id')
            ->where(fn ($query) => $query->whereNotNull('statistics_deleted_at')->orWhere('hidden_from_statistics', true));
        DB::table('custom_form_entries')->whereIn('id', $clearedExit)
            ->whereNull(StatisticsRecordStorage::EXIT_MARKER)
            ->update([StatisticsRecordStorage::EXIT_MARKER => now()]);
        DB::table('candidate_exit_statistics')->where(function ($query): void {
            $query->whereNotNull('statistics_deleted_at')->orWhere('hidden_from_statistics', true)
                ->orWhereIn('custom_form_entry_id', DB::table('custom_form_entries')->select('id')
                    ->whereNotNull(StatisticsRecordStorage::EXIT_MARKER));
        })->delete();
    }

    public function down(): void
    {
        $storage = require __DIR__.'/2026_11_29_000004_create_candidate_entrance_statistics_table.php';
        $storage->rebuildTriggers();
        Schema::table('custom_form_entries', function (Blueprint $table): void {
            $table->dropIndex([StatisticsRecordStorage::EXIT_MARKER]);
            $table->dropColumn(StatisticsRecordStorage::EXIT_MARKER);
        });
        // Deleted statistics are not restored by rollback.
    }
};
