<?php

namespace App\Platform\Studio\Services;

use App\Platform\Studio\Models\StudioAppKey;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Collection;

/**
 * The public, read-only door to published no-code apps (VB-5a), for the
 * NoCode module. A company sees the house partner's apps and (VB-6c) its
 * own partner's, never another partner's: every call names the company's
 * partner. A retired version still runs where it is installed, but is
 * offered to nobody. A company moved to another partner loses the old
 * partner's apps (they no longer open); its records stay.
 */
class PublishedApps
{
    /**
     * The newest approved version of every app the partner's companies may install.
     *
     * @return Collection<int, StudioPublication>
     */
    public function offered(?string $partnerId): Collection
    {
        return StudioPublication::query()->whereIn('partner_id', $this->owners($partnerId))->where('status', StudioPublication::APPROVED)
            // VB-6d: an app promoted to a code module is offered to nobody (installed copies are read-only).
            ->whereNotIn('key', StudioAppKey::query()->select('key')->whereNotNull('promoted_at'))
            ->orderBy('key')->orderByDesc('version')->get()
            ->unique('key')->values();
    }

    /** The newest approved version of one app, or null. */
    public function newest(string $key, ?string $partnerId): ?StudioPublication
    {
        return $this->offered($partnerId)->firstWhere('key', $key);
    }

    /** One approved (or retired) version, as installed companies run it. */
    public function version(string $key, int $version, ?string $partnerId): ?StudioPublication
    {
        return StudioPublication::query()->whereIn('partner_id', $this->owners($partnerId))->where('key', $key)->where('version', $version)
            ->whereIn('status', [StudioPublication::APPROVED, StudioPublication::RETIRED])->first();
    }

    /** VB-6d: the app is now a code module; where installed it is read-only until its records move. */
    public function promoted(string $key): bool
    {
        return StudioAppKey::isPromoted($key);
    }

    /** May a company of this partner see the app published by $owner? */
    public static function visible(string $owner, ?string $partnerId): bool
    {
        return $owner === $partnerId || $owner === self::house();
    }

    /** @return list<string> the house partner and the company's own partner */
    private function owners(?string $partnerId): array
    {
        return array_values(array_unique(array_filter([self::house(), $partnerId])));
    }

    private static function house(): ?string
    {
        return Partner::query()->where('is_house', true)->value('id');
    }
}
