<?php

namespace App\Support;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Carbon;

class LocalizedDate
{
    public static function dayKhmerMonthYear(mixed $value): string
    {
        if (blank($value)) {
            return '-';
        }

        $date = self::parse($value);

        if (! $date) {
            return (string) $value;
        }

        return implode('-', [
            str_pad((string) $date->day, 2, '0', STR_PAD_LEFT),
            self::khmerMonth($date->month),
            (string) $date->year,
        ]);
    }

    public static function dayMonthYear(mixed $value): string
    {
        if (blank($value) || $value === '-') {
            return '-';
        }

        $date = self::parse($value);

        if (! $date) {
            return (string) $value;
        }

        $day = str_pad((string) $date->day, 2, '0', STR_PAD_LEFT);
        $year = (string) $date->year;
        $locale = app()->getLocale();

        if ($locale === 'km') {
            return implode('-', [
                self::toKhmerDigits($day),
                self::khmerMonth($date->month),
                self::toKhmerDigits($year),
            ]);
        }

        return implode('-', [
            $day,
            $date->format('M'),
            $year,
        ]);
    }

    /** @return array{day: string, month: string, year: string}|null */
    public static function formalDayMonthYearParts(mixed $value): ?array
    {
        if (blank($value)) {
            return null;
        }

        $date = self::parse($value);

        if (! $date) {
            return null;
        }

        $day = str_pad((string) $date->day, 2, '0', STR_PAD_LEFT);
        $year = (string) $date->year;

        if (app()->getLocale() === 'km') {
            return [
                'day' => self::toKhmerDigits($day),
                'month' => self::khmerMonth($date->month),
                'year' => self::toKhmerDigits($year),
            ];
        }

        return [
            'day' => $day,
            'month' => $date->format('M'),
            'year' => $year,
        ];
    }

    public static function dayMonthYearTime(mixed $value): string
    {
        if (blank($value)) {
            return '-';
        }

        $date = self::parse($value);

        if (! $date) {
            return (string) $value;
        }

        $formatted = self::dayMonthYear($date).' '.$date->format('H:i');

        return app()->getLocale() === 'km'
            ? self::toKhmerDigits($formatted)
            : $formatted;
    }

    public static function workflowDateTime(mixed $value): string
    {
        if (blank($value)) {
            return '-';
        }

        $date = self::parse($value);

        if (! $date) {
            return (string) $value;
        }

        if (app()->getLocale() === 'km') {
            return self::toKhmerDigits(
                $date->format('d').'-'.self::khmerMonth($date->month).'-'.$date->format('Y')
                .' ម៉ោង '.$date->format('g:i').' '.($date->hour < 12 ? 'ព្រឹក' : 'ល្ងាច'),
            );
        }

        return $date->format('d-F-Y').' at '.$date->format('g:i A');
    }

    public static function auditDateTime(mixed $value, string $format = 'd-M-Y H:i:s'): string
    {
        if (blank($value)) {
            return '-';
        }

        $date = self::parse($value);

        if (! $date) {
            return (string) $value;
        }

        return $date->format($format);
    }

    protected static function parse(mixed $value): ?CarbonInterface
    {
        $timezone = config('app.timezone', 'Asia/Phnom_Penh');

        if ($value instanceof CarbonInterface) {
            return $value->copy()->setTimezone($timezone);
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->setTimezone($timezone);
        }

        try {
            return Carbon::parse($value)->setTimezone($timezone);
        } catch (\Throwable) {
            return null;
        }
    }

    protected static function khmerMonth(int $month): string
    {
        return match ($month) {
            1 => 'មករា',
            2 => 'កុម្ភៈ',
            3 => 'មីនា',
            4 => 'មេសា',
            5 => 'ឧសភា',
            6 => 'មិថុនា',
            7 => 'កក្កដា',
            8 => 'សីហា',
            9 => 'កញ្ញា',
            10 => 'តុលា',
            11 => 'វិច្ឆិកា',
            12 => 'ធ្នូ',
            default => '',
        };
    }

    protected static function toKhmerDigits(string $value): string
    {
        return strtr($value, [
            '0' => '០',
            '1' => '១',
            '2' => '២',
            '3' => '៣',
            '4' => '៤',
            '5' => '៥',
            '6' => '៦',
            '7' => '៧',
            '8' => '៨',
            '9' => '៩',
        ]);
    }
}
