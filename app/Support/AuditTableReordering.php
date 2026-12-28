<?php

namespace App\Support;

use Filament\Tables\Table;
use Illuminate\Support\Str;

class AuditTableReordering
{
    public static function before(Table $table, array $order): void
    {
        request()->attributes->set('audit.reorder.'.spl_object_id($table), self::values($table, $order));
    }

    public static function after(Table $table, array $order): void
    {
        $key = 'audit.reorder.'.spl_object_id($table);
        $before = request()->attributes->get($key, []);
        request()->attributes->remove($key);
        $after = self::values($table, $order);
        if ($before !== $after) {
            AuditLogger::log(
                action: 'reordered',
                oldValues: ['positions' => $before],
                newValues: ['positions' => $after],
                metadata: ['module' => Str::headline(class_basename($table->getModel())), 'order_column' => $table->getReorderColumn()],
            );
        }
    }

    private static function values(Table $table, array $order): array
    {
        $query = $table->getQuery();
        $model = $query->getModel();

        return (clone $query)->whereKey($order)->reorder()->orderBy($model->getQualifiedKeyName())
            ->pluck($table->getReorderColumn(), $model->getQualifiedKeyName())->all();
    }
}
