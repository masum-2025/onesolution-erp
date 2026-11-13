<?php

namespace Modules\Education\Directory;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Modules\Education\Exceptions\EducationException;
use Modules\Education\Http\EducationPresenter;
use Modules\Education\Models\Document;
use Modules\Education\Models\DocumentTemplate;
use Modules\Education\Models\Student;
use Modules\Education\Services\DocumentLayout;
use Modules\Education\Services\Documents;
use Modules\Education\Services\DocumentTemplates;
use Modules\Education\Services\Education;

/**
 * Education's public service for documents of a kind another module issues
 * (DocumentTemplate::ISSUED_ELSEWHERE): admit cards from exams. The other
 * module gives the values only it knows (KIND_PLACEHOLDERS) and what the
 * document is for (a ref); designs, numbers, the QR check, snapshots,
 * revoking and printing stay Education's. Records are plain arrays.
 */
class DocumentDesk
{
    public function __construct(private Education $education, private Documents $documents, private DocumentLayout $layout) {}

    /**
     * Active designs of a kind, to pick from.
     *
     * @return list<array{id: string, name: array<string, string>, locale: string, page: array<string, string>, sensitive: bool}>
     */
    public function designs(Organization $company, string $kind): array
    {
        return $this->education->query(DocumentTemplate::class, $company)->where('kind', $kind)->where('status', 'active')->orderBy('created_at')->get()
            ->map(fn (DocumentTemplate $template) => [
                'id' => $template->getKey(), 'name' => $template->texts('name'), 'locale' => $template->locale, 'page' => $template->page,
                'sensitive' => $this->layout->isSensitive($company, $template->layout),
            ])->values()->all();
    }

    /**
     * Issues documents of a kind issued elsewhere to students of the unit
     * and below, all or nothing. A student with a valid one for the same
     * ref keeps it (given back) unless replacing.
     *
     * @param  list<string>  $studentIds
     * @param  array<string, array<string, string>>  $contexts  Per student id: placeholder => text.
     * @return list<array{id: string, student_id: string, number: string, issued_on: string, new: bool}>
     */
    public function issue(Organization $company, Organization $unit, string $kind, string $templateId, array $studentIds, array $contexts, string $ref, bool $replace, ?string $opId, User $actor): array
    {
        /** @var DocumentTemplate|null $template */
        $template = $this->education->query(DocumentTemplate::class, $company)->whereKey($templateId)->where('kind', $kind)->first();
        if ($template === null || ! isset(DocumentTemplate::ISSUED_ELSEWHERE[$kind])) {
            throw EducationException::notFound('template');
        }
        if ($this->layout->isSensitive($company, $template->layout) && ! Gate::forUser($actor)->allows('education.view_sensitive', $unit)) {
            throw new AuthorizationException;
        }
        $unitIds = Organization::query()->subtreeOf($unit)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $students = $this->education->query(Student::class, $company)->whereKey($studentIds)->whereIn('unit_id', $unitIds)->get()->keyBy('id');
        if ($students->count() !== count(array_unique($studentIds))) {
            throw EducationException::notFound('student');
        }
        $ordered = array_map(fn (string $id) => $students[$id], array_values(array_unique($studentIds)));
        $made = $this->documents->issue($company, $template, $ordered, [], null, $replace, $opId, $actor, $contexts, $ref);

        return array_map(fn (Document $document) => [
            'id' => $document->getKey(), 'student_id' => $document->student_id, 'number' => $document->number,
            'issued_on' => $document->issued_on->toDateString(), 'new' => $document->wasRecentlyCreated,
        ], $made);
    }

    /**
     * A student's valid documents of a kind issued for these refs, ready to
     * print (the design, values, photo and QR as at issue), newest first.
     * For a family in the portal: who issued it and notes stay out.
     *
     * @param  list<string>  $refs
     * @return list<array<string, mixed>>
     */
    public function printable(Organization $company, string $studentId, string $kind, array $refs, string $host): array
    {
        if ($refs === []) {
            return [];
        }
        $presenter = app(EducationPresenter::class);

        return $this->education->query(Document::class, $company)->where('student_id', $studentId)->where('kind', $kind)->whereIn('ref', $refs)
            ->whereNull('revoked_at')->orderByDesc('issued_on')->limit(20)->get()
            ->map(function (Document $document) use ($company, $presenter, $host) {
                $verify = Documents::verifyPath($document);
                $view = $presenter->document($document, [
                    'asset_links' => (object) app(DocumentTemplates::class)->assetLinks($company, $document->snapshot['layout'] ?? []),
                    'photo_url' => $this->documents->photoLink($document),
                    'qr' => $this->documents->qr($host.$verify),
                ]);

                return [...array_diff_key($view, array_flip(['issued_by', 'revoked_at', 'revoke_reason', 'template_id', 'template_version'])), 'ref' => $document->ref];
            })->values()->all();
    }
}
