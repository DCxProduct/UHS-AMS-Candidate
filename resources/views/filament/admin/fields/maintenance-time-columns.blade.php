@php
    $digits = app()->getLocale() === 'km' ? ['0' => '០', '1' => '១', '2' => '២', '3' => '៣', '4' => '៤', '5' => '៥', '6' => '៦', '7' => '៧', '8' => '៨', '9' => '៩'] : [];
    $number = fn (int $value): string => strtr(str_pad((string) $value, 2, '0', STR_PAD_LEFT), $digits);
@endphp
<div class="uhs-maintenance-time"
    x-data="{
        observer: null,
        init() {
            this.$nextTick(() => {
                const panel = this.$el.closest('.fi-fo-date-time-picker-panel');
                if (!panel) return;
                let wasOpen = false;
                this.observer = new MutationObserver(() => {
                    const open = panel.style.display === 'block';
                    if (open && !wasOpen) this.$nextTick(() => this.scrollSelected());
                    wasOpen = open;
                });
                this.observer.observe(panel, {attributes: true, attributeFilter: ['style']});
            });
        },
        scrollSelected() {
            this.$el.querySelectorAll('[role=listbox]').forEach(list => {
                const selected = list.querySelector('[aria-selected=true]');
                if (selected) list.scrollTop = selected.offsetTop - (list.clientHeight - selected.offsetHeight) / 2;
            });
        },
        destroy() { this.observer?.disconnect(); }
    }"
>
    <style>
        .uhs-maintenance-time{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;border-top:1px solid #e5e7eb;margin-top:12px;padding-top:12px}
        .uhs-maintenance-time .uhs-time-label{text-align:center;color:#6b7280;font-size:12px;font-weight:600;margin-bottom:5px;white-space:nowrap}
        .uhs-maintenance-time .uhs-time-list{position:relative;max-height:144px;overflow-y:auto;overscroll-behavior:contain;border:1px solid #e5e7eb;border-radius:9px;padding:3px;scrollbar-width:thin}
        .uhs-maintenance-time button{display:block;width:100%;border:0;border-radius:6px;padding:5px 4px;background:transparent;color:#111827;font:inherit;font-size:14px;line-height:24px;text-align:center;cursor:pointer}
        .uhs-maintenance-time button:hover{background:#eff6ff}
        .uhs-maintenance-time button[aria-selected=true]{background:#2563eb;color:#fff;font-weight:600}
        .uhs-maintenance-time button:focus-visible{outline:2px solid #2563eb;outline-offset:-2px}
        .dark .uhs-maintenance-time,.dark .uhs-maintenance-time .uhs-time-list{border-color:#374151}
        .dark .uhs-maintenance-time .uhs-time-label{color:#9ca3af}
        .dark .uhs-maintenance-time button{color:#f9fafb}
        .dark .uhs-maintenance-time button:hover{background:#1e3a5f}
        .dark .uhs-maintenance-time button[aria-selected=true]{background:#2563eb;color:#fff}
        @media(min-width:640px){
            .uhs-maintenance-date-time-panel{width:min(600px,calc(100vw - 32px));grid-template-columns:minmax(224px,1fr) minmax(240px,1.05fr);grid-template-rows:auto auto 1fr;column-gap:20px;row-gap:12px}
            .uhs-maintenance-date-time-panel[style*="display: block"]{display:grid!important}
            .uhs-maintenance-date-time-panel>.fi-fo-date-time-picker-panel-header{grid-column:1;grid-row:1;margin:0!important}
            .uhs-maintenance-date-time-panel>.fi-fo-date-time-picker-calendar-header{grid-column:1;grid-row:2;margin:0!important}
            .uhs-maintenance-date-time-panel>.fi-fo-date-time-picker-calendar{grid-column:1;grid-row:3;margin:0!important;align-self:start}
            .uhs-maintenance-date-time-panel>.uhs-maintenance-time{grid-column:2;grid-row:1 / span 3;align-content:start;margin:0!important;border-top:0;border-left:1px solid #e5e7eb;padding:0 0 0 16px}
            .uhs-maintenance-date-time-panel .uhs-time-list{max-height:224px}
            .uhs-maintenance-date-time-panel .uhs-maintenance-time>div:not(:last-child) .uhs-time-list{height:224px}
            .dark .uhs-maintenance-date-time-panel>.uhs-maintenance-time{border-left-color:#374151}
        }
        @media(max-width:639px){.uhs-maintenance-date-time-panel{max-width:calc(100vw - 24px)}}
    </style>
    <div>
        <div class="uhs-time-label">{{ __('candidate_maintenance.hours') }}</div>
        <div class="uhs-time-list" role="listbox" aria-label="{{ __('candidate_maintenance.hours') }}"
            x-on:keydown.arrow-down.prevent="$event.target.nextElementSibling?.focus()"
            x-on:keydown.arrow-up.prevent="$event.target.previousElementSibling?.focus()">
            @foreach (range(1, 12) as $value)
                <button type="button" role="option" x-bind:aria-selected="(Number(hour) % 12 || 12) === {{ $value }}"
                    x-on:click="hour = ({{ $value }} % 12) + (Number(hour) >= 12 ? 12 : 0)">{{ $number($value) }}</button>
            @endforeach
        </div>
    </div>
    <div>
        <div class="uhs-time-label">{{ __('candidate_maintenance.minutes') }}</div>
        <div class="uhs-time-list" role="listbox" aria-label="{{ __('candidate_maintenance.minutes') }}"
            x-on:keydown.arrow-down.prevent="$event.target.nextElementSibling?.focus()"
            x-on:keydown.arrow-up.prevent="$event.target.previousElementSibling?.focus()">
            @foreach (range(0, 59) as $value)
                <button type="button" role="option" x-bind:aria-selected="Number(minute) === {{ $value }}"
                    x-on:click="minute = {{ $value }}">{{ $number($value) }}</button>
            @endforeach
        </div>
    </div>
    <div>
        <div class="uhs-time-label">{{ __('candidate_maintenance.period') }}</div>
        <div class="uhs-time-list" role="listbox" aria-label="{{ __('candidate_maintenance.period') }}"
            x-on:keydown.arrow-down.prevent="$event.target.nextElementSibling?.focus()"
            x-on:keydown.arrow-up.prevent="$event.target.previousElementSibling?.focus()">
            <button type="button" role="option" x-bind:aria-selected="Number(hour) < 12"
                x-on:click="hour = Number(hour) % 12">{{ __('candidate_maintenance.am') }}</button>
            <button type="button" role="option" x-bind:aria-selected="Number(hour) >= 12"
                x-on:click="hour = (Number(hour) % 12) + 12">{{ __('candidate_maintenance.pm') }}</button>
        </div>
    </div>
</div>
