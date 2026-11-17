<?php

namespace Modules\Calendar\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Support\Facades\Storage;
use Modules\Calendar\Models\Event;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An event's picture through a short-lived signed link (routes/web.php; the
 * signature, made only after the person's access was checked, is the permission).
 */
class PictureController extends Controller
{
    public function show(string $organization, string $event): StreamedResponse
    {
        $found = Event::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($event)->first();
        abort_if($found === null || $found->picture_path === null || ! Storage::disk('local')->exists($found->picture_path), 404);

        return Storage::disk('local')->response($found->picture_path, null, [
            'Content-Type' => $found->picture_mime,
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
