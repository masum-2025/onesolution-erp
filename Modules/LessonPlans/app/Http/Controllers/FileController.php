<?php

namespace Modules\LessonPlans\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Support\Facades\Storage;
use Modules\LessonPlans\Models\Syllabus;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A syllabus file through a short-lived signed link (routes/web.php; the
 * signature, made only after the person's access was checked, is the permission).
 */
class FileController extends Controller
{
    public function show(string $organization, string $syllabus): StreamedResponse
    {
        $found = Syllabus::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($syllabus)->first();
        abort_if($found === null || $found->file_path === null || ! Storage::disk('local')->exists($found->file_path), 404);

        return Storage::disk('local')->download($found->file_path, $found->file_name, [
            'Content-Type' => $found->file_mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
