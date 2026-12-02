<?php

namespace App\Support;

use App\Models\NotOpenNoticeSetting;
use Chanthoeun\FilamentCustomForms\Models\CustomForm;
use Illuminate\Support\Arr;

class NotOpenNotice
{
    public const TEXT_FIELDS = [
        'heading_en', 'heading_km', 'title_en', 'title_km',
        'message_en', 'message_km', 'button_label_en', 'button_label_km',
    ];

    public static function defaultText(): array
    {
        $defaults = [];
        foreach (['en', 'km'] as $locale) {
            foreach ([
                'heading' => 'app.application_not_open_title',
                'title' => 'app.application_not_open_title',
                'message' => 'app.application_not_open_message',
                'button_label' => 'navigation.dashboard',
            ] as $field => $translation) {
                $defaults[$field.'_'.$locale] = __($translation, [], $locale);
            }
        }

        return $defaults;
    }

    public static function withDefaults(array $settings): array
    {
        foreach (self::defaultText() as $field => $default) {
            if (blank($settings[$field] ?? null)) {
                $settings[$field] = $default;
            }
        }

        return $settings;
    }

    public static function settings(): array
    {
        return NotOpenNoticeSetting::query()->find(1)?->settings ?? [];
    }

    public static function updateSettings(array $settings): NotOpenNoticeSetting
    {
        return NotOpenNoticeSetting::query()->updateOrCreate(['id' => 1], [
            'settings' => self::withDefaults(Arr::only($settings, ['is_active', ...self::TEXT_FIELDS])),
        ]);
    }

    public static function isEnabled(?CustomForm $form): bool
    {
        return $form && $form->is_active && ! $form->isProfileForm()
            && (bool) (self::settings()['is_active'] ?? false);
    }

    public static function shouldShowInNavigation(int $formId): bool
    {
        return self::isEnabled(CustomForm::query()->find($formId))
            && ClosingDateWorkflow::shouldShowNotOpenNotice($formId);
    }

    public static function content(CustomForm $form): array
    {
        $settings = self::isEnabled($form) ? self::settings() : [];
        $locale = app()->getLocale() === 'km' ? 'km' : 'en';
        $fallback = $locale === 'km' ? 'en' : 'km';
        $text = static fn (string $key): string => trim((string) (
            filled($settings[$key.'_'.$locale] ?? null)
                ? $settings[$key.'_'.$locale]
                : ($settings[$key.'_'.$fallback] ?? '')
        ));

        return [
            'heading' => $text('heading') ?: __('app.application_not_open_title'),
            'title' => $text('title') ?: __('app.application_not_open_title'),
            'message' => $text('message') ?: __('app.application_not_open_message'),
            'button_label' => $text('button_label') ?: __('navigation.dashboard'),
        ];
    }
}
