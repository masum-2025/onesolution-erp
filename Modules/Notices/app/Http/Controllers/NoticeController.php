<?php

namespace Modules\Notices\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Platform\Notifications\Services\SmsSender;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Support\Http\PerPage;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Notices\Exceptions\NoticeException;
use Modules\Notices\Http\NoticePresenter;
use Modules\Notices\Http\Requests\NoticeRequest;
use Modules\Notices\Models\Notice;
use Modules\Notices\Models\Recipient;
use Modules\Notices\Models\Template;
use Modules\Notices\Services\Audience;
use Modules\Notices\Services\Fields;
use Modules\Notices\Services\Notices;
use Modules\Notices\Services\Place;

/**
 * Notices of a unit and the units below it. Writing and sending need
 * notices.send; reaching staff, roles or chosen people needs
 * notices.send_all (checked in Audience). Without notices.view or
 * notices.send_all a sender sees only their own notices.
 */
class NoticeController extends Controller
{
    use FindsVisibleOrganizations;

    public function __construct(
        private Place $place,
        private Notices $notices,
        private Audience $audience,
        private SmsSender $sms,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private NoticePresenter $presenter,
    ) {}

    /** What the form needs: channels, fields, who can be reached, the SMS rules, templates. */
    public function setup(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->authorizeAny($unit, ['notices.view', 'notices.send']);
        $data = $request->validate(['session_id' => ['nullable', 'string', 'size:26']]);
        $context = $this->contexts->forOrganization($unit);
        $templates = $this->place->query(Template::class, $company)->where('is_active', true)->orderBy('created_at')->get();

        return response()->json(['data' => [
            'channels' => Notice::CHANNELS,
            'fields' => Fields::ALL,
            'personal_fields' => Fields::PERSONAL,
            'audience' => $this->audience->options($company, $unit, $request->user(), $data['session_id'] ?? null),
            'sms' => [
                'enabled' => $this->sms->enabled($company->partner),
                'daily_limit' => (int) $this->rules->get('notices.sms_daily_limit', $context),
                'used_today' => $this->notices->smsUsedToday($company),
                'price_minor' => (int) $this->rules->get('notices.sms_price_minor', $context),
                'currency' => $this->place->currency($company),
                'quiet_hours' => $this->rules->get('notices.quiet_hours', $context),
            ],
            'templates' => $templates->map(fn (Template $template) => $this->presenter->template($template))->values(),
        ]]);
    }

