<div class="space-y-6">
    <dl class="grid gap-4 sm:grid-cols-2">
        @foreach ([
            __('audit_logs.fields.actor') => $record->actor_name ?: __('audit_logs.values.system'),
            __('audit_logs.fields.role') => $record->actor_role ?: '—',
            __('audit_logs.fields.module') => $record->module,
            __('audit_logs.fields.created_at') => \App\Support\LocalizedDate::auditDateTime($record->created_at),
        ] as $label => $value)
            <div>
                <dt class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                <dd class="mt-1 break-words font-medium">{{ $value }}</dd>
            </div>
        @endforeach
    </dl>
    <p class="break-words">{{ $record->description }}</p>
    @foreach (['old_values' => 'before', 'new_values' => 'after', 'metadata' => 'context'] as $attribute => $label)
        @if (filled($record->{$attribute}))
            <x-filament::section :heading="__('audit_logs.fields.'.$label)">
                <pre class="overflow-x-auto whitespace-pre-wrap break-words text-sm">{{ json_encode($record->{$attribute}, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
            </x-filament::section>
        @endif
    @endforeach
</div>
