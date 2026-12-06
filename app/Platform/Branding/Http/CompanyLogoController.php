<?php

namespace App\Platform\Branding\Http;

use App\Http\Controllers\Controller;
use App\Platform\Branding\Models\CompanyProfile;
use App\Platform\Partners\HostContext;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The logo a company prints on its papers (BR-1), stored privately. Public
 * by nature (customers get the papers), but served only at the platform
 * address or an address of the company's own partner or account.
 */
class CompanyLogoController extends Controller
{
    private const TYPES = ['png' => 'image/png', 'webp' => 'image/webp', 'jpg' => 'image/jpeg'];

    public function show(string $organization, HostContext $host): Response
    {
        $company = Organization::query()->whereKey($organization)->first();
        abort_if($company === null || ! $host->allowsOrganization($company), 404);

        $path = CompanyProfile::query()->where('organization_id', $company->getKey())->value('logo_path');
        $extension = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
        abort_if($path === null || ! isset(self::TYPES[$extension]) || ! Storage::disk('local')->exists($path), 404);

        return response(Storage::disk('local')->get($path), 200, [
            'Content-Type' => self::TYPES[$extension],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
