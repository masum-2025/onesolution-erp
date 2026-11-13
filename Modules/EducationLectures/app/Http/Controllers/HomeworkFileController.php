<?php

namespace Modules\EducationLectures\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Support\Facades\Storage;
use Modules\EducationLectures\Models\Homework;
use Modules\EducationLectures\Models\HomeworkFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A homework's or an answer's file through a short-lived signed link
 * (routes/web.php; the signature, made only after the person's access was
 * checked, is the permission). Files of withdrawn homework no longer open.
 */
class HomeworkFileController extends Controller
{
    public function download(string $organization, string $file): StreamedResponse
    {
        $found = HomeworkFile::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($file)->first();
        $homework = $found === null ? null : Homework::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($found->homework_id)->first();

        abort_if($found === null || $homework === null || $homework->status === 'withdrawn' || ! Storage::disk('local')->exists($found->path), 404);

        return Storage::disk('local')->download($found->path, $found->name, [
            'Content-Type' => $found->mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
