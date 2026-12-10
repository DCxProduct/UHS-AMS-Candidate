@if ($setting->reopens_at)
    <div class="countdown" role="timer" aria-label="{{ __('candidate_maintenance.reopens_at') }}">
        @foreach (['days', 'hours', 'minutes', 'seconds'] as $unit)
            <div class="unit"><strong data-countdown>00</strong><span>{{ __('candidate_maintenance.'.$unit) }}</span></div>
        @endforeach
    </div>
@else
    <p>{{ __('candidate_maintenance.manual') }}</p>
@endif
