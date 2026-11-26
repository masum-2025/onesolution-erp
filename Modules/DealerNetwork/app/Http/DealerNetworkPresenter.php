<?php

namespace Modules\DealerNetwork\Http;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Modules\DealerNetwork\Models\Assignment;
use Modules\DealerNetwork\Models\Dealer;
use Modules\DealerNetwork\Models\DealerFile;
use Modules\DealerNetwork\Models\Territory;

/** API shapes of dealer network records (no file paths, no storage details). */
class DealerNetworkPresenter
{
    /** A level, tier or channel. */
    public function item(Model $item): array
    {
        return array_filter([
            'id' => $item->getKey(), 'code' => $item->code, 'name' => $item->textIn('name'), 'names' => $item->texts('name'),
            'depth' => $item->depth ?? null, 'kind' => $item->kind ?? null, 'sort_order' => $item->sort_order ?? null,
            'is_active' => $item->is_active ?? null, 'version' => $item->version,
        ], fn ($value) => $value !== null);
    }

    public function territory(Territory $territory): array
    {
        return [
            'id' => $territory->getKey(), 'level_id' => $territory->level_id, 'parent_id' => $territory->parent_id, 'code' => $territory->code,
            'name' => $territory->textIn('name'), 'names' => $territory->texts('name'), 'is_active' => $territory->is_active, 'version' => $territory->version,
        ];
    }

    /** @param  array<string, string>  $names  user id => name */
    public function assignment(Assignment $assignment, array $names): array
    {
        return ['id' => $assignment->getKey(), 'user_id' => $assignment->user_id, 'user_name' => $names[$assignment->user_id] ?? null, 'territory_id' => $assignment->territory_id];
    }

    /**
     * @param  array{tiers: array<string, Model>, territories: array<string, Territory>, channels: array<string, Model>, parents: array<string, string>}  $lookups
     * @param  array<string, bool>  $can
     */
    public function dealer(Dealer $dealer, array $lookups, array $can = []): array
    {
        $tier = $lookups['tiers'][$dealer->tier_id] ?? null;

        return [
            'id' => $dealer->getKey(), 'number' => $dealer->number, 'name' => $dealer->name, 'owner_name' => $dealer->owner_name,
            'phone' => $dealer->phone, 'email' => $dealer->email, 'address' => $dealer->address,
            'latitude_micro' => $dealer->latitude_micro, 'longitude_micro' => $dealer->longitude_micro,
            'unit_id' => $dealer->unit_id,
            'territory_id' => $dealer->territory_id, 'territory_name' => ($lookups['territories'][$dealer->territory_id] ?? null)?->textIn('name'),
            'tier_id' => $dealer->tier_id, 'tier_name' => $tier?->textIn('name'), 'tier_kind' => $tier?->kind,
            'channel_id' => $dealer->channel_id, 'channel_name' => $dealer->channel_id !== null ? ($lookups['channels'][$dealer->channel_id] ?? null)?->textIn('name') : null,
            'parent_dealer_id' => $dealer->parent_dealer_id, 'parent_dealer_name' => $dealer->parent_dealer_id !== null ? ($lookups['parents'][$dealer->parent_dealer_id] ?? null) : null,
            'outlet_class' => $dealer->outlet_class, 'registration' => $dealer->registration ?? (object) [],
            'status' => $dealer->status, 'status_reason' => $dealer->status_reason,
            'crm_contact_id' => $dealer->crm_contact_id, 'is_customer' => $dealer->acc_party_id !== null,
            'approved_at' => $dealer->approved_at?->toIso8601String(), 'note' => $dealer->note,
            'version' => $dealer->version, 'can' => (object) $can,
        ];
    }

    /** @param  array<string, string>  $names  user id => name */
    public function file(DealerFile $file, array $names): array
    {
        return [
            'id' => $file->getKey(), 'kind' => $file->kind, 'title' => $file->title, 'mime' => $file->mime, 'size_bytes' => $file->size_bytes,
            'uploaded_by' => $names[$file->uploaded_by] ?? null, 'uploaded_at' => $file->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function userNames(array $ids): array
    {
        return $ids === [] ? [] : User::query()->whereKey(array_values(array_unique($ids)))->pluck('name', 'id')->map(fn ($name) => (string) $name)->all();
    }
}