    public function index(Request $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->authorizeAny($unit, ['notices.view', 'notices.send']);
        $filters = $request->validate(['status' => ['nullable', 'in:draft,scheduled,sending,sent,cancelled'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1']]);
        $page = $this->visible($company, $unit, $request->user())
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(PerPage::from($request, 30));
        $reads = $this->reads($company, $page->getCollection()->modelKeys());

        return response()->json([
            'data' => $page->getCollection()->map(fn (Notice $notice) => $this->presenter->notice($notice, $reads[$notice->getKey()] ?? ['read' => 0, 'acknowledged' => 0]))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $organization, string $notice): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->authorizeAny($unit, ['notices.view', 'notices.send']);
        $found = $this->find($company, $unit, $request->user(), $notice);

        return response()->json(['data' => $this->presenter->notice($found, $this->reads($company, [$found->getKey()])[$found->getKey()] ?? ['read' => 0, 'acknowledged' => 0])]);
    }

    public function store(NoticeRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('notices.send', $unit);
        $notice = $this->notices->save($company, $unit, null, $request->noticeData(), $request->user());

        return response()->json(['data' => $this->presenter->notice($notice)], 201);
    }

    public function update(NoticeRequest $request, string $organization, string $notice): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('notices.send', $unit);
        $found = $this->find($company, $unit, $request->user(), $notice, own: true);
        $saved = $this->notices->save($company, Organization::query()->findOrFail($found->unit_id), $found, $request->noticeData(), $request->user());

        return response()->json(['data' => $this->presenter->notice($saved)]);
    }

    public function destroy(Request $request, string $organization, string $notice): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('notices.send', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $this->notices->remove($company, $this->find($company, $unit, $request->user(), $notice, own: true), (int) $data['base_version']);

        return response()->json(['data' => null, 'message' => __('notices::notices.removed')]);
    }

    /** People, SMS parts, cost and today's SMS left: shown before "Send". */
    public function estimate(Request $request, string $organization, string $notice): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('notices.send', $unit);
        $found = $this->find($company, $unit, $request->user(), $notice, own: true);

        return response()->json(['data' => $this->notices->estimate($company, Organization::query()->findOrFail($found->unit_id), $found)]);
    }

    public function send(Request $request, string $organization, string $notice): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('notices.send', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $found = $this->find($company, $unit, $request->user(), $notice, own: true);
        $sent = $this->notices->send($company, Organization::query()->findOrFail($found->unit_id), $found, (int) $data['base_version'], $request->user());

        return response()->json([
            'data' => $this->presenter->notice($sent),
            'message' => __($sent->status === Notice::SCHEDULED ? 'notices::notices.scheduled' : 'notices::notices.sending'),
        ]);
    }

    public function cancel(Request $request, string $organization, string $notice): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('notices.send', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $cancelled = $this->notices->cancel($company, $this->find($company, $unit, $request->user(), $notice, own: true), (int) $data['base_version'], $request->user());

        return response()->json(['data' => $this->presenter->notice($cancelled), 'message' => __('notices::notices.cancelled')]);
    }

    /** Who it went to, with read and acknowledged times (unread first when asked). */
    public function recipients(Request $request, string $organization, string $notice): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        $this->authorizeAny($unit, ['notices.view', 'notices.send']);
        $filters = $request->validate(['state' => ['nullable', 'in:read,unread,acknowledged,not_acknowledged'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1']]);
        $found = $this->find($company, $unit, $request->user(), $notice);
        $page = $this->place->query(Recipient::class, $company)->where('notice_id', $found->getKey())
            ->when(($filters['state'] ?? null) === 'read', fn ($query) => $query->whereNotNull('read_at'))
            ->when(($filters['state'] ?? null) === 'unread', fn ($query) => $query->where('on_board', true)->whereNull('read_at'))
            ->when(($filters['state'] ?? null) === 'acknowledged', fn ($query) => $query->whereNotNull('acknowledged_at'))
            ->when(($filters['state'] ?? null) === 'not_acknowledged', fn ($query) => $query->where('on_board', true)->whereNull('acknowledged_at'))
            ->orderBy('name')->orderBy('id')
            ->paginate(PerPage::from($request, 100));

        return response()->json([
            'data' => $page->getCollection()->map(fn (Recipient $recipient) => $this->presenter->recipient($recipient))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** @return array{0: Organization, 1: Organization} */
    private function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, $this->place->companyOf($unit)];
    }

    /** @param  list<string>  $permissions */
    private function authorizeAny(Organization $unit, array $permissions): void
    {
        if (! Gate::any($permissions, $unit)) {
            throw new AuthorizationException;
        }
    }

    /** Notices of the unit and below; only one's own without notices.view or notices.send_all. */
    private function visible(Organization $company, Organization $unit, User $user)
    {
        $all = Gate::any(['notices.view', 'notices.send_all'], $unit);

        return $this->place->query(Notice::class, $company)->whereIn('unit_id', $this->place->subtreeIds($unit))
            ->when(! $all, fn ($query) => $query->where('created_by', $user->getKey()));
    }

    /** One notice in reach; changing it needs notices.send_all unless it is one's own. */
    private function find(Organization $company, Organization $unit, User $user, string $id, bool $own = false): Notice
    {
        /** @var Notice|null $notice */
        $notice = $this->visible($company, $unit, $user)->whereKey($id)->first();
        if ($notice === null || ($own && $notice->created_by !== $user->getKey() && ! Gate::allows('notices.send_all', $unit))) {
            throw NoticeException::notFound('notice');
        }

        return $notice;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{read: int, acknowledged: int}>
     */
    private function reads(Organization $company, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $read = $this->place->query(Recipient::class, $company)->whereIn('notice_id', $ids)->whereNotNull('read_at')->get(['notice_id'])->countBy('notice_id');
        $acknowledged = $this->place->query(Recipient::class, $company)->whereIn('notice_id', $ids)->whereNotNull('acknowledged_at')->get(['notice_id'])->countBy('notice_id');

        return collect($ids)->mapWithKeys(fn (string $id) => [$id => ['read' => (int) ($read[$id] ?? 0), 'acknowledged' => (int) ($acknowledged[$id] ?? 0)]])->all();
    }
}
