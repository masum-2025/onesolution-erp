<?php

namespace Modules\Library\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Support\Facades\Storage;
use Modules\Library\Models\Book;
use Modules\Library\Models\Ebook;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A cover or an e-book through a short-lived signed link (routes/web.php;
 * the signature, made only after the person's access was checked, is the
 * permission). Files are never under public/.
 */
class FileController extends Controller
{
    public function show(string $organization, string $kind, string $id): StreamedResponse
    {
        $model = $kind === 'book' ? Book::class : Ebook::class;
        $found = $model::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)->where('organization_id', $organization)->whereKey($id)->first();
        [$path, $mime] = match ($kind) {
            'book', 'ebook_cover' => [$found?->cover_path, $found?->cover_mime],
            default => [$found?->file_path, $found?->file_mime],
        };
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);
        $headers = ['Content-Type' => $mime, 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff'];
        if ($kind === 'ebook') {
            $name = preg_replace('/[^\pL\pN\- ]+/u', '', $found->textIn('title')) ?: 'ebook';

            return Storage::disk('local')->download($path, $name.'.'.pathinfo($path, PATHINFO_EXTENSION), $headers);
        }

        return Storage::disk('local')->response($path, null, $headers);
    }
}
