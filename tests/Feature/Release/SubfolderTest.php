<?php

use App\Platform\Support\AppPath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/*
 * SUBDIR-1: one copy runs at a domain's root and in a folder of a shared host
 * (public_html/erp -> example.com/erp) without a rebuild: the copy's own
 * .htaccess keeps code and secrets out of reach, PHP learns the folder from
 * the web server, and every address the app hands out carries it.
 */

function fixServer(array $server): array
{
    return (require base_path('bootstrap/subfolder.php'))($server);
}

function folderServer(string $script, string $uri): array
{
    return ['SCRIPT_NAME' => $script, 'PHP_SELF' => $script, 'SCRIPT_FILENAME' => '/home/u/public_html/erp/public/index.php', 'REQUEST_URI' => $uri];
}

it('reads the folder as the app\'s base when the copy\'s .htaccess sends a request into public/', function (string $script, string $uri, string $base, string $route) {
    $server = fixServer(folderServer($script, $uri));
    $request = new Request(server: $server + ['HTTP_HOST' => 'example.com', 'REQUEST_METHOD' => 'GET']);

    expect($request->getBaseUrl())->toBe($base)
        ->and($request->getPathInfo())->toBe($route);
})->with([
    'a folder' => ['/erp/public/index.php', '/erp/login', '/erp', '/login'],
    'the folder itself' => ['/erp/public/index.php', '/erp/', '/erp', '/'],
    'a deeper folder' => ['/clients/acme/public/index.php', '/clients/acme/api/me?x=1', '/clients/acme', '/api/me'],
    'a domain\'s root' => ['/public/index.php', '/login', '', '/login'],
]);

it('leaves a copy served from public/ exactly as it is', function (array $server) {
    expect(fixServer($server))->toBe($server);
})->with([
    'a vhost on public/' => [folderServer('/index.php', '/login')],
    'public/ in the address' => [folderServer('/erp/public/index.php', '/erp/public/login')],
    'another folder asked' => [folderServer('/erp/public/index.php', '/other/login')],
    'no script at all' => [['REQUEST_URI' => '/login']],
]);

it('keeps code, settings and data out of reach in the copy\'s own .htaccess', function () {
    $rules = (string) file_get_contents(base_path('.htaccess'));

    expect($rules)->toContain('Options -Indexes')
        // Dot files (.env, .git) are refused; everything else is sent into public/.
        ->toContain('RewriteRule (^|/)\.(?!well-known(/|$)) - [F,L]')
        ->toContain('RewriteRule ^(.*)$ public/$1 [L]')
        // Without mod_rewrite nothing is served at all.
        ->toMatch('/<IfModule !mod_rewrite\.c>\s*Require all denied\s*<\/IfModule>/');
});

it('tells the page its folder and builds the app\'s own links in it', function () {
    URL::forceRootUrl('http://localhost/erp');

    expect(AppPath::base())->toBe('/erp')
        ->and(AppPath::to('/brand-assets/p/mark?v=1'))->toBe('/erp/brand-assets/p/mark?v=1')
        ->and(AppPath::to('https://cdn.example/x.png'))->toBe('https://cdn.example/x.png')
        ->and(AppPath::to('data:image/svg+xml,x'))->toBe('data:image/svg+xml,x')
        ->and(AppPath::to(null))->toBeNull();

    // Requests named in full: a forced root would otherwise put /erp in the test's own address.
    $this->get('http://localhost/login')->assertOk()
        ->assertSee('<meta name="app-base" content="/erp">', false)
        ->assertSee('<link rel="manifest" href="/erp/manifest.webmanifest">', false)
        // Lazily loaded built files come from the folder too (vite.config.js renderBuiltUrl).
        ->assertSee('window.__appAsset = function (file) { return "\/erp" + \'/build/\' + file; };', false);
    expect((string) file_get_contents(base_path('vite.config.js')))->toContain('window.__appAsset(');

    $this->getJson('http://localhost/manifest.webmanifest')->assertOk()
        ->assertJsonPath('start_url', '/erp/')
        ->assertJsonPath('scope', '/erp/');
});

it('changes nothing at a domain\'s root', function () {
    expect(AppPath::base())->toBe('')
        ->and(AppPath::to('/brand/house/logo.png'))->toBe('/brand/house/logo.png');

    $this->get('/login')->assertOk()->assertSee('<meta name="app-base" content="">', false);
    $this->getJson('/manifest.webmanifest')->assertJsonPath('start_url', '/');
});

it('never takes the folder from the request\'s headers', function () {
    $this->get('/login', ['X-Forwarded-Prefix' => '/evil', 'X-Original-URL' => '/evil/login'])
        ->assertOk()->assertSee('<meta name="app-base" content="">', false);
});
