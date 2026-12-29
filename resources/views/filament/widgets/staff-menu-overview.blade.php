<section class="uhs-operations uhs-staff-overview">
    <div class="uhs-operations__section">
        <div class="uhs-operations__section-heading uhs-staff-overview__heading">
            <div>
                <span class="uhs-operations__muted">{{ $eyebrow }}</span>
                <h2>{{ $title }}</h2>
                <p class="uhs-operations__muted">{{ $description }}</p>
            </div>
            <div class="uhs-staff-overview__highlights">
                @foreach ($highlights as $highlight)
                    <div>
                        <span class="uhs-operations__muted">{{ $highlight['label'] }}</span>
                        <strong>{{ $highlight['value'] }}</strong>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="uhs-operations__scroll">
            <table>
                <thead><tr>
                    <th scope="col">{{ __('dashboard.quick_access') }}</th>
                    <th scope="col">{{ __('dashboard.total_records') }}</th>
                    <th scope="col">{{ __('dashboard.operations.action') }}</th>
                </tr></thead>
                <tbody>
                    @forelse ($items as $item)
                        <tr>
                            <td>
                                <div class="uhs-staff-overview__module">
                                    <x-filament::icon :icon="$item['icon']" class="uhs-staff-overview__icon" />
                                    <div>
                                        <a class="uhs-operations__link" href="{{ $item['url'] }}">{{ $item['label'] }}</a>
                                        <p class="uhs-operations__muted">{{ $item['description'] }}</p>
                                    </div>
                                </div>
                            </td>
                            <td><span class="uhs-staff-overview__count">{{ $item['display_count'] }}</span></td>
                            <td><a class="uhs-operations__link" href="{{ $item['url'] }}">{{ $item['action_label'] }} →</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="uhs-operations__empty">{{ __('dashboard.no_tracking_description') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</section>
