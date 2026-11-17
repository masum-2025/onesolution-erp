<?php

namespace Modules\Calendar\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Exceptions\CalendarException;
use Modules\Calendar\Models\Event;

/**
 * The calendar's own events: written by who manages the calendar at a unit
 * (a campus's events from the campus, the whole company's from the company),
 * read by staff of that unit, and by families when the event is for them
 * (and their child's class). A picture is private, behind a short signed
 * link. A resent create with the same op_id answers with the event it made.
 */
class Events
{
    /** Minutes a signed picture link works. */
    private const LINK_MINUTES = 60;

    public const PICTURE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(
        private Place $place,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** Events staff see at a unit: the whole company's and those of the unit and the units below it. @return Builder<Event> */
    public function visible(Organization $company, Organization $unit): Builder
    {
        $units = $this->place->subtreeIds($unit);

        return $this->place->query(Event::class, $company)->where(fn ($query) => $query->whereNull('unit_id')->orWhereIn('unit_id', $units));
    }

    /**
     * Create (event null) or change an event.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Organization $company, Organization $unit, ?Event $event, array $data, User $actor): Event
    {
        if ($event === null && ($data['op_id'] ?? null) !== null) {
            $again = $this->place->query(Event::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        if ($event !== null && $event->version !== (int) $data['base_version']) {
            throw CalendarException::versionConflict(['version' => $event->version, 'updated_at' => $event->updated_at?->toIso8601String()]);
        }
        $unitId = array_key_exists('unit_id', $data) ? $data['unit_id'] : ($event?->unit_id ?? ($unit->getKey() === $company->getKey() ? null : $unit->getKey()));
        if ($unitId !== null && ! in_array($unitId, $this->place->subtreeIds($unit), true)) {
            throw ValidationException::withMessages(['unit_id' => __('calendar::calendar.validation.unit')]);
        }
        if ($unitId === null && $unit->getKey() !== $company->getKey()) {
            // From a campus, an event is that campus's; the whole company's is written from the company.
            $unitId = $unit->getKey();
        }

        return $this->place->transaction($company, function () use ($company, $event, $data, $actor, $unitId) {
            $row = $event ?? $this->place->query(Event::class, $company)->make([
                'organization_id' => $company->getKey(), 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            $row->fill([
                'unit_id' => $unitId,
                ...array_intersect_key($data, array_flip(['place', 'starts_on', 'starts_at', 'ends_at', 'kind', 'audience', 'show_on_website'])),
            ]);
            if (array_key_exists('starts_on', $data) || array_key_exists('ends_on', $data)) {
                $row->ends_on = $data['ends_on'] ?? $data['starts_on'] ?? $row->starts_on;
            }
            if (array_key_exists('level_ids', $data)) {
                $row->level_ids = ($data['level_ids'] ?? []) === [] ? null : array_values(array_unique($data['level_ids']));
            }
            if (array_key_exists('place', $data)) {
                $row->place = trim((string) $data['place']) ?: null;
            }
            foreach (['title', 'description'] as $field) {
                if (array_key_exists($field, $data)) {
                    $row->putTexts($field, array_filter((array) $data[$field], fn ($text) => is_string($text) && trim($text) !== ''));
                }
            }
            // No start time: all day (an end time alone means nothing).
            if ($row->starts_at === null) {
                $row->ends_at = null;
            }
            $row->version = $row->exists ? $row->version + 1 : 1;
            $row->save();

            return $row;
        });
    }

    public function delete(Organization $company, Event $event, User $actor): void
    {
        $this->audit->record('calendar.event_deleted', $event, old: [
            'title' => $event->texts('title'), 'starts_on' => $event->starts_on->toDateString(), 'ends_on' => $event->ends_on->toDateString(),
        ], actor: $actor, organizationId: $company->getKey());
        $path = $event->picture_path;
        $event->delete();
        if ($path !== null) {
            Storage::disk('local')->delete($path);
        }
    }

    /** Put (or replace) the event's picture: a JPG, PNG or WebP by content, up to calendar.max_picture_kb. */
    public function setPicture(Organization $company, Organization $unit, Event $event, UploadedFile $upload): Event
    {
        $maxKb = (int) $this->rules->get('calendar.max_picture_kb', $this->contexts->forOrganization($unit));
        if ($upload->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['picture' => __('calendar::calendar.validation.picture_size', ['max' => max(1, intdiv($maxKb, 1024))])]);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getRealPath());
        if (! isset(self::PICTURE_TYPES[$mime])) {
            throw CalendarException::badPicture();
        }
        $path = (string) $upload->storeAs('calendar/'.$company->getKey(), Str::ulid().'.'.self::PICTURE_TYPES[$mime], 'local');
        $old = $event->picture_path;
        $event->update(['picture_path' => $path, 'picture_mime' => $mime, 'version' => $event->version + 1]);
        if ($old !== null) {
            Storage::disk('local')->delete($old);
        }

        return $event;
    }

    public function removePicture(Event $event): Event
    {
        if ($event->picture_path !== null) {
            Storage::disk('local')->delete($event->picture_path);
            $event->update(['picture_path' => null, 'picture_mime' => null, 'version' => $event->version + 1]);
        }

        return $event;
    }

    /** A short signed link to the picture (made only after the person's access was checked). */
    public function pictureLink(Event $event): ?string
    {
        return $event->picture_path === null ? null : URL::temporarySignedRoute('calendar.pictures.show', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $event->organization_id, 'event' => $event->getKey(),
        ], absolute: false);
    }
}
