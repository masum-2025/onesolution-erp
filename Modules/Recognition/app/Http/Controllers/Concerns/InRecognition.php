<?php

namespace Modules\Recognition\Http\Controllers\Concerns;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Recognition\Exceptions\RecognitionException;
use Modules\Recognition\Models\Award;
use Modules\Recognition\Services\Awards;
use Modules\Recognition\Services\Place;

/**
 * The unit and company of a request, one award seen from that unit, and the
 * paging block every list answers with.
 *
 * @property Place $place
 * @property Awards $awards
 */
trait InRecognition
{
    /**
     * @return array{0: Organization, 1: Organization}
     */
    private function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, $this->place->companyOf($unit)];
    }

    /** An award given at the unit or below it; anything else is the same 404. */
    private function award(Organization $company, Organization $unit, string $id): Award
    {
        return $this->awards->visible($company, $unit)->whereKey($id)->first() ?? throw RecognitionException::notFound('award');
    }

    /** @return array{current_page: int, last_page: int, total: int} */
    private function meta(LengthAwarePaginator $page): array
    {
        return ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()];
    }
}
