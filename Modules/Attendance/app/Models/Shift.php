<?php

namespace Modules\Attendance\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Working hours of a company: start and end in minutes after midnight (an
 * end at or before the start is the next day: a night shift) and the unpaid
 * break. A split shift has a second part later the same day and no other
 * break (the time between is unpaid). Switched off, never deleted, once used.
 */
#[Fillable(['organization_id', 'code', 'start_minute', 'end_minute', 'second_start_minute', 'second_end_minute', 'break_minutes', 'is_active', 'version'])]
class Shift extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $table = 'att_shifts';

    /** @var list<string> */
    public array $translatable = ['name'];

    protected function casts(): array
    {
        return ['start_minute' => 'integer', 'end_minute' => 'integer', 'second_start_minute' => 'integer', 'second_end_minute' => 'integer', 'break_minutes' => 'integer', 'is_active' => 'boolean', 'version' => 'integer'];
    }

    public function split(): bool
    {
        return $this->second_start_minute !== null && $this->second_end_minute !== null;
    }

    /**
     * Start and end of each part in minutes after the day's midnight; a time
     * at or before the one it follows is on the next day (1440 and more).
     *
     * @return list<array{0: int, 1: int}>
     */
    public function parts(): array
    {
        $after = fn (int $minute, int $previous) => $minute > $previous ? $minute : $minute + 1440 * (intdiv($previous - $minute, 1440) + 1);
        $end = $after($this->end_minute, $this->start_minute);
        if (! $this->split()) {
            return [[$this->start_minute, $end]];
        }
        $start = $after($this->second_start_minute, $end);

        return [[$this->start_minute, $end], [$start, $after($this->second_end_minute, $start)]];
    }

    /** Minutes after the day's midnight at which the last part ends. */
    public function endsAt(): int
    {
        $parts = $this->parts();

        return $parts[count($parts) - 1][1];
    }

    public function overnight(): bool
    {
        return $this->endsAt() >= 1440;
    }

    /** Minutes from start to end (across midnight for a night shift), without the time between two parts. */
    public function lengthMinutes(): int
    {
        return array_sum(array_map(fn (array $part) => $part[1] - $part[0], $this->parts()));
    }

    /** Minutes the shift expects to be worked: its length less the break. */
    public function expectedMinutes(): int
    {
        return max(0, $this->lengthMinutes() - $this->break_minutes);
    }
}
