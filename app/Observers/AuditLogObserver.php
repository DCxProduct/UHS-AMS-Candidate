<?php

namespace App\Observers;

use App\Support\AuditLogger;
use App\Support\AuditRelationshipChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AuditLogObserver
{
    public function saving(Model $model): void
    {
        AuditRelationshipChanges::capture($model);
    }

    public function created(Model $model): void
    {
        AuditLogger::logModelEvent('created', $model, [], $model->getAttributes());
    }

    public function updated(Model $model): void
    {
        $changes = collect($model->getChanges())
            ->except(['updated_at', 'last_login_at', 'remember_token'])
            ->all();

        if ($changes === []) {
            return;
        }

        $oldValues = [];

        foreach (array_keys($changes) as $key) {
            // Read raw values so auditing never decrypts an unavailable/rotated secret.
            $oldValues[$key] = $model->getRawOriginal($key);
        }

        AuditLogger::logModelEvent('updated', $model, $oldValues, $changes);
    }

    public function deleted(Model $model): void
    {
        if (in_array(SoftDeletes::class, class_uses_recursive($model), true) && method_exists($model, 'isForceDeleting') && $model->isForceDeleting()) {
            return;
        }

        AuditLogger::logModelEvent('deleted', $model, $model->getAttributes(), []);
    }

    public function forceDeleted(Model $model): void
    {
        AuditLogger::logModelEvent('deleted', $model, $model->getAttributes(), []);
    }

    public function restored(Model $model): void
    {
        AuditLogger::logModelEvent('restored', $model, [], $model->getAttributes());
    }
}
