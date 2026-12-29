<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Support\Str;

/** A safe, field-by-field presentation of stored audit snapshots. Never mutates history. */
class AuditValueChanges
{
    public static function forRecord(AuditLog $record): array
    {
        // One-sided creation/deletion snapshots are not a before/after comparison.
        if (! is_array($record->old_values) || ! is_array($record->new_values)) {
            return [];
        }

        $before = AuditLogger::sanitize($record->old_values) ?? [];
        $after = AuditLogger::sanitize($record->new_values) ?? [];
        $lines = [];
        self::compare($before, $after, '', $lines);

        return $lines;
    }

    private static function compare(array $before, array $after, string $path, array &$lines): void
    {
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if (in_array((string) $key, ['created_at', 'updated_at', 'last_login_at', 'remember_token'], true)
                || ($path === '' && $key === 'id')) {
                continue;
            }
            $field = $path === '' ? (string) $key : $path.'.'.$key;
            $old = self::decode($before[$key] ?? null);
            $new = self::decode($after[$key] ?? null);
            if ($key === 'permissions' && self::isStringList($old) && self::isStringList($new)) {
                foreach (array_unique([...$old, ...$new]) as $permission) {
                    $wasAllowed = in_array($permission, $old, true);
                    $isAllowed = in_array($permission, $new, true);
                    if ($wasAllowed !== $isAllowed) {
                        $lines[] = __('audit_logs.change_fields.permissions').' · '.self::permissionLabel($permission).': '
                            .self::value($wasAllowed).' → '.self::value($isAllowed);
                    }
                }

                continue;
            }
            if (in_array((string) $key, ['roles', 'candidate_roles', 'allowed_roles', 'forms', 'majors', 'degreeLevels', 'allowed_custom_form_ids', 'allowed_users'], true)
                && is_array($old) && is_array($new) && array_is_list($old) && array_is_list($new)) {
                $old = array_values(array_unique($old, SORT_REGULAR));
                $new = array_values(array_unique($new, SORT_REGULAR));
                sort($old);
                sort($new);
                if ($old !== $new) {
                    $lines[] = self::label($field).': '.self::value($old).' → '.self::value($new);
                }

                continue;
            }
            if (is_array($old) || is_array($new)) {
                if (($old === null || is_array($old)) && ($new === null || is_array($new))) {
                    self::compare($old ?? [], $new ?? [], $field, $lines);
                } elseif ($old !== $new) {
                    $lines[] = self::label($field).': '.self::value($old).' → '.self::value($new);
                }

                continue;
            }
            if ($old === $new || (! is_bool($old) && ! is_bool($new) && $old !== null && $new !== null && (string) $old === (string) $new)) {
                continue;
            }
            if (Str::startsWith((string) $key, ['is_', 'has_']) && in_array($old, [0, 1, '0', '1', true, false], true)
                && in_array($new, [0, 1, '0', '1', true, false], true)) {
                $old = (bool) $old;
                $new = (bool) $new;
                if ($old === $new) {
                    continue;
                }
            }
            $lines[] = self::label($field).': '.self::value($old).' → '.self::value($new);
        }
    }

    private static function decode(mixed $value): mixed
    {
        if (is_string($value) && in_array(substr(ltrim($value), 0, 1), ['{', '['], true)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? (AuditLogger::sanitize($decoded) ?? []) : __('audit_logs.values.structured');
        }

        return $value;
    }

    private static function isStringList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value)
            && count(array_filter($value, 'is_string')) === count($value);
    }

    private static function label(string $path): string
    {
        $parts = explode('.', $path);
        if ($parts[0] === 'data') {
            array_shift($parts);
        }

        $labels = [];
        foreach ($parts as $index => $key) {
            $translation = 'audit_logs.change_fields.'.$key;
            $label = __($translation);
            if ($label === $translation) {
                $label = ctype_digit($key)
                    ? '#'.(($parts[$index - 1] ?? null) === 'positions' ? $key : (string) ((int) $key + 1))
                    : Str::headline($key);
            }
            $labels[] = $label;
        }

        return implode(' · ', $labels);
    }

    private static function permissionLabel(string $permission): string
    {
        [$action, $subject] = array_pad(explode(':', $permission, 2), 2, null);
        $key = 'filament-shield.resource_permission_prefixes_labels.'.Str::snake($action);
        $label = __($key);
        $label = $label !== $key ? $label : Str::headline($action);
        if ($subject !== null) {
            $key = 'audit_logs.values.modules.'.Str::snake($subject);
            $subjectLabel = __($key);
            $label .= ' ('.($subjectLabel !== $key ? $subjectLabel : Str::headline($subject)).')';
        }

        return $label;
    }

    private static function value(mixed $value): string
    {
        if ($value === null || $value === []) {
            return '—';
        }
        if ($value === '') {
            return __('audit_logs.values.empty');
        }
        if (is_bool($value)) {
            return __($value ? 'audit_logs.values.yes' : 'audit_logs.values.no');
        }
        if (is_array($value)) {
            if (array_is_list($value) && count(array_filter($value, 'is_scalar')) === count($value)) {
                return implode(', ', array_map(self::value(...), $value));
            }

            return __('audit_logs.values.structured');
        }

        return is_scalar($value) ? (string) $value : __('audit_logs.values.structured');
    }
}
