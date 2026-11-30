<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final class PermanentMenuRecordDeletion
{
    public static function applications(Builder $query): int
    {
        return ApplicationMenuRecordStorage::clear($query);
    }

    public static function payments(Builder $query): int
    {
        if ($query->getModel()->getTable() !== 'payments') {
            throw new InvalidArgumentException('Unexpected payment table.');
        }

        return CashierMenuRecordStorage::clear($query);
    }

    public static function paymentStatusList(Builder $query): int
    {
        if ($query->getModel()->getTable() !== 'custom_form_entries') {
            throw new InvalidArgumentException('Unexpected payment-status table.');
        }

        return CashierMenuRecordStorage::clear($query);
    }
}
