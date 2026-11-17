<?php

namespace Modules\Library\Http\Controllers\Concerns;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Modules\Library\Exceptions\LibraryException;
use Modules\Library\Services\Place;

/**
 * The unit and company of a request, one record of the company, and the
 * paging block every list answers with.
 *
 * @property Place $place
 */
trait InLibrary
{
    /**
     * @return array{0: Organization, 1: Organization}
     */
    private function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, $this->place->companyOf($unit)];
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return T
     */
    private function record(string $model, Organization $company, string $id): Model
    {
        return $this->place->query($model, $company)->whereKey($id)->first() ?? throw LibraryException::notFound(Str::snake(class_basename($model)));
    }

    /** @return array{current_page: int, last_page: int, total: int} */
    private function meta(LengthAwarePaginator $page): array
    {
        return ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()];
    }
}
