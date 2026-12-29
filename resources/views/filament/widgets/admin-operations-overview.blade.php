<x-filament-widgets::widget>
    <div class="uhs-operations">
        <div class="uhs-operations__heading">
            <h2>{{ __('dashboard.operations.overview') }}</h2>
            <span>{{ now()->format('d-M-Y') }}</span>
        </div>

        <div class="uhs-operations__cards">
            @foreach ($cards as $card)
                <a class="uhs-operations__card" href="{{ $card['url'] }}">
                    <span>{{ $card['label'] }}</span>
                    <strong>{{ number_format($card['count']) }}</strong>
                    <span class="uhs-operations__muted">{{ __('dashboard.operations.view_records') }} →</span>
                </a>
            @endforeach
        </div>

        <section class="uhs-operations__section">
            <div class="uhs-operations__section-heading">
                <h3>{{ __('dashboard.operations.pending_work') }}</h3>
                <span class="uhs-operations__muted">{{ __('dashboard.operations.pending_work_hint') }}</span>
            </div>
            <div class="uhs-operations__scroll">
                <table>
                    <thead><tr>
                        <th>{{ __('dashboard.form_name') }}</th>
                        <th>{{ __('dashboard.operations.pending_count') }}</th>
                        <th>{{ __('dashboard.updated_at') }}</th>
                        <th>{{ __('dashboard.operations.action') }}</th>
                    </tr></thead>
                    <tbody>
                        @forelse ($reviews as $review)
                            <tr>
                                <td>{{ $review['name'] }}</td>
                                <td><span class="uhs-operations__badge">{{ number_format($review['count']) }}</span></td>
                                <td>{{ \App\Support\LocalizedDate::auditDateTime($review['updated_at'], 'd-M-Y g:i A') }}</td>
                                <td><a class="uhs-operations__link" href="{{ $review['url'] }}">{{ __('dashboard.operations.review') }} →</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="uhs-operations__empty">{{ __('dashboard.operations.no_pending_work') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="uhs-operations__section">
            <div class="uhs-operations__section-heading">
                <h3>{{ __('dashboard.operations.integrations') }}</h3>
                <span class="uhs-operations__muted">{{ __('dashboard.operations.integrations_hint') }}</span>
            </div>
            <div class="uhs-operations__scroll">
                <table>
                    <thead><tr>
                        <th>{{ __('dashboard.operations.system') }}</th>
                        <th>{{ __('dashboard.operations.last_successful_sync') }}</th>
                        <th>{{ __('dashboard.operations.last_saved_result') }}</th>
                    </tr></thead>
                    <tbody>
                        @forelse ($integrations as $integration)
                            @php($status = in_array($integration['status'], ['synced', 'pending', 'failed', 'no_history'], true) ? $integration['status'] : 'unknown')
                            <tr>
                                <td>{{ $integration['name'] }}</td>
                                <td>{{ $integration['synced_at'] ? \App\Support\LocalizedDate::auditDateTime($integration['synced_at'], 'd-M-Y g:i A') : '—' }}</td>
                                <td><span class="uhs-operations__badge uhs-operations__badge--{{ $status }}">{{ __('dashboard.operations.sync_status.'.$status) }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="uhs-operations__empty">{{ __('dashboard.operations.no_integration_history') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @if ($audit)
            <div class="uhs-operations__summaries">
                <section class="uhs-operations__section">
                    <div class="uhs-operations__section-heading"><h3>{{ __('audit_logs.navigation_label') }}</h3></div>
                    <dl>
                        <div><dt>{{ __('dashboard.operations.activities_today') }}</dt><dd>{{ number_format($audit['today']) }}</dd></div>
                        <div><dt>{{ __('dashboard.operations.latest_activity') }}</dt><dd>{{ $audit['latest'] ? \App\Support\LocalizedDate::auditDateTime($audit['latest'], 'd-M-Y g:i A') : '—' }}</dd></div>
                    </dl>
                    <a class="uhs-operations__link uhs-operations__footer-link" href="{{ $audit['url'] }}">{{ __('dashboard.operations.open_audit') }} →</a>
                </section>
                <section class="uhs-operations__section">
                    <div class="uhs-operations__section-heading"><h3>{{ __('audit_logs.backup_history.heading') }}</h3></div>
                    <dl>
                        <div><dt>{{ __('dashboard.operations.last_backup') }}</dt><dd>{{ $backup ? \App\Support\LocalizedDate::auditDateTime($backup->created_at, 'd-M-Y g:i A') : '—' }}</dd></div>
                        <div><dt>{{ __('dashboard.operations.backup_records') }}</dt><dd>{{ $backup ? number_format($backup->record_count) : '—' }}</dd></div>
                        <div><dt>{{ __('dashboard.operations.last_restore') }}</dt><dd>{{ $restore ? \App\Support\LocalizedDate::auditDateTime($restore->created_at, 'd-M-Y g:i A') : '—' }}</dd></div>
                        @if ($restore)
                            <div><dt>{{ __('dashboard.status') }}</dt><dd>{{ in_array($restore->status, ['completed', 'failed'], true) ? __('audit_logs.backup_history.'.$restore->status) : '—' }}</dd></div>
                        @endif
                    </dl>
                    <a class="uhs-operations__link uhs-operations__footer-link" href="{{ $audit['url'] }}">{{ __('dashboard.operations.open_backups') }} →</a>
                </section>
            </div>
        @endif
    </div>
</x-filament-widgets::widget>
