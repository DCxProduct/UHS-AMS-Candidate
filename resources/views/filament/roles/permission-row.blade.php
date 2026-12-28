@php
    $options = $getOptions();
    $coreActions = ['ViewAny', 'Create', 'Update', 'Delete'];
    $moduleLabel = $field->getContainer()->getParentComponent()->getHeading();
    $otherOptions = collect($options)->reject(fn ($label, $permission) => in_array(\Illuminate\Support\Str::before($permission, ':'), $coreActions, true));
@endphp

<tr class="uhs-permission-row" wire:key="permission-row-{{ $getStatePath() }}">
    <th scope="row">
        {{ $moduleLabel }}
        @if ($isBulkToggleable() && ! $isDisabled() && count($options) > 0)
            <div class="uhs-permission-row-actions">
                {{ $getAction(count(array_intersect(array_keys($options), $getState() ?? [])) === count($options) ? 'deselectAll' : 'selectAll') }}
            </div>
        @endif
        @if ($errors->has($getStatePath()))
            <p class="uhs-permission-error" role="alert">{{ $errors->first($getStatePath()) }}</p>
        @endif
    </th>
    @foreach ($coreActions as $action)
        @php($permission = collect(array_keys($options))->first(fn ($permission) => \Illuminate\Support\Str::before($permission, ':') === $action))
        <td class="uhs-permission-cell">
            @if ($permission !== null)
                @include('filament.roles.permission-checkbox', ['label' => $options[$permission], 'showLabel' => false])
            @else
                <span class="uhs-permission-unavailable" aria-label="{{ __('system_users.role_menu.not_available') }}">—</span>
            @endif
        </td>
    @endforeach
    <td>
        <div class="uhs-permission-other-actions">
            @forelse ($otherOptions as $permission => $label)
                @include('filament.roles.permission-checkbox', ['showLabel' => true])
            @empty
                <span class="uhs-permission-unavailable">—</span>
            @endforelse
        </div>
    </td>
</tr>
