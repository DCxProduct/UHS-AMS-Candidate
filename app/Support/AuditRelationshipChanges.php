<?php

namespace App\Support;

use App\Models\ClosingDate;
use App\Models\Major;
use App\Models\User;
use App\Models\WorkflowNotification;
use Illuminate\Database\Eloquent\Model;

/** Relationship fields are synchronized after the normal model save event. */
class AuditRelationshipChanges
{
    public static function capture(Model $model): void
    {
        if ((! auth()->check() && ! request()->attributes->get('audit.integration'))
            || request()->attributes->get('audit.exclude_auth', false)) {
            return;
        }
        $relations = match (true) {
            $model instanceof User => ['roles', 'permissions'],
            $model instanceof WorkflowNotification => ['forms'],
            $model instanceof Major => ['degreeLevels'],
            $model instanceof ClosingDate => ['majors'],
            default => [],
        };
        if ($relations === []) {
            return;
        }
        $pending = request()->attributes->get('audit.relationships', []);
        $key = $model::class.':'.($model->getKey() ?? spl_object_id($model));
        if (! isset($pending[$key])) {
            $pending[$key] = ['model' => $model, 'before' => self::values($model, $relations), 'relations' => $relations];
            request()->attributes->set('audit.relationships', $pending);
        }
    }

    public static function flush(): void
    {
        $pending = request()->attributes->get('audit.relationships', []);
        request()->attributes->remove('audit.relationships');
        foreach ($pending as $context) {
            $model = $context['model'];
            // A failed or rolled-back save must not produce a relationship change.
            if (! $model->exists || ! $model->newQuery()->whereKey($model->getKey())->exists()) {
                continue;
            }
            $after = self::values($model, $context['relations']);
            if ($context['before'] !== $after) {
                AuditLogger::log('relationships_updated', $model, $context['before'], $after);
            }
        }
    }

    private static function values(Model $model, array $relations): array
    {
        $values = [];
        foreach ($relations as $name) {
            $values[$name] = $model->exists ? $model->{$name}()->allRelatedIds()->sort()->values()->all() : [];
        }

        return $values;
    }
}
