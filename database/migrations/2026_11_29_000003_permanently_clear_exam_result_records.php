<?php

use App\Support\MenuRecordVisibility;
use App\Support\PassedResultStorage;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $storage = require __DIR__.'/2026_11_29_000002_create_separate_exam_result_tables.php';
        $storage->rebuildTriggers(excludeCleared: true);

        // Remove results already cleared with the older UI, preserving applications.
        foreach (PassedResultStorage::TABLES as $menu => $table) {
            $flag = 'hidden_from_'.$menu;
            $column = MenuRecordVisibility::deletionColumn($flag);
            // Older JSON-only clears need the durable marker as well.
            CustomFormEntry::query()->whereNull($column)
                ->whereNot(fn (Builder $query): Builder => MenuRecordVisibility::visible($query, $flag))
                ->toBase()->update([$column => now()]);

            $retained = MenuRecordVisibility::visible(CustomFormEntry::query(), $flag)->select('id');
            DB::table($table)->whereNotIn('id', $retained->toBase())->delete();
        }
    }

    public function down(): void
    {
        $storage = require __DIR__.'/2026_11_29_000002_create_separate_exam_result_tables.php';
        $storage->rebuildTriggers();
        // Permanently deleted result records are not restored by rollback.
    }
};
