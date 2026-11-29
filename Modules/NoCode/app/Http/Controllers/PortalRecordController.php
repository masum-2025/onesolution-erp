<?php

namespace Modules\NoCode\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Modules\Generator\ModuleTextWriter;
use App\Platform\Modules\Generator\ModuleWriter;
use App\Platform\Portal\PortalAccess;
use App\Platform\Portal\PortalSubject;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Context\CurrentContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\NoCode\Exceptions\NoCodeException;
use Modules\NoCode\Models\Record;
use Modules\NoCode\Models\Value;
use Modules\NoCode\Runtime\PortalKinds;
use Modules\NoCode\Runtime\Records;
use Modules\NoCode\Runtime\RecordSubjects;
use Modules\NoCode\Runtime\Workspace;

/**
 * A person's own record of a no-code app in the company's portal (VB-5d-2),
 * like a generated module's Portal{Class}Controller: portal members only,
 * only the records the company linked to them (still in a shown state),
 * read only, only the fields the blueprint lists. Another record, a staff
 * member, an app off or a version without the block: the same 404.
 */
class PortalRecordController extends Controller
{
    public function __construct(
        private PortalKinds $kinds,
        private Records $records,
        private PortalAccess $portal,
        private CurrentContext $context,
    ) {}

    /** The record's details, and what the page needs to draw it (only this entity and its child kinds). */
    public function show(string $app, string $entity, string $subject): JsonResponse
    {
        [$found, $workspace, $provider] = $this->subject($app, $entity, $subject);
        $children = $workspace->entity['blocks']['portal']['children'];
        $shown = [$workspace->entityName() => []];
        foreach ($children as $child) {
            $shown[$child['entity']] = $child['details'];
        }
        $schema = (new ModuleWriter($workspace->definition))->screenSchema();
        $schema['entities'] = array_values(array_map(function (array $meta) use ($shown) {
            $meta['fields'] = array_values(array_filter($meta['fields'], fn (array $field) => in_array($field['name'], $shown[$meta['name']], true)));

            return $meta;
        }, array_filter($schema['entities'], fn (array $meta) => array_key_exists($meta['name'], $shown))));

        return response()->json(['data' => [
            'organization' => $this->context->organization()->displayName(),
            'subject' => ['id' => $found->id, 'name' => $found->name, 'details' => array_values($provider->details($found))],
            'children' => array_map(fn (array $child) => $child['entity'], $children),
            'schema' => $schema,
            'texts' => (object) array_map(fn (string $locale) => json_decode((new ModuleTextWriter($workspace->definition))->json($locale), true), ['en' => 'en', 'bn' => 'bn']),
        ]]);
    }

    /** One child kind's records of the person's record, newest first, in pages, only the listed fields. */
    public function children(Request $request, string $app, string $entity, string $subject, string $child): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        [$found, $workspace] = $this->subject($app, $entity, $subject);
        $entities = $workspace->definition->entities();
        $shown = null;
        foreach ($workspace->entity['blocks']['portal']['children'] as $option) {
            if (str_replace('_', '-', $entities[$option['entity']]['plural_name']) === $child) {
                $shown = $option;
            }
        }
        if ($shown === null) {
            throw NoCodeException::recordNotFound();
        }
        $kind = $workspace->with($entities[$shown['entity']]);
        $via = $this->records->store(Value::class, $workspace->company)->where('app_key', $kind->app())
            ->where('entity', $kind->entityName())->where('field', $shown['via'])->where('text_value', $found->id)->select('record_id');
        $page = $this->records->query($kind)->whereIn('id', $via)
            ->when($shown['states'] !== null, fn ($query) => $query->whereIn('status', $shown['states']))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(PerPage::from($request, 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (Record $record) => $this->row($kind, $shown['details'], $record))->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /**
     * The linked record, found again at the portal's unit and below (in a shown state).
     *
     * @return array{0: PortalSubject, 1: Workspace, 2: RecordSubjects}
     */
    private function subject(string $app, string $path, string $id): array
    {
        if (! $this->portal->isPortal()) {
            throw NoCodeException::recordNotFound();
        }
        $organization = $this->context->organization();
        foreach ($this->kinds->providers() as $provider) {
            if ($provider->app !== $app || ! in_array($id, $this->portal->subjectIds($provider->key()), true)) {
                continue;
            }
            // The version the company runs decides the entity's address.
            $workspace = $provider->workspace($organization);
            if ($workspace !== null && str_replace('_', '-', $workspace->entity['plural_name']) === $path) {
                $found = $provider->find($organization, $id) ?? throw NoCodeException::recordNotFound();

                return [$found, $workspace, $provider];
            }
        }

        throw NoCodeException::recordNotFound();
    }

    /**
     * @param  list<string>  $details
     * @return array<string, mixed> Only the fields the blueprint shows in the portal.
     */
    private function row(Workspace $kind, array $details, Record $record): array
    {
        $row = ['id' => $record->getKey()];
        if ($kind->entity['blocks']['numbering'] !== null) {
            $row['number'] = $record->number;
        }
        if ($kind->entity['blocks']['workflow'] !== null) {
            $row['status'] = $record->status;
        }
        $money = false;
        foreach ($details as $name) {
            $field = $kind->fields()[$name];
            $value = $record->data[$field['column']] ?? null;
            $row[$field['column']] = $field['type'] === 'translatable' && $value !== null ? (object) $value : $value;
            $money = $money || $field['type'] === 'money';
        }
        if ($money) {
            $row['currency'] = $record->currency;
        }

        return $row;
    }
}
