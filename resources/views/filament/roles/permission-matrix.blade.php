<div class="uhs-permission-panel">
    <div class="uhs-permission-intro">
        <h2>{{ __('system_users.role_menu.menu_permissions') }}</h2>
        <p>{{ __('system_users.role_menu.menu_permissions_help') }}</p>
    </div>

    <div class="uhs-permission-scroll" role="region" aria-label="{{ __('system_users.role_menu.menu_permissions') }}" tabindex="0">
        <table class="uhs-permission-matrix">
            <thead>
                <tr>
                    <th scope="col">{{ __('system_users.role_menu.menu_feature') }}</th>
                    @foreach (['view_any', 'create', 'update', 'delete'] as $action)
                        <th scope="col">{{ __('filament-shield.resource_permission_prefixes_labels.'.$action) }}</th>
                    @endforeach
                    <th scope="col">{{ __('system_users.role_menu.other_actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @php
                    $previousGroup = null;
                @endphp
                @foreach ($getChildSchema()->getComponents() as $section)
                    @if ($section->isVisible())
                        @php
                            $components = $section->getChildSchema()->getComponents();
                            $permissionField = collect($components)->first();
                            $resource = $permissionField->getName();
                            $group = $resource::getNavigationGroup();
                            if ($resource === \Chanthoeun\FilamentCustomForms\Filament\Resources\CustomFormEntries\CustomFormEntryResource::class && blank($group)) {
                                $group = __('navigation.groups.form_entry');
                            }
                            if ($group instanceof \UnitEnum) {
                                $group = method_exists($group, 'getLabel') ? $group->getLabel() : $group->name;
                            }
                            $group = filled($group) ? (string) $group : __('system_users.role_menu.other_menus');
                        @endphp
                        @if ($group !== $previousGroup)
                            <tr class="uhs-permission-group"><th colspan="6" scope="rowgroup">{{ $group }}</th></tr>
                            @php
                                $previousGroup = $group;
                            @endphp
                        @endif

                        {{ $permissionField }}

                        @if (count($components) > 1)
                            <tr class="uhs-permission-settings">
                                <td colspan="6">
                                    <div class="uhs-permission-settings-content">
                                        @foreach (array_slice($components, 1) as $component)
                                            @if ($component->isVisible())
                                                {{ $component }}
                                            @endif
                                        @endforeach
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @endif
                @endforeach
            </tbody>
        </table>
    </div>
</div>
