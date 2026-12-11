<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ClosingDateSchedule
{
    public static function select(Collection $schedules, bool $hasStatus = true): ?object
    {
        $latest = $schedules->sortByDesc('id')->first();
        $enabled = $schedules->filter(fn (object $schedule): bool => self::isEnabled($schedule, $hasStatus));

        if ($enabled->isEmpty()) {
            return $latest;
        }

        $last = $enabled
            ->sort(function (object $left, object $right): int {
                // An opening without an end date takes priority over any dated opening.
                $leftUnlimited = blank($left->end_date ?? null);
                $rightUnlimited = blank($right->end_date ?? null);

                if ($leftUnlimited !== $rightUnlimited) {
                    return $leftUnlimited ? -1 : 1;
                }

                if (! $leftUnlimited) {
                    $byEnd = strcmp(
                        Carbon::parse($right->end_date)->toDateString(),
                        Carbon::parse($left->end_date)->toDateString(),
                    );

                    if ($byEnd !== 0) {
                        return $byEnd;
                    }
                }

                return $right->id <=> $left->id;
            })
            ->first();

        // Treat all enabled openings as one continuous period, including gaps.
        // Return a computed copy so original records and their other settings stay intact.
        $window = clone $last;
        $window->start_date = $enabled->contains(fn (object $schedule): bool => blank($schedule->start_date ?? null))
            ? null
            : $enabled->min(fn (object $schedule): string => Carbon::parse($schedule->start_date)->toDateString());

        if ($window instanceof Model) {
            $window->syncOriginalAttribute('start_date');
        }

        // Keep an explicit closed/not-open fallback when this period is not current.
        return self::isOpenNow($window, $hasStatus) || ! $hasStatus || ($latest->status ?? null) === 'open'
            ? $window
            : $latest;
    }

    public static function isOpenNow(object $schedule, bool $hasStatus = true): bool
    {
        if (! self::isEnabled($schedule, $hasStatus)) {
            return false;
        }

        $start = $schedule->start_date ?? null;
        $end = $schedule->end_date ?? null;

        $today = today()->toDateString();

        return (blank($start) || Carbon::parse($start)->toDateString() <= $today)
            && (blank($end) || Carbon::parse($end)->toDateString() >= $today);
    }

    private static function isEnabled(object $schedule, bool $hasStatus): bool
    {
        return (! $hasStatus || ($schedule->status ?? null) === 'open')
            && (filled($schedule->start_date ?? null) || filled($schedule->end_date ?? null));
    }
}
