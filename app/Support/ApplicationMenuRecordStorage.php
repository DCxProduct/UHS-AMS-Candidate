<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Permanent application-list deletion without deleting the workflow's source application. */
final class ApplicationMenuRecordStorage
{
    public const TABLE = 'application_list_records';

    public static function visible(Builder $query): Builder
    {
        self::validateSource($query);
        if (! Schema::hasTable(self::TABLE)) {
            return $query;
        }

        return $query->whereExists(fn (QueryBuilder $membership): QueryBuilder => $membership
            ->selectRaw('1')->from(self::TABLE)->whereColumn(self::TABLE.'.id', 'custom_form_entries.id'));
    }

    public static function clear(Builder $query): int
    {
        self::validateSource($query);

        return DB::transaction(function () use ($query): int {
            $ids = (clone $query)->reorder()->pluck('custom_form_entries.id')->all();
            DB::table('custom_form_entries')->whereIntegerInRaw('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
            $ids = (clone $query)->whereKey($ids)->reorder()->pluck('custom_form_entries.id')->all();
            $ids = DB::table(self::TABLE)->whereIntegerInRaw('id', $ids)->pluck('id')->all();

            // The source marker prevents re-creation; business facts, workflow and other menus are retained.
            DB::table('custom_form_entries')->whereIntegerInRaw('id', $ids)->whereNull('form_entries_deleted_at')
                ->update(['form_entries_deleted_at' => now()]);

            return DB::table(self::TABLE)->whereIntegerInRaw('id', $ids)->delete();
        });
    }

    private static function validateSource(Builder $query): void
    {
        if ($query->getModel()->getTable() !== 'custom_form_entries') {
            throw new InvalidArgumentException('Unexpected application-list source table.');
        }
    }
}
