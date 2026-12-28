<label @class(['uhs-permission-option', 'uhs-permission-option-card' => $showLabel]) title="{{ $label }}">
    <input
        type="checkbox"
        {{ $getExtraInputAttributeBag()->merge([
            'disabled' => $isDisabled() || $isOptionDisabled($permission, $label),
            'value' => $permission,
            'aria-label' => $moduleLabel.': '.$label,
            'wire:loading.attr' => 'disabled',
            $applyStateBindingModifiers('wire:model') => $getStatePath(),
        ], escape: false)->class(['fi-checkbox-input', 'fi-valid' => ! $errors->has($getStatePath()), 'fi-invalid' => $errors->has($getStatePath())]) }}
    />
    @if ($showLabel)
        <span>{{ $label }}</span>
    @else
        <span class="sr-only">{{ $label }}</span>
    @endif
</label>
