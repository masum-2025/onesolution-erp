<?php

namespace Modules\Notices\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Notices\Exceptions\NoticeException;
use Modules\Notices\Http\NoticePresenter;
use Modules\Notices\Http\Requests\TemplateRequest;
use Modules\Notices\Models\Template;
use Modules\Notices\Services\Place;
use Modules\Notices\Services\Templates;

/**
 * The company's notice templates: senders read them (notices.send), keepers
 * change them (notices.templates).
 */
class TemplateController extends Controller
{
    use FindsVisibleOrganizations;

    public function __construct(private Place $place, private Templates $templates, private NoticePresenter $presenter) {}

    public function index(string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('notices.send', $unit);
        $templates = $this->place->query(Template::class, $company)->orderByDesc('is_active')->orderBy('created_at')->get();

        return response()->json(['data' => $templates->map(fn (Template $template) => $this->presenter->template($template))->values()]);
    }

    public function store(TemplateRequest $request, string $organization): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('notices.templates', $unit);

        return response()->json(['data' => $this->presenter->template($this->templates->save($company, null, $request->validated()))], 201);
    }

    public function update(TemplateRequest $request, string $organization, string $template): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('notices.templates', $unit);

        return response()->json(['data' => $this->presenter->template($this->templates->save($company, $this->find($company, $template), $request->validated()))]);
    }

    public function destroy(Request $request, string $organization, string $template): JsonResponse
    {
        [$unit, $company] = $this->workplace($organization);
        Gate::authorize('notices.templates', $unit);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:1']]);
        $this->templates->remove($company, $this->find($company, $template), (int) $data['base_version']);

        return response()->json(['data' => null, 'message' => __('notices::notices.template_removed')]);
    }

    /** @return array{0: Organization, 1: Organization} */
    private function workplace(string $organization): array
    {
        $unit = $this->findVisible($organization);

        return [$unit, $this->place->companyOf($unit)];
    }

    private function find(Organization $company, string $id): Template
    {
        return $this->place->query(Template::class, $company)->whereKey($id)->first() ?? throw NoticeException::notFound('template');
    }
}
