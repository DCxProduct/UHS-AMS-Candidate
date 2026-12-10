<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $setting->title }} — UHS</title>
    <style>
        @font-face{font-family:Khmer;src:url('{{ asset('KhmerOS_siemreap.ttf') }}') format('truetype');font-display:swap}
        *{box-sizing:border-box}body{margin:0;min-height:100vh;background:#f5f7fc;color:#172033;font-family:Khmer,system-ui,sans-serif;line-height:1.9}body:before,body:after{content:'';position:fixed;width:420px;height:420px;border-radius:50%;filter:blur(85px);z-index:-1;pointer-events:none}body:before{background:#c7d2fe;top:-180px;left:-120px}body:after{background:#bae6fd;bottom:-150px;right:-120px}header{max-width:1040px;margin:auto;display:flex;align-items:center;justify-content:space-between;padding:25px;gap:20px}header img{width:50px;vertical-align:middle;margin-right:12px}button{cursor:pointer;font:inherit;border:1px solid #dce3ef;border-radius:12px;padding:8px 14px;background:#fff;color:#2446b7}main{min-height:75vh;display:grid;place-items:center;padding:25px}.card{width:100%;max-width:710px;text-align:center;border:1px solid #fff;background:#ffffffdd;border-radius:28px;padding:44px;box-shadow:0 20px 70px #1825440c}.badge{display:inline-block;background:#fff5dd;color:#9b6713;border:1px solid #f3deaa;border-radius:30px;padding:5px 16px;font-size:14px}.clock{margin:25px auto;width:90px;height:90px;border-radius:24px;display:grid;place-items:center;background:linear-gradient(135deg,#4f46e5,#0ea5e9);font:44px system-ui;color:#fff;box-shadow:0 12px 30px #6366f13a}h1{font-size:clamp(21px,4vw,30px);line-height:1.9;margin:22px 0 14px}p{color:#64748b;white-space:pre-line}.wave{height:6px;background:#e0e7ff;border-radius:20px;overflow:hidden;margin:30px 0}.wave:after{content:'';display:block;width:40%;height:100%;background:linear-gradient(90deg,#6366f1,#38bdf8);animation:wave 3s infinite alternate;border-radius:20px}@keyframes wave{to{transform:translateX(160%)}}.countdown{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin:20px 0}.unit{background:#f1f5f9;border:1px solid #e2e8f0;border-radius:17px;padding:12px 6px}.unit strong{display:block;font:700 clamp(24px,5vw,38px)/1.5 system-ui,sans-serif;font-variant-numeric:tabular-nums}.unit span{font-size:13px;color:#64748b}.unit:last-child strong{color:#0284c7}.schedule{border-top:1px solid #e2e8f0;margin-top:26px;padding-top:20px;color:#64748b;font-size:14px}.preview{background:#fff1ce;color:#775214;padding:9px;text-align:center}iframe{display:block;width:100%;border:0;background:#fff}footer{text-align:center;color:#64748b;font-size:13px;padding:15px 25px}html.dark body{background:#0f172a;color:#f1f5f9}html.dark .card{background:#172033ee;border-color:#334155}html.dark .unit{background:#1e293b;border-color:#334155}html.dark button{background:#1e293b;border-color:#334155;color:#93c5fd}html.dark p,html.dark .unit span,html.dark .schedule{color:#cbd5e1}html.dark body:before,html.dark body:after{opacity:.12}@media(max-width:550px){.card{padding:26px 20px}.countdown{gap:7px}header{font-size:13px;padding:18px}header img{width:36px}}@media(prefers-reduced-motion:reduce){.wave:after{animation:none}}
        body.maintenance-custom-page{height:100vh;height:100dvh;min-height:0;overflow:hidden;display:flex;flex-direction:column;background:#fff}
        body.maintenance-custom-page:before,body.maintenance-custom-page:after{display:none}
        .maintenance-custom-page>.preview{flex:none}
        .maintenance-custom-page>iframe{flex:1 1 0;min-height:0;height:0}
        .custom-toolbar{flex:none;display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:20px;padding:12px 20px;border-bottom:1px solid #e2e8f0;background:#fff}
        .custom-toolbar .countdown{width:min(320px,100%);gap:8px;margin:0}
        .custom-toolbar .unit{display:flex;flex-direction:column;align-items:center;justify-content:center;min-width:0;min-height:64px;padding:8px 10px;border-radius:12px;text-align:center;background:#f1f5f9}
        .custom-toolbar .unit strong{font-size:24px;line-height:1.15;letter-spacing:.02em}
        .custom-toolbar .unit span{display:block;margin-top:5px;font-size:12px;line-height:1.5}
        @media(max-width:550px){.custom-toolbar{gap:10px;padding:10px 12px}.custom-toolbar .countdown{width:min(288px,100%);gap:6px}.custom-toolbar .unit{min-height:58px;padding:6px}.custom-toolbar .unit strong{font-size:22px}.custom-toolbar .unit span{font-size:11px}}
    </style>
</head>
<body @class(['maintenance-custom-page' => filled($setting->html_code)])>
@if ($preview)<div class="preview">{{ __('candidate_maintenance.preview_notice') }}</div>@endif
@if (filled($setting->html_code))
    @if ($setting->reopens_at)
        <div class="custom-toolbar" role="region" aria-label="{{ __('candidate_maintenance.reopens_at') }}">
            @include('candidate-maintenance.timer')
        </div>
    @endif
    <iframe id="custom-page" title="{{ $setting->title }}" sandbox="allow-scripts" referrerpolicy="no-referrer"
        @isset($inlineHtml)
            srcdoc="{{ $inlineHtml }}"
        @else
            src="{{ route($preview ? 'candidate-maintenance.preview-html' : 'candidate-maintenance.html') }}"
        @endisset
    ></iframe>
@else
    <header><span><img src="{{ asset('images/UHS_logo.png') }}" alt="UHS">University of Health Sciences</span><button type="button" id="theme" aria-label="Light / Dark">◐</button></header>
    <main><section class="card">
        <span class="badge">● {{ __('candidate_maintenance.waiting') }}</span>
        <div class="clock" aria-hidden="true">◷</div>
        <h1>{{ $setting->title }}</h1>
        <p>{{ $setting->message }}</p>
        <div class="wave" aria-hidden="true"></div>
        @include('candidate-maintenance.timer')
        @if ($setting->reopens_at)
            <div class="schedule">
                {{ __('candidate_maintenance.reopen_label') }}: {{ $setting->reopens_at->timezone('Asia/Phnom_Penh')->format('d-m-Y H:i') }} (UTC+7)
            </div>
        @endif
    </section></main>
    <footer>{{ __('candidate_maintenance.thanks') }}</footer>
@endif
<script>
(() => {
    const initialSeconds = {{ $setting->reopens_at ? max(0, (int) ceil(now()->diffInSeconds($setting->reopens_at, false))) : 'null' }};
    const started = performance.now();
    const preview = @json($preview);
    let checking = false;
    async function checkStatus() {
        if (preview || checking) return;
        checking = true;
        try {
            const response = await fetch(@json(route('candidate-maintenance.status')), {cache: 'no-store', credentials: 'same-origin'});
            if (response.ok && !(await response.json()).active) window.location.replace(@json(url('/login')));
        } catch (_) {} finally { checking = false; }
    }
    function tick() {
        if (initialSeconds === null) return;
        const remaining = Math.max(0, initialSeconds - Math.floor((performance.now() - started) / 1000));
        const values = [Math.floor(remaining/86400), Math.floor(remaining%86400/3600), Math.floor(remaining%3600/60), remaining%60];
        document.querySelectorAll('[data-countdown]').forEach((el, i) => { el.textContent = String(values[i]).padStart(2, '0'); });
        if (remaining === 0) checkStatus();
    }
    document.getElementById('theme')?.addEventListener('click', () => document.documentElement.classList.toggle('dark'));
    window.addEventListener('message', event => {
        if (event.source === document.getElementById('custom-page')?.contentWindow && event.data === 'candidate-maintenance:refresh') checkStatus();
    });
    tick(); setInterval(tick, 1000); if (!preview) setInterval(checkStatus, 15000);
})();
</script>
</body>
</html>
