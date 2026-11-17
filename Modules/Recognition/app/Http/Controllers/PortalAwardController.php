<?php

namespace Modules\Recognition\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Portal\PortalAccess;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Education\Directory\PortalStudents;
use Modules\Recognition\Exceptions\RecognitionException;
use Modules\Recognition\Http\RecognitionPresenter;
use Modules\Recognition\Models\Award;
use Modules\Recognition\Models\AwardType;
use Modules\Recognition\Services\Awards;
use Modules\Recognition\Services\Place;

/**
 * A person's own approved awards in the client's portal: a student's (their
 * "self" link) or, for a guardian with ?record= (the link id), the child's;
 * an employee's own (Education or HRM on). Nothing of anyone else. They may
 * agree to the award showing on the website, or take that back. Switched
 * off by the rule recognition.portal_shows_awards.
 */
class PortalAwardController extends Controller
{
    public function __construct(
        private CurrentContext $context,
        private PortalAccess $portal,
        private ModuleResolver $modules,
        private Place $place,
        private Awards $awards,
        private RecognitionPresenter $presenter,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $record = $request->validate(['record' => ['nullable', 'string', 'size:26']])['record'] ?? null;
        [$company, $people, $name] = $this->reach($record);
        if (! (bool) $this->rules->get('recognition.portal_shows_awards', $this->contexts->forOrganization($company))) {
            return response()->json(['data' => ['name' => $name, 'awards' => []]]);
        }
        $rows = $this->mine($company, $people)->orderByDesc('awarded_on')->limit(200)->get();
        $types = $this->place->query(AwardType::class, $company)->whereKey($rows->pluck('award_type_id')->filter()->unique()->values()->all())->get()->keyBy('id');

        return response()->json(['data' => [
            'name' => $name,
            'awards' => $rows->map(fn (Award $row) => $this->presenter->portal($row, $types->get((string) $row->award_type_id)))->values(),
        ]]);
    }

    /** Agree (or no longer agree) to the award showing on the website. */
    public function consent(Request $request, string $award): JsonResponse
    {
        $data = $request->validate(['record' => ['nullable', 'string', 'size:26'], 'agree' => ['required', 'boolean'], 'base_version' => ['required', 'integer', 'min:1']]);
        [$company, $people] = $this->reach($data['record'] ?? null);
        if (! (bool) $this->rules->get('recognition.portal_shows_awards', $this->contexts->forOrganization($company))) {
            throw RecognitionException::notFound('award');
        }
        $found = $this->mine($company, $people)->whereKey($award)->first() ?? throw RecognitionException::notFound('award');
        if ((int) $data['base_version'] !== $found->version) {
            throw RecognitionException::versionConflict(['version' => $found->version]);
        }
        $row = $this->awards->consent($company, $found, (bool) $data['agree'], $request->user());

        return response()->json(['data' => $this->presenter->portal($row, $row->award_type_id ? $this->place->query(AwardType::class, $company)->whereKey($row->award_type_id)->first() : null)]);
    }

    /**
     * The company and the people this portal member reaches: the student
     * (own or the child's) and, without a record, their own employee
     * record(s). The same 404 for anything else.
     *
     * @return array{0: Organization, 1: list<array{0: string, 1: string}>, 2: ?string}
     */
    private function reach(?string $record): array
    {
        if (! $this->portal->isPortal()) {
            throw RecognitionException::notFound('award');
        }
        $company = $this->place->companyOf($this->context->organization());
        $people = [];
        $name = null;
        if ($this->modules->isEnabled('education', $company)) {
            $student = app(PortalStudents::class)->resolve($record);
            if ($student !== null) {
                $people[] = ['student', (string) $student['student']['id']];
                $name = (string) $student['student']['name'];
            }
        }
        if ($record === null && $this->modules->isEnabled('hrm', $company)) {
            foreach ($this->portal->subjectIds('hrm.employee') as $id) {
                $people[] = ['employee', (string) $id];
            }
        }
        if ($people === []) {
            throw RecognitionException::notFound('award');
        }

        return [$company, $people, $name];
    }

    /** @param  list<array{0: string, 1: string}>  $people */
    private function mine(Organization $company, array $people)
    {
        return $this->place->query(Award::class, $company)->where('status', 'approved')
            ->where(function ($query) use ($people) {
                foreach ($people as [$type, $id]) {
                    $query->orWhere(fn ($query) => $query->where('recipient_type', $type)->where('recipient_id', $id));
                }
            });
    }
}
