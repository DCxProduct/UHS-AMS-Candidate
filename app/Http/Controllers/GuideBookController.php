<?php

namespace App\Http\Controllers;

use App\Models\GuideBook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class GuideBookController extends Controller
{
    private function audience(Request $request): string
    {
        return $request->routeIs('system-guide-books.*') ? GuideBook::SYSTEM : GuideBook::CANDIDATE;
    }

    private function viewData(Request $request): array
    {
        $system = $this->audience($request) === GuideBook::SYSTEM;

        return [
            'guideRoutePrefix' => $system ? 'system-guide-books' : 'guide-books',
            'guideLoginPath' => $system ? '/admin/login' : config('guide-books.login_path'),
        ];
    }

    public function index(Request $request)
    {
        return view('guide-books.index', [...$this->viewData($request), 'guides' => GuideBook::query()
            ->forAudience($this->audience($request))->published()->orderBy('id')->paginate(12)]);
    }

    public function open(Request $request)
    {
        $guide = GuideBook::query()->forAudience($this->audience($request))->published()->orderBy('id')->first();
        $prefix = $this->viewData($request)['guideRoutePrefix'];

        return $guide
            ? redirect()->route($prefix.'.show', $guide)
            : redirect()->route($prefix.'.index');
    }

    private function publishedGuide(Request $request, int $guideBook): GuideBook
    {
        return GuideBook::query()->forAudience($this->audience($request))->published()->findOrFail($guideBook);
    }

    public function show(Request $request, int $guideBook)
    {
        return view('guide-books.show', [...$this->viewData($request), 'guide' => $this->publishedGuide($request, $guideBook)]);
    }

    public function file(Request $request, int $guideBook)
    {
        return $this->stream($request, $this->publishedGuide($request, $guideBook));
    }

    public function preview(Request $request, GuideBook $guideBook)
    {
        Gate::authorize('view', $guideBook);

        return $this->stream($request, $guideBook);
    }

    private function stream(Request $request, GuideBook $guide)
    {
        abort_unless(GuideBook::validFilePath($guide->file_path), 404);
        $disk = Storage::disk('guide_books');
        abort_unless($disk->exists($guide->file_path), 404);
        $mime = $disk->mimeType($guide->file_path);
        abort_unless(in_array($mime, GuideBook::MIME_TYPES, true), 404);

        return $disk->response($guide->file_path, basename($guide->file_name ?: $guide->file_path), [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'self'",
        ], $request->boolean('download') ? 'attachment' : 'inline');
    }
}
