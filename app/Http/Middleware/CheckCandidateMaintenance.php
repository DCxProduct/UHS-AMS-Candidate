<?php

namespace App\Http\Middleware;

use App\Filament\Pages\Auth\SystemUserLogin;
use App\Http\Controllers\CandidateMaintenanceController;
use App\Models\CandidateMaintenanceSetting;
use App\Models\User;
use App\Support\LoginPortal;
use Closure;
use Illuminate\Http\Request;
use Livewire\Mechanisms\HandleComponents\Checksum;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CheckCandidateMaintenance
{
    public function handle(Request $request, Closure $next): Response
    {
        $setting = CandidateMaintenanceSetting::current();
        if (! $setting?->isActive()) {
            return $next($request);
        }

        $user = $request->user();
        if (($user instanceof User && LoginPortal::isSystemUser($user))
            || $request->routeIs('candidate-maintenance.*', 'system-guide-books.*', 'language.*', 'student.password.*')
            || $request->is('admin/login', 'logout')
            || $this->isLivewireAsset($request)
            || $this->isSystemLoginUpdate($request)) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
            return response()->json([
                'message' => $setting->title,
                'maintenance' => true,
                'url' => route('candidate-maintenance.show'),
            ], 503, CandidateMaintenanceController::headers($setting));
        }

        return CandidateMaintenanceController::page($setting);
    }

    private function isLivewireAsset(Request $request): bool
    {
        return in_array($request->method(), ['GET', 'HEAD'], true)
            && in_array('/'.$request->path(), [EndpointResolver::scriptPath(), EndpointResolver::scriptPath(minified: true)], true);
    }

    private function isSystemLoginUpdate(Request $request): bool
    {
        if (! $request->isMethod('POST') || ! $request->routeIs('*livewire.update')) {
            return false;
        }
        $components = $request->input('components');
        if (! is_array($components) || count($components) < 1 || count($components) > 10) {
            return false;
        }
        foreach ($components as $component) {
            try {
                $snapshot = json_decode($component['snapshot'] ?? '', true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($snapshot) || ! is_string($snapshot['checksum'] ?? null)
                    || ($snapshot['memo']['name'] ?? null) !== app('livewire.finder')->normalizeName(SystemUserLogin::class)) {
                    return false;
                }
                // A Referer or a component name alone must not bypass maintenance.
                Checksum::verify($snapshot);
            } catch (Throwable) {
                return false;
            }
        }

        return true;
    }
}
