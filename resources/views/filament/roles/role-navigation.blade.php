@php
    use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
    $roles = RoleResource::roleNavigationItems();
    $current = $getRecord();
@endphp

<aside class="uhs-role-navigation" x-data="{ roleSearch: '', showAllRoles: false }" x-id="['role-list']" aria-label="{{ __('system_users.role_menu.roles') }}">
    <div class="uhs-role-navigation-heading">
        <h2>{{ __('system_users.role_menu.roles') }}</h2>
        <span>{{ \App\Support\LocalizedNumber::digits($roles->count()) }}</span>
    </div>

    <label class="uhs-role-search">
        <span class="sr-only">{{ __('system_users.role_menu.search_roles') }}</span>
        <input type="search" x-model="roleSearch" placeholder="{{ __('system_users.role_menu.search_roles') }}" />
    </label>

    <nav class="uhs-role-list" :class="{ 'is-expanded': showAllRoles }" :id="$id('role-list')">
        @if (! $current && RoleResource::canCreate())
            <div class="uhs-role-link is-current" aria-current="page">
                <strong>{{ __('system_users.role_menu.new_role') }}</strong>
            </div>
        @endif

        @foreach ($roles as $role)
            @php
                $url = RoleResource::roleNavigationUrl($role);
                $isCurrent = $current?->is($role) ?? false;
            @endphp
            <div x-show="!roleSearch || $el.textContent.toLocaleLowerCase().includes(roleSearch.toLocaleLowerCase())">
                <{{ $url ? 'a' : 'div' }}
                    @if ($url) href="{{ $url }}" @endif
                    @class(['uhs-role-link', 'is-current' => $isCurrent])
                    @if ($isCurrent) aria-current="page" @endif
                >
                    <strong>{{ $role->localized_name }}</strong>
                    <span class="uhs-role-key">{{ $role->name }}</span>
                    <span class="uhs-role-permission-count">{{ __('system_users.role_menu.permissions_count', ['count' => \App\Support\LocalizedNumber::digits($role->manageable_permissions_count)]) }}</span>
                </{{ $url ? 'a' : 'div' }}>
            </div>
        @endforeach
    </nav>

    <button type="button" class="uhs-role-all-link" x-on:click="showAllRoles = !showAllRoles" :aria-expanded="showAllRoles" :aria-controls="$id('role-list')">
        <span x-show="!showAllRoles">{{ __('system_users.role_menu.all_roles') }}</span>
        <span x-cloak x-show="showAllRoles">{{ __('system_users.role_menu.show_fewer_roles') }}</span>
    </button>
    @if ($current && RoleResource::canCreate())
        <a class="uhs-role-all-link" href="{{ RoleResource::getUrl('create') }}">+ {{ __('system_users.role_menu.new_role') }}</a>
    @endif
</aside>
