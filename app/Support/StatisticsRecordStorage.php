<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class StatisticsRecordStorage
{
    public const EXIT_MARKER = 'exit_statistics_deleted_at';

    public const TABLES = [
        StatisticsMenuOptions::ENTRANCE_EXAM_STATISTICS => 'candidate_entrance_statistics',
        StatisticsMenuOptions::EXIT_EXAM_STATISTICS => 'candidate_exit_statistics',
    ];

    public static function clear(Builder $query, string $menu): int
    {
        $table = self::TABLES[$menu] ?? throw new InvalidArgumentException('Unknown statistics menu.');
        if ($query->getModel()->getTable() !== $table) {
            throw new InvalidArgumentException('Unexpected statistics table.');
        }

        return DB::transaction(function () use ($query, $menu, $table): int {
            $exit = $menu === StatisticsMenuOptions::EXIT_EXAM_STATISTICS;
            $columns = $exit ? ['id', 'custom_form_entry_id'] : ['id'];
            $records = (clone $query)->reorder()->get($columns);
            $sourceIds = $records->pluck($exit ? 'custom_form_entry_id' : 'id')->filter()->unique()->all();

            // Use the same lock order as workflow services and spreadsheet imports.
            DB::table('custom_form_entries')->whereIntegerInRaw('id', $sourceIds)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $records = (clone $query)->whereKey($records->modelKeys())->reorder()->get($columns);
            $sourceIds = $records->pluck($exit ? 'custom_form_entry_id' : 'id')->filter()->unique()->all();
            $column = $exit ? self::EXIT_MARKER : 'entrance_statistics_deleted_at';
            DB::table('custom_form_entries')->whereIntegerInRaw('id', $sourceIds)
                ->whereNull($column)->update([$column => now()]);
            DB::table($table)->whereIntegerInRaw('id', $records->modelKeys())->delete();

            return $records->count();
        });
    }
}
