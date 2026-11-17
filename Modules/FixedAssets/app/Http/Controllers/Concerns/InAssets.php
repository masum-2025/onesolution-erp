<?php

namespace Modules\FixedAssets\Http\Controllers\Concerns;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Modules\FixedAssets\Exceptions\FixedAssetsException;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Models\Category;
use Modules\FixedAssets\Services\Place;
use Modules\FixedAssets\Services\Register;

/**
 * The unit and company of a request, one asset seen from that unit, the
 * company's categories by id, and the paging block every list answers with.
 *
 * @property Place $place
 * @property Register $register
 */
trait InAssets
{
    /**
     * @return array{0: Organization, 1: Organization}
     */
    private function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, $this->place->companyOf($unit)];
    }

    /** An asset kept at the unit or below it; anything else is the same 404. */
    private function asset(Organization $company, Organization $unit, string $id): Asset
    {
        return $this->register->visible($company, $unit)->whereKey($id)->first() ?? throw FixedAssetsException::notFound('asset');
    }

    /** @return Collection<string, Category> */
    private function categories(Organization $company): Collection
    {
        return $this->place->query(Category::class, $company)->get()->keyBy('id');
    }

    /** @return array{current_page: int, last_page: int, total: int} */
    private function meta(LengthAwarePaginator $page): array
    {
        return ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()];
    }
}
