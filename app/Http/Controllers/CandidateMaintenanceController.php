<?php

namespace App\Http\Controllers;

use App\Models\CandidateMaintenanceSetting;
use Illuminate\Support\Facades\Gate;

class CandidateMaintenanceController extends Controller
{
    private const HTML_CONTENT_POLICY = "default-src 'none'; script-src 'unsafe-inline' https:; style-src 'unsafe-inline' https:; img-src https: data:; font-src https: data:; connect-src 'none'; frame-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'";

    public static function headers(CandidateMaintenanceSetting $setting): array
    {
        return ['Cache-Control' => 'no-store, no-cache, must-revalidate, private', 'Retry-After' => (string) $setting->retryAfter()];
    }

    public static function page(CandidateMaintenanceSetting $setting, bool $preview = false)
    {
        return response()->view('candidate-maintenance.page', compact('setting', 'preview'), $preview ? 200 : 503, static::headers($setting));
    }

    public static function draftPage(CandidateMaintenanceSetting $setting): string
    {
        $inlineHtml = null;
        if (filled($setting->html_code)) {
            $content = static::htmlContent($setting);
            $policy = '<meta http-equiv="Content-Security-Policy" content="'.e(static::HTML_CONTENT_POLICY).'">';
            $inlineHtml = preg_match('/<head\b[^>]*>/i', $content)
                ? preg_replace_callback('/<head\b[^>]*>/i', fn (array $match): string => $match[0].$policy, $content, 1)
                : '<!doctype html><html><head>'.$policy.'</head><body>'.$content.'</body></html>';
        }

        return view('candidate-maintenance.page', ['setting' => $setting, 'preview' => true, 'inlineHtml' => $inlineHtml])->render();
    }

    public function show()
    {
        $setting = CandidateMaintenanceSetting::current();

        return $setting?->isActive() ? static::page($setting) : redirect('/login');
    }

    public function status()
    {
        return response()->json(['active' => CandidateMaintenanceSetting::current()?->isActive() ?? false])
            ->header('Cache-Control', 'no-store, private');
    }

    public function preview()
    {
        Gate::authorize('viewAny', CandidateMaintenanceSetting::class);

        return static::page(CandidateMaintenanceSetting::findOrFail(1), true);
    }

    public function html()
    {
        $setting = CandidateMaintenanceSetting::current();
        abort_unless($setting?->isActive(), 404);

        return $this->htmlResponse($setting);
    }

    public function previewHtml()
    {
        Gate::authorize('viewAny', CandidateMaintenanceSetting::class);

        return $this->htmlResponse(CandidateMaintenanceSetting::findOrFail(1));
    }

    private static function htmlContent(CandidateMaintenanceSetting $setting): string
    {
        // Plain substitution only. Uploaded PHP and Blade directives are never evaluated.
        return strtr($setting->html_code, [
            '{{maintenance.title}}' => e($setting->title),
            '{{maintenance.message}}' => e($setting->message),
            '{{maintenance.reopens_at}}' => e($setting->reopens_at?->toIso8601String() ?? ''),
            '{{maintenance.reopens_at_display}}' => e($setting->reopens_at?->timezone('Asia/Phnom_Penh')->format('d-m-Y H:i') ?? ''),
        ]);
    }

    private function htmlResponse(CandidateMaintenanceSetting $setting)
    {
        abort_if(blank($setting->html_code), 404);

        return response(static::htmlContent($setting), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox allow-scripts; '.static::HTML_CONTENT_POLICY."; frame-ancestors 'self'",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
