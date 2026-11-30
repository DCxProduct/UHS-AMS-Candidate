<?php

namespace App\Support;

use Filament\Forms\Components\Field;

final class CustomFormDefaultData
{
    public const TYPES = [
        'text', 'text_input', 'textarea', 'email', 'phone', 'number', 'number_input',
        'money', 'date', 'date_picker', 'time_picker', 'boolean', 'toggle', 'checkbox',
        'select', 'select_dropdown', 'radio', 'checkbox_list', 'multi_select',
    ];

    public static function apply(Field $component, string $type, array $options): void
    {
        if (! in_array($type, self::TYPES, true) || ! filled($options['default_value'] ?? null)) {
            return;
        }

        $value = $options['default_value'];
        if (in_array($type, ['boolean', 'toggle', 'checkbox'], true)) {
            $value = in_array($value, [true, 1, '1'], true);
        } elseif (in_array($type, ['checkbox_list', 'multi_select'], true) || ! empty($options['multiple'])) {
            $value = array_values((array) $value);
        }

        $locked = in_array($options['is_default_value_locked'] ?? false, [true, 1, '1'], true);

        $component
            ->default($value)
            ->afterStateHydrated(function (Field $component, $state) use ($value, $locked): void {
                if ($locked || blank($state)) {
                    $component->state($value);
                }
            });

        if ($locked) {
            $component
                ->disabled()
                ->dehydrated()
                ->dehydrateStateUsing(fn () => $value);
        }
    }
}
