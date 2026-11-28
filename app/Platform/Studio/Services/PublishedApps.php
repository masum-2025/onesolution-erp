<?php

namespace App\Platform\Studio\Services;

use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Collection;

/**
 * The public, read-only door to published no-code apps (VB-5a), for the
 * NoCode module: the house partner's approved versions. A retired version
 * still runs where it is installed, but is offered to nobody.
 */
class PublishedApps
{
    /**
     * The newest approved version of every app (what a company may install).
     *
     * @return Collection<int, StudioPublication>
     */
    public function offered(): Collection
    {
        $partner = $this->house();
        if ($partner === null) {
            return collect();
        }

        return StudioPublication::query()->where('partner_id', $partner)->where('status', StudioPublication::APPROVED)
            ->orderBy('key')->orderByDesc('version')->get()
            ->unique('key')->values();
    }

    /** The newest approved version of one app, or null. */
    public function newest(string $key): ?StudioPublication
    {
        return $this->offered()->firstWhere('key', $key);
    }

    /** One approved (or retired) version, as installed companies run it. */
    public function version(string $key, int $version): ?StudioPublication
    {
        $partner = $this->house();

        return $partner === null ? null : StudioPublication::query()->where('partner_id', $partner)->where('key', $key)->where('version', $version)
            ->whereIn('status', [StudioPublication::APPROVED, StudioPublication::RETIRED])->first();
    }

    private function house(): ?string
    {
        return Partner::query()->where('is_house', true)->value('id');
    }
}
