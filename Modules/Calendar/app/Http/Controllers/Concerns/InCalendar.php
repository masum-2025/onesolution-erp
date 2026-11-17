<?php

namespace Modules\Calendar\Http\Controllers\Concerns;

use App\Platform\Support\Digits;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Modules\Calendar\Services\Place;
use Modules\Calendar\Services\Sources;
use Modules\Education\Directory\AcademicDirectory;

/**
 * The unit and company of a request, the days asked for, and the class and
 * subject names exam items need (from Education when it is on).
 *
 * @property Place $place
 * @property Sources $sources
 */
trait InCalendar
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
     * From and to (this month when not given), typed with Bangla digits or not.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function span(Request $request, Organization $company): array
    {
        $data = validator(
            ['from' => Digits::latin((string) $request->query('from', '')), 'to' => Digits::latin((string) $request->query('to', ''))],
            ['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']],
        )->validate();
        $today = $this->place->today($company);
        $from = ($data['from'] ?? '') !== '' ? CarbonImmutable::parse($data['from'], 'UTC') : $today->startOfMonth();
        $to = ($data['to'] ?? '') !== '' ? CarbonImmutable::parse($data['to'], 'UTC') : $from->endOfMonth()->startOfDay();

        return [$from, $to];
    }

    /**
     * Class and subject names of exam items (empty with Education off).
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function names(Organization $company, array $items): array
    {
        if (! $this->sources->education($company)) {
            return ['levels' => (object) [], 'subjects' => (object) []];
        }
        $academic = app(AcademicDirectory::class);
        $exams = array_values(array_filter($items, fn (array $item) => $item['source'] === 'exam'));
        $levels = collect($academic->levels($company))->keyBy('id');

        return [
            'levels' => (object) collect(array_unique(array_merge(array_column($exams, 'level_id'), ...array_map(fn (array $item) => $item['level_ids'] ?? [], $items))))
                ->filter(fn ($id) => isset($levels[$id]))->mapWithKeys(fn ($id) => [$id => ['name' => $levels[$id]['name']]])->all(),
            'subjects' => (object) collect($academic->subjects($company, array_values(array_unique(array_column($exams, 'subject_id')))))
                ->map(fn (array $subject) => ['code' => $subject['code'], 'name' => $subject['name']])->all(),
        ];
    }
}
