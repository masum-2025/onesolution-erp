<?php

namespace App\Platform\Modules\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Access\AccessResolver;
use App\Platform\Access\Services\RoleService;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Modules\PageAccess;
use App\Platform\Tenancy\Context\CurrentContext;
use Illuminate\Http\JsonResponse;

/**
 * One list of every report this person may open here (EDU-16): the reports
 * each enabled module declares in its manifest ("reports"), kept to those
 * whose permission the person holds and whose sector fits, grouped by
 * module. Any sector: Accounting, Library, Fixed assets and the education
 * modules all list theirs the same way. (The list is only a signpost: each
 * report's own route checks the module and the permission again.)
 */
class ReportsController extends Controller
{
    public function __invoke(CurrentContext $context, ModuleRegistry $registry, ModuleResolver $resolver, AccessResolver $access, RoleService $roles): JsonResponse
    {
        $organization = $context->organization();
        $resolved = $resolver->resolveAll($organization);
        $held = $access->held();
        $sector = $roles->sectorOf($organization);
        $label = fn (array $entry, string $field) => isset($entry[$field]) ? __($sector !== null && $field === 'label' && isset($entry['sector_labels'][$sector]) ? $entry['sector_labels'][$sector] : $entry[$field]) : null;

        $modules = [];
        foreach ($registry->all() as $key => $module) {
            if ($module->reports === [] || ! $resolved[$key]->enabled) {
                continue;
            }
            $reports = [];
            foreach ($module->reports as $report) {
                if (PageAccess::allows($report, $held, $sector)) {
                    $reports[] = [
                        'key' => $report['key'],
                        'label' => $label($report, 'label'),
                        'description' => $label($report, 'description'),
                        'route' => $report['route'],
                    ];
                }
            }
            if ($reports !== []) {
                $modules[] = ['module' => $key, 'name' => $module->label(), 'category' => $module->category, 'reports' => $reports];
            }
        }

        return response()->json(['data' => $modules]);
    }
}
