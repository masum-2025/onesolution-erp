<?php

namespace Modules\Timetable\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\Education\Directory\AcademicDirectory;
use Modules\Timetable\Models\Room;

/**
 * Names people read in clash messages, in the reader's language: a subject,
 * a teacher, a room, a section with its class ("Class 6 A"), a day and a
 * time. Looked up once per request.
 */
class Names
{
    /** Days in week order (the rule timetable.working_days picks from these). */
    public const DAYS = ['sat', 'sun', 'mon', 'tue', 'wed', 'thu', 'fri'];

    /** @var array<string, string> */
    private array $cache = [];

    public function __construct(private AcademicDirectory $academic, private Campus $campus) {}

    /** A name kept in several languages, in the reader's (else English, else any). */
    public static function pick(mixed $texts): string
    {
        if (! is_array($texts)) {
            return (string) $texts;
        }

        return (string) ($texts[app()->getLocale()] ?? $texts['en'] ?? (array_values($texts)[0] ?? ''));
    }

    public function subject(Organization $company, string $id): string
    {
        return $this->cache["subject:{$id}"] ??= self::pick($this->academic->subjects($company, [$id])[$id]['name'] ?? '');
    }

    public function teacher(Organization $company, string $id): string
    {
        return $this->cache["teacher:{$id}"] ??= (string) ($this->academic->teacherNames($company, [$id])[$id] ?? '');
    }

    public function room(Organization $company, string $id): string
    {
        return $this->cache["room:{$id}"] ??= (string) ($this->campus->query(Room::class, $company)->whereKey($id)->value('name') ?? '');
    }

    public function section(Organization $company, string $id): string
    {
        if (! isset($this->cache["section:{$id}"])) {
            $section = $this->academic->section($company, $id);
            $level = $section === null ? null : $this->academic->level($company, $section['level_id']);
            $this->cache["section:{$id}"] = trim(self::pick($level['name'] ?? '').' '.($section['name'] ?? ''));
        }

        return $this->cache["section:{$id}"];
    }

    public function day(string $day): string
    {
        return __("timetable::timetable.days.{$day}");
    }

    public function time(string $from, string $to): string
    {
        return "{$from}–{$to}";
    }
}
