<?php

namespace App\Support;

use App\Models\ExamResult;
use App\Models\ExitExamResult;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Results have dedicated rows; workflow commands retain the original application ID. */
final class PassedResultStorage
{
    public const TABLES = [
        PassedResultMenuOptions::EXAM_RESULTS => 'exam_results',
        PassedResultMenuOptions::EXIT_EXAM_RESULTS => 'exit_exam_results',
    ];

    public static function query(string $menu): Builder
    {
        return PassedResultMenuOptions::normalize($menu) === PassedResultMenuOptions::EXIT_EXAM_RESULTS
            ? ExitExamResult::query()
            : ExamResult::query();
    }

    public static function application(CustomFormEntry $record): CustomFormEntry
    {
        return in_array($record->getTable(), self::TABLES, true)
            ? CustomFormEntry::query()->findOrFail($record->getKey())
            : $record;
    }

    public static function clear(Builder $query, string $menu): int
    {
        $table = self::TABLES[$menu] ?? throw new InvalidArgumentException('Unknown result menu.');
        if ($query->getModel()->getTable() !== $table) {
            throw new InvalidArgumentException('Unexpected table for result clearing.');
        }

        return DB::transaction(function () use ($query, $menu, $table): int {
            $ids = (clone $query)->reorder()->pluck($query->getModel()->getQualifiedKeyName())->all();
            $column = MenuRecordVisibility::deletionColumn('hidden_from_'.$menu);

            // Keep the existing menu marker so application updates cannot recreate deleted results.
            DB::table('custom_form_entries')->whereIntegerInRaw('id', $ids)
                ->whereNull($column)->update([$column => now()]);
            DB::table($table)->whereIntegerInRaw('id', $ids)->delete();

            return count($ids);
        });
    }
}
