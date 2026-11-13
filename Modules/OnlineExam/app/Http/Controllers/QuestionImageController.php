<?php

namespace Modules\OnlineExam\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Support\Facades\Storage;
use Modules\OnlineExam\Models\Question;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A question's image through a short-lived signed link (routes/web.php;
 * the signature, made only after the person's access was checked, is the
 * permission).
 */
class QuestionImageController extends Controller
{
    public function show(string $organization, string $question): StreamedResponse
    {
        $found = Question::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($question)->first();
        abort_if($found === null || $found->image_path === null || ! Storage::disk('local')->exists($found->image_path), 404);

        return Storage::disk('local')->response($found->image_path, null, [
            'Content-Type' => $found->image_mime,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
