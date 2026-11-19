<?php

namespace Modules\ProductDev\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Scopes\OrganizationScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\ProductDev\Exceptions\ProductDevException;
use Modules\ProductDev\Http\Controllers\Concerns\FindsProductDev;
use Modules\ProductDev\Http\ProductDevPresenter;
use Modules\ProductDev\Http\Requests\TechPackFileRequest;
use Modules\ProductDev\Http\Requests\TechPackRequest;
use Modules\ProductDev\Models\TechPack;
use Modules\ProductDev\Models\TechPackFile;
use Modules\ProductDev\Services\TechPacks;
use Modules\ProductDev\Services\Workshop;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A style's tech packs in the unit and below (read: product_dev.view;
 * written: product_dev.manage, at the tech pack's unit): versions, spec
 * sheet, release, files added and removed while a draft, a short-lived
 * signed link to open a file and the download behind it.
 */
class TechPackController extends Controller
{
    use FindsProductDev;

    public function __construct(private TechPacks $techPacks, private ProductDevPresenter $presenter) {}

    public function index(string $organization, string $style): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('product_dev.view', $unit);
        $found = $this->techPacks->styleOf($company, $style);
        $packs = $this->techPacks->of($company, $style)->whereIn('unit_id', $this->unitIds($unit))->values();

        return response()->json(['data' => $this->shapedAll($company, $packs), 'meta' => ['style' => $found]]);
    }

    public function store(TechPackRequest $request, string $organization, string $style): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $at = $this->targetUnit($unit, $request->validated('unit_id'));
        Gate::authorize('product_dev.manage', $at);
        $pack = $this->techPacks->create($company, $at, $style, $request->validated(), $request->user());

        return response()->json(['data' => $this->shapedAll($company, collect([$pack]))[0]], 201);
    }

    public function update(TechPackRequest $request, string $organization, string $techPack): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(TechPack::class, $unit, $company, $techPack, 'tech_pack');
        Gate::authorize('product_dev.manage', $this->unitOf($found->unit_id));
        $saved = $this->techPacks->update($company, $found, (int) $request->validated('base_version'), $request->validated(), $request->user());

        return response()->json(['data' => $this->shapedAll($company, collect([$saved]))[0]]);
    }

    public function release(TechPackRequest $request, string $organization, string $techPack): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(TechPack::class, $unit, $company, $techPack, 'tech_pack');
        Gate::authorize('product_dev.manage', $this->unitOf($found->unit_id));
        $saved = $this->techPacks->release($company, $found, (int) $request->validated('base_version'), $request->user());

        return response()->json(['data' => $this->shapedAll($company, collect([$saved]))[0]]);
    }

    public function upload(TechPackFileRequest $request, string $organization, string $techPack): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(TechPack::class, $unit, $company, $techPack, 'tech_pack');
        Gate::authorize('product_dev.manage', $this->unitOf($found->unit_id));
        $this->techPacks->addFile($company, $found, $request->file('file'), $request->validated(), $request->user());

        return response()->json(['data' => $this->shapedAll($company, collect([$found->refresh()]))[0]], 201);
    }

    public function removeFile(Request $request, string $organization, string $techPack, string $file): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(TechPack::class, $unit, $company, $techPack, 'tech_pack');
        Gate::authorize('product_dev.manage', $this->unitOf($found->unit_id));
        $this->techPacks->removeFile($company, $found, $this->fileOf($company, $found, $file), $request->user());

        return response()->json(['data' => $this->shapedAll($company, collect([$found]))[0]]);
    }

    /** A link that opens the file for a few minutes. */
    public function link(string $organization, string $techPack, string $file): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $found = $this->recordIn(TechPack::class, $unit, $company, $techPack, 'tech_pack');
        Gate::authorize('product_dev.view', $this->unitOf($found->unit_id));

        return response()->json(['data' => [
            'url' => $this->techPacks->link($this->fileOf($company, $found, $file)), 'expires_in_minutes' => TechPacks::LINK_MINUTES,
        ]]);
    }

    /** The file behind a signed link (routes/web.php); anything else is 404. */
    public function download(Request $request, string $organization, string $file): StreamedResponse
    {
        $found = TechPackFile::inTenantOf($organization)->withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organization)->whereKey($file)->first();
        abort_if($found === null || ! Storage::disk('local')->exists($found->file_path), 404);
        $this->techPacks->recordDownload($found, $request->user());
        // A safe file name (titles may hold any script or quote).
        $name = (Str::slug($found->title) ?: 'file').'.'.pathinfo($found->file_path, PATHINFO_EXTENSION);

        return Storage::disk('local')->download($found->file_path, $name, [
            'Content-Type' => $found->mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function fileOf(Organization $company, TechPack $pack, string $file): TechPackFile
    {
        return app(Workshop::class)->query(TechPackFile::class, $company)->where('tech_pack_id', $pack->getKey())
            ->whereKey($file)->first() ?? throw ProductDevException::notFound('file');
    }

    /**
     * @param  Collection<int, TechPack>  $packs
     * @return list<array<string, mixed>>
     */
    private function shapedAll(Organization $company, $packs): array
    {
        $files = $this->techPacks->files($company, $packs->map(fn (TechPack $pack) => $pack->getKey())->values()->all());
        $people = $this->presenter->people([...$packs->pluck('created_by')->all(), ...$packs->pluck('released_by')->all(), ...$files->pluck('uploaded_by')->all()]);

        return $packs->map(function (TechPack $pack) use ($files, $people) {
            $manages = Gate::allows('product_dev.manage', $this->unitOf($pack->unit_id));

            return $this->presenter->techPack($pack, $files, $people, [
                'edit' => $manages && $pack->status === 'draft',
                'release' => $manages && $pack->status === 'draft',
            ]);
        })->values()->all();
    }
}
