<?php

namespace Modules\Education\Listeners;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Education\Events\AdmissionDecided;
use Modules\Education\Models\Admission;
use Modules\Education\Services\AdmissionIntake;
use Modules\Education\Services\Education;

/**
 * EDU-3a: the guardian of an online application gets an SMS when it is
 * offered, put on the waiting list, admitted or rejected (only the
 * institution, the number and the decision; queued, so deciding never
 * waits for the SMS provider).
 */
class TextApplicantOnDecision implements ShouldQueue
{
    /** Decisions the applicant is told about. */
    public const TOLD = ['waiting', 'offered', 'admitted', 'rejected'];

    public function __construct(private Education $education, private AdmissionIntake $intake, private ModuleResolver $modules) {}

    public function handle(AdmissionDecided $event): void
    {
        if (! in_array($event->status, self::TOLD, true)) {
            return;
        }
        $company = Organization::query()->find($event->companyId);
        if ($company === null || ! $this->modules->isEnabled('education', $company)) {
            return;
        }
        /** @var Admission|null $admission */
        $admission = $this->education->query(Admission::class, $company)->whereKey($event->admissionId)->where('source', 'online')->first();
        if ($admission === null) {
            return;
        }
        $this->intake->tell($company, $admission, 'education.admission_decided',
            fn (string $locale) => ['status' => __("education::education.admission_status.{$event->status}", [], $locale)]);
    }
}
