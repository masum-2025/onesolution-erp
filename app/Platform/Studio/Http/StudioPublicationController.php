<?php

namespace App\Platform\Studio\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Billing\Http\Requests\EmptyRequest;
use App\Platform\Partners\Http\Controllers\Concerns\PartnerConsole;
use App\Platform\Studio\Exceptions\StudioException;
use App\Platform\Studio\Http\Requests\PublicationNoteRequest;
use App\Platform\Studio\Http\Requests\PublishBlueprintRequest;
use App\Platform\Studio\Models\StudioBlueprint;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Studio\Services\Publications;
use App\Platform\Studio\Services\StudioAccess;
use App\Platform\Tenancy\Enums\PartnerUserRole;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Partner console: publishing Studio blueprints as no-code apps (VB-5a),
 * the owners of the house partner or (VB-6c) of a partner whose agreement
 * has the Studio, for its own clients. One owner sends a version, another
 * of the same partner (or a house owner) approves or rejects it; an approved version can be retired (no new
 * installs). The partner comes from the context, never from the request.
 */
class StudioPublicationController extends Controller
{
    use PartnerConsole;

    public function __construct(private Publications $publications) {}

    public function index(Request $request): JsonResponse
    {
        $this->guard();
        $filters = $request->validate([
            'key' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]{1,30}$/'],
            'status' => ['nullable', 'in:pending,approved,rejected,retired'],
            // VB-6c: the house also sees what partners send (to approve for a partner with one owner, or to retire).
            'scope' => ['nullable', 'in:own,partners'],
        ]);
        $partners = ($filters['scope'] ?? 'own') === 'partners';
        if ($partners && ! $this->partner()->is_house) {
            throw StudioException::notHouse();
        }
        $rows = StudioPublication::query()
            ->when($partners, fn ($query) => $query->where('partner_id', '!=', $this->partner()->getKey()), fn ($query) => $query->where('partner_id', $this->partner()->getKey()))
            ->when($filters['key'] ?? null, fn ($query, $key) => $query->where('key', $key))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('version')->limit(200)->get();
        $people = User::query()->whereKey($rows->pluck('submitted_by')->merge($rows->pluck('decided_by'))->merge($rows->pluck('retired_by'))->filter()->unique()->all())
            ->pluck('name', 'id');

        $names = $partners ? Partner::query()->whereKey($rows->pluck('partner_id')->unique()->all())->pluck('name', 'id')->all() : [];

        return response()->json(['data' => $rows->map(fn (StudioPublication $row) => [
            ...$this->payload($row, $request->user(), $people->all()),
            'partner' => $partners ? ($names[$row->partner_id] ?? null) : null,
        ])->values()]);
    }

    /** Sends the draft as the editor shows it; refused with its problems when it cannot run as an app. */
    public function store(PublishBlueprintRequest $request, string $blueprint): JsonResponse
    {
        $this->guard();
        $draft = StudioBlueprint::query()->where('partner_id', $this->partner()->getKey())->whereKey($blueprint)->first()
            ?? throw StudioException::notFound();
        if ($draft->version !== (int) $request->validated('base_version')) {
            throw StudioException::changedMeanwhile();
        }
        $publication = $this->publications->submit($draft, $request->user(), $request->validated('note'));

        return response()->json(['data' => $this->payload($publication, $request->user()), 'message' => __('studio.messages.publication_sent')], 201);
    }

    public function approve(EmptyRequest $request, string $publication): JsonResponse
    {
        $this->guard();
        $approved = $this->publications->approve($this->find($publication), $request->user());

        return response()->json(['data' => $this->payload($approved, $request->user()), 'message' => __('studio.messages.publication_approved')]);
    }

    public function reject(PublicationNoteRequest $request, string $publication): JsonResponse
    {
        $this->guard();
        $rejected = $this->publications->reject($this->find($publication), $request->user(), (string) $request->validated('note'));

        return response()->json(['data' => $this->payload($rejected, $request->user()), 'message' => __('studio.messages.publication_rejected')]);
    }

    public function retire(PublicationNoteRequest $request, string $publication): JsonResponse
    {
        $this->guard();
        $retired = $this->publications->retire($this->find($publication), $request->user(), (string) $request->validated('note'));

        return response()->json(['data' => $this->payload($retired, $request->user()), 'message' => __('studio.messages.publication_retired')]);
    }

    /** Owners of the house partner, or of a partner whose agreement has the Studio (VB-6c). */
    private function guard(): void
    {
        if (! StudioAccess::allowed($this->partner())) {
            throw StudioException::studioOff();
        }
        $this->requireRole(PartnerUserRole::Owner);
    }

    /** A partner reaches its own versions; the house reaches every partner's (the backstop). */
    private function find(string $id): StudioPublication
    {
        return StudioPublication::query()->whereKey($id)
            ->when(! $this->partner()->is_house, fn ($query) => $query->where('partner_id', $this->partner()->getKey()))
            ->first() ?? throw StudioException::publicationNotFound();
    }

    /**
     * @param  array<string, string>  $people
     * @return array<string, mixed>
     */
    private function payload(StudioPublication $row, User $viewer, array $people = []): array
    {
        $entities = (array) ($row->blueprint['entities'] ?? []);

        return [
            'id' => $row->id,
            'blueprint_id' => $row->blueprint_id,
            'key' => $row->key,
            'version' => $row->version,
            'name' => $row->name,
            'status' => $row->status,
            'entities' => count($entities),
            'sha256' => $row->sha256,
            'note' => $row->note,
            'decision_note' => $row->decision_note,
            'submitted_by' => $people[$row->submitted_by] ?? null,
            'decided_by' => $row->decided_by ? ($people[$row->decided_by] ?? null) : null,
            'retired_by' => $row->retired_by ? ($people[$row->retired_by] ?? null) : null,
            'mine' => $row->submitted_by === $viewer->getKey(),
            // Maker-checker: the sender may withdraw (reject) but never approve.
            'can_approve' => $row->status === StudioPublication::PENDING && $row->submitted_by !== $viewer->getKey(),
            'created_at' => $row->created_at?->toIso8601String(),
            'decided_at' => $row->decided_at?->toIso8601String(),
            'retired_at' => $row->retired_at?->toIso8601String(),
        ];
    }
}
