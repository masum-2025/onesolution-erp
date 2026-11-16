<?php

/*
 * SUBDIR-1: the app copied into a folder of a shared host (public_html/erp)
 * with the web pointing at the copy itself, not at its public/ folder. The
 * copy's own .htaccess sends every request into public/, so PHP sees the
 * script as /erp/public/index.php while the browser asked for /erp/login;
 * Laravel would then take "/erp/login" for the route and find nothing.
 *
 * Told that the script is /erp/index.php, Laravel reads the folder (/erp)
 * as the app's base and "/login" as the route. Both values come from the web
 * server; the address asked for only decides which of the two applies.
 * A copy served from its public/ folder (a vhost, or /erp/public/... in the
 * address) is left exactly as it is.
 *
 * @param  array<string, mixed>  $server
 * @return array<string, mixed>
 */
return static function (array $server): array {
    $script = (string) ($server['SCRIPT_NAME'] ?? '');
    $suffix = '/public/index.php';
    if (! str_ends_with($script, $suffix)) {
        return $server;
    }

    $folder = substr($script, 0, -strlen($suffix));
    $path = (string) parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $inPublic = $path === $folder.'/public' || str_starts_with($path, $folder.'/public/');
    $inFolder = $folder === '' || $path === $folder || str_starts_with($path, $folder.'/');
    if ($inPublic || ! $inFolder) {
        return $server;
    }

    $server['SCRIPT_NAME'] = $folder.'/index.php';
    $server['PHP_SELF'] = $folder.'/index.php';
    unset($server['ORIG_SCRIPT_NAME']);

    return $server;
};
