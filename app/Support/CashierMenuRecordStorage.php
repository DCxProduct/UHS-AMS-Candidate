<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Delete list membership permanently while retaining authoritative workflow/payment facts. */
final class CashierMenuRecordStorage
{
    public const TABLES = [
        'custom_form_entries' => 'payment_status_list_records',
        'payments' => 'payment_list_records',
    ];

    public static function visible(Builder $query): Builder
    {
        $source = $query->getModel()->getTable();
        $table = self::TABLES[$source] ?? throw new InvalidArgumentException('Unexpected cashier source table.');
        if (! Schema::hasTable($table)) {
            return $query;
        }

        return $query->whereExists(fn (QueryBuilder $membership): QueryBuilder => $membership
            ->selectRaw('1')->from($table)->whereColumn($table.'.id', $source.'.id'));
    }

    public static function clear(Builder $query): int
    {
        $source = $query->getModel()->getTable();
        $table = self::TABLES[$source] ?? throw new InvalidArgumentException('Unexpected cashier source table.');
        $marker = $source === 'payments' ? 'records_cleared_at' : 'payment_status_lists_deleted_at';

        return DB::transaction(function () use ($query, $source, $table, $marker): int {
            $ids = (clone $query)->reorder()->pluck($source.'.id')->all();
            // Match the lock order used by payment recording and workflow actions.
            DB::table($source)->whereIntegerInRaw('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
            $ids = (clone $query)->whereKey($ids)->reorder()->pluck($source.'.id')->all();
            $ids = DB::table($table)->whereIntegerInRaw('id', $ids)->pluck('id')->all();

            // This is a permanent-list tombstone, not a recoverable deleted row.
            // Keep source business facts and timestamps unchanged, and prevent backfill resurrection.
            DB::table($source)->whereIntegerInRaw('id', $ids)->whereNull($marker)->update([$marker => now()]);

            return DB::table($table)->whereIntegerInRaw('id', $ids)->delete();
        });
    }
}
