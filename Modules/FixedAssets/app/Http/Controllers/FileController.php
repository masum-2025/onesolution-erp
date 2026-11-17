<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Support\Facades\Storage;
use Modules\FixedAssets\Models\Asset;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An asset's bill or photo through a short-lived signed link (routes/web.php;
 * the signature, made only after fixed_assets.view was checked, is the
 * permission). Files are never under public/.
 */
class FileController extends Controller
{
    public function show(string $organization, string $asset): StreamedResponse
    {
        $found = Asset::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $organization)->whereKey($asset)->first();
        abort_if($found?->document_path === null || ! Storage::disk('local')->exists($found->document_path), 404);

        return Storage::disk('local')->response($found->document_path, null, [
            'Content-Type' => $found->document_mime, 'Cache-Control' => 'private, max-age=600', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
