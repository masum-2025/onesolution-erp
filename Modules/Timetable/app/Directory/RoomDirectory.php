<?php

namespace Modules\Timetable\Directory;

use App\Platform\Tenancy\Models\Organization;
use Modules\Timetable\Models\Room;
use Modules\Timetable\Services\Campus;

/**
 * Timetable's public service for other modules (exams seat papers in these
 * rooms): the rooms of campuses, read only, as plain arrays. Every lookup
 * names the institution (company) and stays inside it.
 */
class RoomDirectory
{
    public function __construct(private Campus $campus) {}

    /**
     * Active rooms of these units, by name.
     *
     * @param  list<string>  $unitIds
     * @return list<array{id: string, unit_id: string, name: string, code: string|null, kind: string, capacity: int|null}>
     */
    public function rooms(Organization $company, array $unitIds): array
    {
        return $this->campus->query(Room::class, $company)->whereIn('unit_id', $unitIds)->where('is_active', true)->orderBy('name')->limit(500)->get()
            ->map(fn (Room $room) => $this->plain($room))->values()->all();
    }

    /**
     * Rooms by id (active or not), keyed by id; ids of another institution are left out.
     *
     * @param  list<string>  $ids
     * @return array<string, array{id: string, unit_id: string, name: string, code: string|null, kind: string, capacity: int|null}>
     */
    public function find(Organization $company, array $ids): array
    {
        return $ids === [] ? [] : $this->campus->query(Room::class, $company)->whereKey($ids)->get()
            ->mapWithKeys(fn (Room $room) => [$room->getKey() => $this->plain($room)])->all();
    }

    /** @return array{id: string, unit_id: string, name: string, code: string|null, kind: string, capacity: int|null} */
    private function plain(Room $room): array
    {
        return ['id' => $room->getKey(), 'unit_id' => $room->unit_id, 'name' => (string) $room->name, 'code' => $room->code, 'kind' => $room->kind, 'capacity' => $room->capacity];
    }
}
