<?php

namespace App\Http\Middleware;

use App\Support\AuditActionRecorder;
use App\Support\AuditLogger;
use App\Support\AuditRelationshipChanges;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuditBusinessActions
{
    public function handle(Request $request, Closure $next): Response
    {
        // Login bookkeeping (including remember-token rotation) is not business activity.
        $excluded = $request->is('login', 'logout', 'admin/login', 'admin/logout', 'student/login', 'student/logout');
        foreach ((array) $request->input('components', []) as $component) {
            $snapshot = is_array($component) && is_string($component['snapshot'] ?? null)
                ? json_decode($component['snapshot'], true) : null;
            $name = strtolower((string) data_get($snapshot, 'memo.name', ''));
            if (str_contains($name, 'auth.') && str_contains($name, 'login')) {
                $excluded = true;
            }
        }
        $request->attributes->set('audit.exclude_auth', $excluded);

        return $next($request);
    }

    public function completed(Request $request, Response $response): void
    {
        if (! $request->attributes->get('audit.exclude_auth', false) && $response->getStatusCode() < 400) {
            AuditRelationshipChanges::flush();
            $downloads = [];
            if ($request->hasHeader('X-Livewire') && $response instanceof JsonResponse) {
                foreach (data_get($response->getOriginalContent(), 'components', []) as $component) {
                    if (is_array($download = data_get($component, 'effects.download'))) {
                        $snapshot = json_decode($component['snapshot'] ?? '', true);
                        $downloads[(string) data_get($snapshot, 'memo.id')] = [
                            'filename' => $download['name'] ?? null,
                            'content_type' => $download['contentType'] ?? null,
                        ];
                    }
                }
            }
            // Flush only after the handler and its after-hooks have returned successfully.
            app(AuditActionRecorder::class)->flush($downloads);
            if (! $request->attributes->get('audit.download_logged', false)) {
                foreach ($downloads as $componentId => $download) {
                    AuditLogger::log('downloaded', metadata: [
                        'module' => 'Files', 'component_id' => $componentId, ...$download,
                    ]);
                }
            }
            if (! $request->attributes->get('audit.download_logged', false)
                && $response->headers->has('Content-Disposition')) {
                $parameters = collect($request->route()?->parameters() ?? []);
                $target = $parameters->first(fn ($value): bool => $value instanceof Model);
                AuditLogger::log(
                    action: 'downloaded',
                    auditable: $target,
                    metadata: [
                        'module' => $target ? class_basename($target) : 'Files',
                        'route' => $request->route()?->getName(),
                        'disposition' => $response->headers->get('Content-Disposition'),
                    ],
                );
            }
        }

    }
}
