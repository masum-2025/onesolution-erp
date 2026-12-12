<?php

namespace Modules\Projects\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Portal\PortalAccess;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Projects\Exceptions\ProjectsException;
use Modules\Projects\Models\Milestone;
use Modules\Projects\Models\Project;
use Modules\Projects\Models\ProjectFile;
use Modules\Projects\Models\Task;
use Modules\Projects\Portal\ClientSubjects;
use Modules\Projects\Services\Clients;
use Modules\Projects\Services\ProjectFiles;
use Modules\Projects\Services\Workplace;

/**
 * A client's projects in the company's portal (B2B2C): only those of the
 * clients the company linked to the member, read only. Status, dates, tasks
 * done of all and (by rule) the task titles with their status and due day,
 * the milestones with their dates and progress (PJ-3) and (by rule) the
 * files shared with the client (PJ-5); never the people, notes, descriptions, money or other clients. Anything
 * else is the same 404.
 */
class PortalProjectController extends Controller
{
    public function __construct(
        private Workplace $place,
        private Clients $clients,
        private PortalAccess $portal,
        private CurrentContext $context,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private ProjectFiles $files,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $request->validate(['client' => ['nullable', 'string', 'size:26']]);
        $organization = $this->context->organization();
        $company = $this->companyOf($organization);
        $linked = $company === null || ! $this->portal->isPortal() ? [] : $this->portal->subjectIds(ClientSubjects::KEY);
        if ($request->filled('client')) {
            $linked = array_values(array_intersect($linked, [$request->string('client')->toString()]));
            if ($linked === []) {
                throw ProjectsException::portalClientNotFound();
            }
        }
        $contacts = $company === null ? [] : $this->clients->many($company, $linked);

        $units = $this->place->subtreeIds($organization);
        $projects = $contacts === [] ? collect() : $this->place->query(Project::class, $organization, $units)
            ->where('company_id', $company->getKey())->whereIn('client_contact_id', array_keys($contacts))
            ->orderByDesc('starts_on')->orderBy('code')->limit(100)->get()
            // Open ones first, newest start first within each.
            ->sortBy(fn (Project $project) => in_array($project->status, Project::OPEN, true) ? 0 : 1)->values();
        $tasks = $projects->isEmpty() ? collect() : $this->place->query(Task::class, $organization, $units)
            ->whereIn('project_id', $projects->modelKeys())->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'project_id', 'milestone_id', 'title', 'status', 'due_on'])->groupBy('project_id');
        $titles = (bool) $this->rules->get('projects.portal_shows_tasks', $this->contexts->forOrganization($organization));
        $showsMilestones = (bool) $this->rules->get('projects.portal_shows_milestones', $this->contexts->forOrganization($organization));
        $milestones = ! $showsMilestones || $projects->isEmpty() ? collect() : $this->place->query(Milestone::class, $organization, $units)
            ->whereIn('project_id', $projects->modelKeys())->orderBy('created_at')->orderBy('id')
            ->get(['id', 'project_id', 'title', 'due_on', 'status'])
            ->sortBy(fn (Milestone $milestone) => [$milestone->due_on === null ? 1 : 0, $milestone->due_on?->toDateString() ?? ''])->groupBy('project_id');
        $showsFiles = (bool) $this->rules->get('projects.portal_shows_files', $this->contexts->forOrganization($organization));
        $files = ! $showsFiles || $projects->isEmpty() ? collect() : $this->files->sharedOf($organization->getKey(), $projects->modelKeys());
        $today = $company === null ? null : $this->place->today($company)->toDateString();

        return response()->json(['data' => [
            'organization' => $organization->displayName(),
            'clients' => collect($contacts)->map(fn (array $contact) => [
                'id' => $contact['id'],
                'name' => $contact['name'],
                'projects' => $projects->where('client_contact_id', $contact['id'])->map(function (Project $project) use ($tasks, $titles, $today, $showsMilestones, $milestones, $showsFiles, $files) {
                    $mine = $tasks->get($project->getKey(), collect());

                    return [
                        'id' => $project->getKey(),
                        'code' => $project->code,
                        'name' => $project->name,
                        'service' => $project->service,
                        'status' => $project->status,
                        'starts_on' => $project->starts_on?->toDateString(),
                        'due_on' => $project->due_on?->toDateString(),
                        'finished_on' => $project->finished_on?->toDateString(),
                        'late' => in_array($project->status, Project::OPEN, true) && $project->due_on !== null && $project->due_on->toDateString() < $today,
                        'tasks_total' => $mine->count(),
                        'tasks_done' => $mine->where('status', Task::DONE)->count(),
                        'tasks' => ! $titles ? null : $mine->map(fn (Task $task) => [
                            'id' => $task->getKey(),
                            'title' => $task->title,
                            'status' => $task->status,
                            'due_on' => $task->due_on?->toDateString(),
                        ])->values(),
                        // Dates and progress only, never amounts or invoices.
                        'milestones' => ! $showsMilestones ? null : $milestones->get($project->getKey(), collect())->map(fn (Milestone $milestone) => [
                            'id' => $milestone->getKey(),
                            'title' => $milestone->title,
                            'due_on' => $milestone->due_on?->toDateString(),
                            'status' => $milestone->status === Milestone::OPEN ? Milestone::OPEN : Milestone::DONE,
                            'tasks_total' => $mine->where('milestone_id', $milestone->getKey())->count(),
                            'tasks_done' => $mine->where('milestone_id', $milestone->getKey())->where('status', Task::DONE)->count(),
                        ])->values(),
                        // Only the files shared with the client; each opens through a short signed link.
                        'files' => ! $showsFiles ? null : $files->get($project->getKey(), collect())->map(fn (ProjectFile $file) => [
                            'id' => $file->getKey(),
                            'title' => $file->title,
                            'type' => ProjectFiles::MIME_TYPES[$file->mime] ?? null,
                            'size_bytes' => $file->size_bytes,
                            'created_at' => $file->created_at?->toIso8601String(),
                            'url' => $this->files->link($file),
                        ])->values(),
                    ];
                })->values(),
            ])->values(),
        ]]);
    }

    /** The company whose clients these are, when it keeps them in CRM. */
    private function companyOf(Organization $organization): ?Organization
    {
        if (! in_array($organization->type, [OrganizationType::Company, OrganizationType::Branch], true)) {
            return null;
        }
        $company = $this->place->companyOf($organization);

        return $this->clients->usesCrm($company) ? $company : null;
    }
}
