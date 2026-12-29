<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\SystemUser;
use App\Models\User;
use Chanthoeun\FilamentCustomForms\Models\CustomFormEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AuditLogger
{
    public static function log(
        string $action,
        ?Model $auditable = null,
        array $oldValues = [],
        array $newValues = [],
        ?string $description = null,
        array $metadata = [],
    ): void {
        if (in_array(strtolower($action), ['login', 'logout'], true)
            || request()->attributes->get('audit.exclude_auth', false)
            || ! Schema::hasTable('audit_logs')) {
            return;
        }

        $actor = auth()->user();

        $integration = request()->attributes->get('audit.integration');
        if (! $actor instanceof Model && ! is_string($integration)) {
            return;
        }

        $metadata = [...request()->attributes->get('audit.context', []), ...$metadata];

        if ($auditable) {
            $metadata['target_type'] = $auditable::class;
            $metadata['target_id'] = $auditable->getKey();
        }
        if ($actor instanceof SystemUser) {
            $metadata['actor_roles'] = $actor->roles;
        } elseif ($actor instanceof User) {
            $metadata['actor_roles'] = $actor->effectiveRoleNames()->all();
        }

        $data = [
            'actor_type' => $actor ? $actor::class : null,
            'actor_id' => $actor?->getKey(),
            'actor_name' => Str::limit(self::actorName($actor) ?? $integration ?? 'System', 255, ''),
            'action' => $action,
            'module' => Str::limit(self::moduleName($auditable, $metadata), 150, ''),
            'description' => $description ?: self::defaultDescription($action, $auditable, $actor),
        ];

        if (Schema::hasColumn('audit_logs', 'actor_role')) {
            $data['actor_role'] = Str::limit(self::actorRole($actor) ?? ($integration ? 'integration' : ''), 100, '') ?: null;
        }

        if (Schema::hasColumn('audit_logs', 'ip_address')) {
            $data['ip_address'] = filter_var(request()->ip(), FILTER_VALIDATE_IP) ?: null;
        }

        if (Schema::hasColumn('audit_logs', 'old_values')) {
            $data['old_values'] = self::sanitize($oldValues);
        }

        if (Schema::hasColumn('audit_logs', 'new_values')) {
            $data['new_values'] = self::sanitize($newValues);
        }

        if (Schema::hasColumn('audit_logs', 'metadata')) {
            $data['metadata'] = self::sanitize($metadata);
        }

        AuditLog::query()->create($data);
        request()->attributes->set('audit.log_count', (int) request()->attributes->get('audit.log_count', 0) + 1);
        if (($metadata['event_source'] ?? null) !== 'model') {
            request()->attributes->set('audit.explicit_count', self::explicitCount() + 1);
        }
        if (in_array($action, ['downloaded', 'exported'], true)) {
            request()->attributes->set('audit.download_logged', true);
        }
    }

    public static function explicitCount(): int
    {
        return (int) request()->attributes->get('audit.explicit_count', 0);
    }

    public static function logModelEvent(string $action, Model $model, array $oldValues = [], array $newValues = []): void
    {
        self::log(
            action: $action,
            auditable: $model,
            oldValues: $oldValues,
            newValues: $newValues,
            metadata: [
                'event_source' => 'model',
                'changed_fields' => array_values(array_unique([...array_keys($oldValues), ...array_keys($newValues)])),
            ],
        );
    }

    protected static function actorName(mixed $actor): ?string
    {
        if (! $actor) {
            return null;
        }

        foreach (['name', 'username', 'email', 'phone'] as $field) {
            $value = data_get($actor, $field);

            if (filled($value)) {
                return (string) $value;
            }
        }

        return class_basename($actor).' #'.$actor->getKey();
    }

    protected static function actorRole(mixed $actor): ?string
    {
        if ($actor instanceof SystemUser) {
            return collect($actor->roles)->filter()->implode(', ') ?: null;
        }

        if ($actor instanceof User) {
            if (method_exists($actor, 'effectiveRoleNames')) {
                return $actor->effectiveRoleNames()->implode(', ') ?: $actor->registration_type;
            }

            return $actor->getRoleNames()->implode(', ') ?: $actor->registration_type;
        }

        return null;
    }

    protected static function moduleName(?Model $auditable, array $metadata): string
    {
        if (filled($metadata['module'] ?? null)) {
            return (string) $metadata['module'];
        }

        if (! $auditable) {
            return 'System';
        }

        if ($auditable instanceof CustomFormEntry) {
            $auditable->loadMissing('customForm');

            $formName = $auditable->customForm?->display_name;

            if (filled($formName)) {
                return (string) $formName;
            }
        }

        return Str::headline(class_basename($auditable));
    }

    protected static function defaultDescription(string $action, ?Model $auditable, mixed $actor): string
    {
        $actorName = self::actorName($actor) ?: 'System';
        $module = self::moduleName($auditable, []);
        $target = $auditable ? (' #'.$auditable->getKey()) : '';

        return "{$actorName} {$action} {$module}{$target}";
    }

    public static function sanitize(array $values): ?array
    {
        if ($values === []) {
            return null;
        }

        $sensitive = ['password', 'remember_token', 'token', 'secret', 'api_key', 'access_key', 'private_key', 'integration_key', 'credential', 'authorization', 'cookie', 'otp', 'recovery_code', 'two_factor'];

        return collect($values)
            ->reject(function (mixed $value, mixed $key) use ($sensitive): bool {
                $key = Str::lower(Str::snake(str_replace(['-', '.'], '_', (string) $key)));

                return collect($sensitive)->contains(fn (string $needle): bool => Str::contains($key, $needle));
            })
            ->map(function (mixed $value): mixed {
                // Eloquent raw attributes contain JSON strings; sanitize their nested keys too.
                if (is_string($value) && in_array(substr(ltrim($value), 0, 1), ['{', '['], true)) {
                    $decoded = json_decode($value, true);
                    if (is_array($decoded)) {
                        $value = $decoded;
                    }
                }
                if (is_array($value)) {
                    return self::sanitize($value) ?? [];
                }

                if ($value instanceof \DateTimeInterface) {
                    return $value->format(DATE_ATOM);
                }

                return is_scalar($value) || $value === null ? $value : '[unsupported value]';
            })
            ->all() ?: null;
    }
}
