<?php

namespace Modules\Merchandising\Http\Controllers\Concerns;

use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\Merchandising\Exceptions\MerchandisingException;
use Modules\Merchandising\Services\Merchandise;

/**
 * The unit in the address (visible to the context), its company, and
 * records (and factory orders) only of the unit and the units below it;
 * anything else is the same 404.
 */
trait FindsMerchandise
{
    use FindsVisibleOrganizations;

    /**
     * @return array{0: Organization, 1: Organization}
     */
    protected function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, app(Merchandise::class)->companyOf($unit)];
    }

    /** @return list<string> */
    protected function unitIds(Organization $unit): array
    {
        return app(Merchandise::class)->subtreeIds($unit);
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    protected function recordIn(string $class, Organization $unit, Organization $company, string $id, string $what): Model
    {
        $record = app(Merchandise::class)->query($class, $company)->whereKey($id)->first();
        if ($record === null || ! in_array($record->unit_id, $this->unitIds($unit), true)) {
            throw MerchandisingException::notFound($what);
        }

        return $record;
    }

    /**
     * A factory order of the unit or below (BuyerOrders::summary()).
     *
     * @return array<string, mixed>
     */
    protected function orderIn(Organization $unit, Organization $company, string $id): array
    {
        $order = app(BuyerOrders::class)->summary($company, $id);
        if ($order === null || ! in_array($order['unit_id'], $this->unitIds($unit), true)) {
            throw MerchandisingException::notFound('order');
        }

        return $order;
    }

    /** A unit at or below the one in the address (default: that one), never a group. */
    protected function targetUnit(Organization $unit, ?string $id): Organization
    {
        if ($id === null || $id === $unit->getKey()) {
            app(Merchandise::class)->companyOf($unit);

            return $unit;
        }
        if (! in_array($id, $this->unitIds($unit), true)) {
            throw MerchandisingException::notFound('unit');
        }

        return app(Merchandise::class)->unit($id);
    }

    protected function unitOf(string $id): Organization
    {
        return app(Merchandise::class)->unit($id);
    }
}
