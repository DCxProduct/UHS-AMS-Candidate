<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\DateTimePicker;

class MaintenanceDateTimePicker extends DateTimePicker
{
    public function toEmbeddedHtml(): string
    {
        $html = parent::toEmbeddedHtml();
        if ($this->isNative() || ! $this->hasTime() || $this->hasSeconds()) {
            return $html;
        }

        $html = str_replace(
            'class="fi-fo-date-time-picker-panel"',
            'class="fi-fo-date-time-picker-panel uhs-maintenance-date-time-panel"',
            $html,
        );

        // Keep Filament's calendar, timezone casts, and date/time state handling.
        // Replace only its two numeric time inputs for this maintenance field.
        return preg_replace_callback(
            '~<div class="fi-fo-date-time-picker-time-inputs">.*?</div>~s',
            fn (): string => view('filament.admin.fields.maintenance-time-columns')->render(),
            $html,
            1,
        ) ?? $html;
    }
}
