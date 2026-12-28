<?php

namespace App\Support;

use Filament\Actions\Action;
use Filament\Actions\Enums\ActionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Request-local fallback for business actions that bypass Eloquent events. */
class AuditActionRecorder
{
    public function calling(Action $action): void
    {
        $component = $action->getLivewire();
        $name = $action->getName();
        if (! $component || ! auth()->check()
            || request()->attributes->get('audit.exclude_auth', false)
            || Str::contains(strtolower($component::class), ['\\auth\\'])
            || in_array(strtolower($name), ['login', 'logout', 'authenticate'], true)
            || in_array($name, ['view', 'preview', 'audit_details', 'cancel', 'addStage', 'applyStageTypeReviewSettings'], true)
            || Str::startsWith($name, ['select_all', 'deselect_all', 'reset_all'])) {
            return;
        }

        $resource = method_exists($component, 'getResource') ? $component::getResource() : null;
        $record = $action->getRecord();
        $arguments = $action->getArguments();
        $selected = $arguments['selectedRecordKeys'] ?? ($component->selectedTableRecords ?? []);
        $metadata = [
            'module' => Str::headline($resource ? class_basename($resource::getModel()) : class_basename($component)),
            'action_name' => $name,
            'action_target_type' => $record instanceof Model ? $record::class : null,
            'action_target_id' => $record instanceof Model ? $record->getKey() : null,
            'component' => $component::class,
            'component_id' => $component->getId(),
            'selected_ids' => $selected,
            'all_filtered_selected' => $arguments['isTrackingDeselectedRecords'] ?? ($component->isTrackingDeselectedTableRecords ?? false),
            'deselected_ids' => $arguments['deselectedRecordKeys'] ?? ($component->deselectedTableRecords ?? []),
            'filters' => $component->tableFilters ?? [],
            'search' => $component->tableSearch ?? null,
        ];
        request()->attributes->set('audit.action.'.spl_object_id($action), [
            'explicit_count' => AuditLogger::explicitCount(),
            'log_count' => (int) request()->attributes->get('audit.log_count', 0),
            'record' => $record instanceof Model ? $record : null,
            'metadata' => $metadata,
        ]);
        request()->attributes->set('audit.context', $metadata);
    }

    public function called(Action $action): void
    {
        $context = request()->attributes->get('audit.action.'.spl_object_id($action));
        request()->attributes->remove('audit.action.'.spl_object_id($action));
        request()->attributes->remove('audit.context');
        if (! $context || $action->getStatus() === ActionStatus::Failure) {
            return;
        }

        // Explicit domain logs carry richer outcomes. Keep them instead of a duplicate.
        if (AuditLogger::explicitCount() !== $context['explicit_count']) {
            return;
        }
        $name = $action->getName();
        if (in_array($name, ['create', 'edit', 'delete', 'deleteAny', 'restore', 'forceDelete'], true)
            && (int) request()->attributes->get('audit.log_count', 0) > $context['log_count']) {
            return; // Record observers capture these, including changes from CRUD pages.
        }

        $pending = request()->attributes->get('audit.pending_actions', []);
        $pending[] = $context;
        request()->attributes->set('audit.pending_actions', $pending);
    }

    public function flush(array $downloads = []): void
    {
        $pending = request()->attributes->get('audit.pending_actions', []);
        request()->attributes->remove('audit.pending_actions');
        foreach ($pending as $context) {
            $name = $context['metadata']['action_name'];
            $action = match (true) {
                isset($downloads[$context['metadata']['component_id']]) => 'downloaded',
                Str::contains($name, 'import') && (int) request()->attributes->get('audit.log_count', 0) > $context['log_count'] => 'imported',
                default => 'executed',
            };
            AuditLogger::log(
                action: $action,
                auditable: $context['record'],
                description: 'Executed '.Str::headline($name),
                metadata: $context['metadata'],
            );
        }
    }
}
