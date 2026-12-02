<?php

namespace App\Platform\Studio\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\DB;

/**
 * VB-6c: who may use the Studio. The house partner always; another partner
 * only while its agreement with the platform has it (partners.settings
 * "studio.enabled", set by the platform with partners:studio, audited).
 * Turning it off stops new drafts and publishing; approved apps keep running.
 */
class StudioAccess
{
    public function __construct(private AuditLogger $audit) {}

    public static function allowed(Partner $partner): bool
    {
        return (bool) $partner->is_house || (bool) data_get($partner->settings, 'studio.enabled', false);
    }

    /** The platform turns a partner's Studio on or off, with the reason (audited). */
    public function set(Partner $partner, bool $on, string $reason, ?User $actor = null): void
    {
        DB::transaction(function () use ($partner, $on, $reason, $actor) {
            $partner = Partner::query()->whereKey($partner->getKey())->lockForUpdate()->firstOrFail();
            $settings = (array) ($partner->settings ?? []);
            $was = (bool) data_get($settings, 'studio.enabled', false);
            $settings['studio'] = ['enabled' => $on, 'changed_at' => now('UTC')->toIso8601String()];
            $partner->forceFill(['settings' => $settings])->save();
            $this->audit->record(
                action: $on ? 'studio.partner_enabled' : 'studio.partner_disabled', target: $partner,
                old: ['studio' => $was], new: ['studio' => $on], reason: $reason, actor: $actor, partnerId: $partner->getKey(),
            );
        });
    }
}
