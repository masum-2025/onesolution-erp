<?php

namespace Modules\NoCode\Runtime;

use App\Platform\Portal\Contracts\PortalSubjectPage;
use App\Platform\Portal\Contracts\PortalSubjectProvider;
use App\Platform\Portal\PortalSubject;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Support\MoneyText;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Modules\NoCode\Exceptions\NoCodeException;
use Modules\NoCode\Models\Record;

/**
 * One portal entity of a no-code app as a portal record kind (VB-5d-2),
 * "{app}.{entity}", like a generated module's {Class}Subjects: a client
 * links a person to their own record, and the person sees that record only,
 * with only the blueprint's fields, in the states it lists. Every lookup
 * opens the app for the given unit (installed and on, the version the
 * company runs, that version's portal block) and stays in the unit and the
 * units below it; a group has none.
 */
class RecordSubjects implements PortalSubjectPage, PortalSubjectProvider
{
    public function __construct(
        private Apps $apps,
        private Records $records,
        private RuntimeApps $runtime,
        public readonly string $app,
        public readonly string $entity,
    ) {}

    public function key(): string
    {
        return "{$this->app}.{$this->entity}";
    }

    public function label(?string $locale = null): string
    {
        return __("{$this->app}::portal.{$this->entity}.label", [], $locale);
    }

    /** The relations of the version the newest approval names (a company's own version may only add). */
    public function relations(): array
    {
        return $this->block()['relations'] ?? ['self'];
    }

    public function find(Organization $organization, string $id): ?PortalSubject
    {
        $workspace = $this->workspace($organization);
        $record = $workspace === null ? null : $this->shown($workspace)->whereKey($id)->first();

        return $record === null ? null : $this->subject($record);
    }

    public function search(Organization $organization, string $term, int $limit = 20): array
    {
        $workspace = $this->workspace($organization);
        if ($workspace === null) {
            return [];
        }
        $query = $this->shown($workspace, $this->records->search($workspace, ['q' => $term]));
        // Without search fields, an empty search lists the newest records and a term finds none.
        if (trim($term) !== '' && $workspace->entity['search'] === []) {
            $query->where(fn (Builder $match) => $match->where('number', $term)->orWhere('title', 'like', '%'.addcslashes($term, '%_\\').'%'));
        }

        return $query->limit($limit)->get()->map(fn (Record $record) => $this->subject($record))->all();
    }

    public function details(PortalSubject $subject, ?string $locale = null): array
    {
        $unit = Organization::query()->findOrFail($subject->organizationId);
        $workspace = $this->workspace($unit);
        $record = $workspace === null ? null : $this->shown($workspace)->whereKey($subject->id)->first();
        if ($record === null) {
            return [];
        }
        $text = "{$this->app}::portal.{$this->entity}";
        $label = fn (string $field) => __("{$text}.fields.{$field}", [], $locale);
        $details = [];
        if ($workspace->entity['blocks']['numbering'] !== null) {
            $details['number'] = ['label' => $label('number'), 'value' => $record->number];
        }
        foreach ($workspace->entity['blocks']['portal']['details'] as $name) {
            $field = $workspace->fields()[$name];
            $value = $record->data[$field['column']] ?? null;
            $details[$name] = ['label' => $label($name), 'value' => $value === null ? null : match ($field['type']) {
                'translatable' => (string) (((array) $value)[$locale ?? app()->getLocale()] ?? ((array) $value)['en'] ?? reset($value)),
                'boolean' => __("{$this->app}::portal.".($value ? 'yes' : 'no'), [], $locale),
                'enum' => __("{$text}.options.{$name}.{$value}", [], $locale),
                'money' => $record->currency === null ? (string) $value : MoneyText::shown((int) $value, (string) $record->currency, $locale ?? app()->getLocale()),
                'quantity' => self::quantity((int) $value),
                'integer' => (int) $value,
                default => (string) $value,
            }];
        }
        if ($workspace->entity['blocks']['workflow'] !== null && $record->status !== null) {
            $details['status'] = ['label' => $label('status'), 'value' => __("{$text}.states.{$record->status}", [], $locale)];
        }

        return $details;
    }

    /** With child records shown, the portal home opens the no-code portal page. */
    public function portalPath(PortalSubject $subject): ?string
    {
        if (($this->block()['children'] ?? []) === []) {
            return null;
        }
        $unit = Organization::query()->find($subject->organizationId);
        $workspace = $unit === null ? null : $this->workspace($unit);

        return $workspace === null || $workspace->entity['blocks']['portal']['children'] === [] ? null
            : "/portal/no-code/{$this->app}/".str_replace('_', '-', $workspace->entity['plural_name'])."/{$subject->id}";
    }

    /**
     * The app opened for the unit with this entity, when the version the company runs keeps it in the
     * portal; null for a group, an app not installed or off, or a version without the block.
     */
    public function workspace(Organization $unit): ?Workspace
    {
        try {
            $workspace = $this->apps->open($unit, $this->app);
        } catch (NoCodeException|TenancyException) {
            return null;
        }
        $entity = $workspace->definition->entities()[$this->entity] ?? null;

        return ($entity['blocks']['portal'] ?? null) === null ? null : $workspace->with($entity);
    }

    /**
     * The entity's records at the unit and below, in the states the portal shows.
     *
     * @param  Builder<Record>|null  $query
     * @return Builder<Record>
     */
    public function shown(Workspace $workspace, ?Builder $query = null): Builder
    {
        $states = $workspace->entity['blocks']['portal']['states'];

        return ($query ?? $this->records->query($workspace)->orderByDesc('created_at')->orderByDesc('id'))
            ->when($states !== null, fn (Builder $inner) => $inner->whereIn('status', $states));
    }

    /** @return array<string, mixed>|null The portal block of the app's newest approved version. */
    private function block(): ?array
    {
        $app = $this->runtime->all()[$this->app] ?? null;

        return $app === null ? null : ($app['definition']->entities()[$this->entity]['blocks']['portal'] ?? null);
    }

    private function subject(Record $record): PortalSubject
    {
        return new PortalSubject($this->key(), (string) $record->getKey(), (string) $record->unit_id, (string) ($record->title ?? $record->number ?? $record->getKey()));
    }

    /** Thousandths as people write them: 2500 -> "2.5". */
    private static function quantity(int $milli): string
    {
        $fraction = rtrim(str_pad((string) (abs($milli) % 1000), 3, '0', STR_PAD_LEFT), '0');

        return ($milli < 0 ? '-' : '').intdiv(abs($milli), 1000).($fraction === '' ? '' : '.'.$fraction);
    }
}
