<?php

namespace App\Platform\Support;

/**
 * Where the app lives on its host (SUBDIR-1): "" at the root of a domain, or
 * "/erp" when it is installed in a folder (example.com/erp). It comes from the
 * request's own base (or APP_URL outside a request), never from a header, so
 * one copy runs at a domain's root and in any folder without a rebuild.
 *
 * Paths the app stores and passes around ("/brand-assets/…") stay folder-free;
 * they get the folder where they reach a browser (to()).
 */
final class AppPath
{
    private const PLAIN = '#^(/[A-Za-z0-9._~%-]+)+$#';

    public static function base(): string
    {
        $path = (string) (parse_url(url('/'), PHP_URL_PATH) ?? '');
        $path = rtrim((string) preg_replace('#/index\.php$#', '', $path), '/');

        return preg_match(self::PLAIN, $path) === 1 ? $path : '';
    }

    /** "/brand-assets/x" -> "/erp/brand-assets/x"; full addresses, data: URIs and null stay as they are. */
    public static function to(?string $path): ?string
    {
        if ($path === null || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return $path;
        }

        return self::base().$path;
    }
}
