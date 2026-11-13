<?php

namespace Modules\Education\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use App\Platform\Tenancy\Services\OrganizationSettingsResolver;
use Illuminate\Support\Collection;
use Modules\Education\Exceptions\EducationException;
use Modules\Education\Models\Admission;
use Modules\Education\Models\AdmissionRound;

/**
 * EDU-3a: admission rounds, a call for applications to one class of one
 * session at a campus. Made as a draft, opened, closed (and opened again).
 * The website takes applications only for an open round inside its dates,
 * and only while the rule education.online_admission_open is on at its
 * campus. The fee is the round's own (minor units, in the company's
 * currency): each class may ask a different amount.
 */
class AdmissionRounds
{
    /** Which status may follow which. */
    private const NEXT = ['draft' => ['open'], 'open' => ['closed'], 'closed' => ['open']];

    private const FIELDS = ['session_id', 'program_id', 'level_id', 'opens_on', 'closes_on', 'seats', 'fee_minor', 'photo_required', 'test_on'];

    public function __construct(
        private Education $education,
        private Admissions $admissions,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private OrganizationSettingsResolver $settings,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @return Collection<int, AdmissionRound>
     */
    public function of(Organization $company, array $unitIds, ?string $status = null): Collection
    {
        return $this->education->query(AdmissionRound::class, $company)->whereIn('unit_id', $unitIds)
            ->when($status, fn ($query, $status) => $query->where('status', $status))
            ->orderByDesc('opens_on')->orderBy('id')->get();
    }

    /**
     * A new round (as a draft) or a change to one, with the version read.
     *
     * @param  array<string, mixed>  $data  Validated by AdmissionRoundRequest.
     */
    public function save(Organization $company, ?string $unitId, ?AdmissionRound $round, ?int $baseVersion, array $data, User $actor): AdmissionRound
    {
        return $this->education->transaction($company, function () use ($company, $unitId, $round, $baseVersion, $data, $actor) {
            if ($round !== null) {
                $round = $this->locked($company, $round, (int) $baseVersion);
            } else {
                $round = new AdmissionRound([
                    'organization_id' => $company->getKey(), 'unit_id' => $unitId, 'status' => 'draft', 'created_by' => $actor->getKey(), 'version' => 0,
                    'currency_code' => $this->settings->values($company)['currency_code'] ?? (string) config('tenancy.defaults.currency_code', 'BDT'),
                ]);
            }
            $old = $round->exists ? $this->auditValues($round) : null;
            $round->fill(array_intersect_key($data, array_flip(self::FIELDS)));
            foreach (['name', 'instructions'] as $text) {
                if (array_key_exists($text, $data)) {
                    $round->putTexts($text, $data[$text]);
                }
            }
            if (array_key_exists('documents', $data)) {
                $round->documents = $this->documents((array) $data['documents']);
            }
            $this->admissions->checkPlace($company, $round->program_id, $round->level_id, $round->session_id);
            if ($round->closes_on->lt($round->opens_on)) {
                throw EducationException::badRound('closes_on');
            }
            if ($round->test_on !== null && $round->test_on->lt($round->opens_on)) {
                throw EducationException::badRound('test_on');
            }
            if ($round->exists && $round->seats !== null && $round->seats < $this->admitted($company, $round)) {
                throw EducationException::badRound('seats');
            }
            $round->version++;
            $round->save();
            $this->audit->record($old === null ? 'education.round_created' : 'education.round_updated', $round, old: $old ?? [], new: $this->auditValues($round), actor: $actor, organizationId: $company->getKey());

            return $round;
        });
    }

    /** Open, close, or open again. */
    public function move(Organization $company, AdmissionRound $round, int $baseVersion, string $status, User $actor): AdmissionRound
    {
        return $this->education->transaction($company, function () use ($company, $round, $baseVersion, $status, $actor) {
            $round = $this->locked($company, $round, $baseVersion);
            if (! in_array($status, self::NEXT[$round->status] ?? [], true)) {
                throw EducationException::wrongStatus($round->status);
            }
            $old = $round->status;
            $round->forceFill(['status' => $status, 'version' => $round->version + 1])->save();
            $this->audit->record('education.round_moved', $round, old: ['status' => $old], new: ['status' => $status], actor: $actor, organizationId: $company->getKey());

            return $round;
        });
    }

    /** Whether the website takes applications for the round today. */
    public function taking(Organization $company, AdmissionRound $round): bool
    {
        $today = $this->education->today($company);
        if ($round->status !== 'open' || $today->lt($round->opens_on) || $today->gt($round->closes_on)) {
            return false;
        }
        $unit = Organization::query()->find($round->unit_id);

        return $unit !== null && (bool) $this->rules->get('education.online_admission_open', $this->contexts->forOrganization($unit));
    }

    /** Students admitted through the round. */
    public function admitted(Organization $company, AdmissionRound $round): int
    {
        return $this->education->query(Admission::class, $company)->where('round_id', $round->getKey())->where('status', 'admitted')->count();
    }

    /**
     * How many applications of the round are in each status (confirmed ones only).
     *
     * @param  list<string>  $roundIds
     * @return array<string, array<string, int>>
     */
    public function counts(Organization $company, array $roundIds): array
    {
        $counts = [];
        foreach ($this->education->query(Admission::class, $company)->whereIn('round_id', $roundIds)->whereNotNull('confirmed_at')->get(['round_id', 'status']) as $row) {
            $counts[$row->round_id][$row->status] = ($counts[$row->round_id][$row->status] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Papers asked for: a short key each (unique), a name per language, required or not.
     *
     * @param  list<array<string, mixed>>  $documents
     * @return list<array{key: string, name: array<string, string>, required: bool}>
     */
    private function documents(array $documents): array
    {
        $kept = [];
        foreach ($documents as $document) {
            $key = (string) ($document['key'] ?? '');
            if (preg_match('/^[a-z][a-z0-9_]{0,29}$/', $key) !== 1 || $key === 'photo' || isset($kept[$key])) {
                throw EducationException::badRound('documents');
            }
            $kept[$key] = ['key' => $key, 'name' => array_filter(array_map('strval', (array) ($document['name'] ?? [])), fn (string $text) => trim($text) !== ''), 'required' => (bool) ($document['required'] ?? false)];
        }

        return array_values($kept);
    }

    private function locked(Organization $company, AdmissionRound $round, int $baseVersion): AdmissionRound
    {
        /** @var AdmissionRound $fresh */
        $fresh = $this->education->query(AdmissionRound::class, $company)->whereKey($round->getKey())->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $baseVersion) {
            throw EducationException::versionConflict(['version' => $fresh->version]);
        }

        return $fresh;
    }

    /** @return array<string, mixed> */
    private function auditValues(AdmissionRound $round): array
    {
        return [
            ...$round->only(['session_id', 'program_id', 'level_id', 'seats', 'fee_minor', 'currency_code', 'photo_required', 'status']),
            'opens_on' => $round->opens_on?->toDateString(), 'closes_on' => $round->closes_on?->toDateString(), 'test_on' => $round->test_on?->toDateString(),
        ];
    }
}
