<?php

namespace Chanthoeun\FilamentDocumentBuilder\Support;

class PdfPreviewImages
{
    public static function prepare(string $html): string
    {
        return preg_replace_callback('~<img\b(?:"[^"]*"|\'[^\']*\'|[^\'">])*>~is', function (array $image): string {
            return preg_replace_callback('/(\ssrc\s*=\s*)(["\'])(.*?)\2/is', function (array $source): string {
                $url = html_entity_decode($source[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $local = self::localPath($url);

                if ($local === null) {
                    return $source[0];
                }

                // Even a missing local image must never become a request back to the web server.
                $path = is_file($local) ? $local : public_path('__missing_pdf_preview_image__');

                return $source[1].$source[2].'file://'.htmlspecialchars($path, ENT_QUOTES, 'UTF-8').$source[2];
            }, $image[0]) ?? $image[0];
        }, $html) ?? $html;
    }

    private static function localPath(string $url): ?string
    {
        if (str_starts_with($url, 'file://')) {
            return null;
        }

        if (str_starts_with($url, public_path().'/') || is_file($url)) {
            return $url;
        }

        $parts = parse_url($url);
        if ($parts === false || (isset($parts['scheme']) && ! in_array(strtolower($parts['scheme']), ['http', 'https'], true))) {
            return null;
        }

        if (isset($parts['host'])) {
            $origins = [config('app.url'), request()->getSchemeAndHttpHost()];
            $isLocal = false;
            foreach ($origins as $origin) {
                $expected = parse_url($origin);
                if (strtolower($parts['host']) === strtolower($expected['host'] ?? '')
                    && ($parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80))
                        === ($expected['port'] ?? (($expected['scheme'] ?? 'http') === 'https' ? 443 : 80))) {
                    $isLocal = true;
                    break;
                }
            }
            if (! $isLocal) {
                return null;
            }
        }

        $path = rawurldecode($parts['path'] ?? '');
        if (str_contains($path, "\0") || str_contains($path, '\\') || in_array('..', explode('/', $path), true)) {
            return public_path('__missing_pdf_preview_image__');
        }

        return public_path(ltrim($path, '/'));
    }
}
