<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Education\Directory\PortalStudents;
use Modules\FixedAssets\Exceptions\FixedAssetsException;
use Modules\FixedAssets\Services\Handovers;

/**
 * What is lent to a student (their "self" link) or, for a guardian (with
 * ?record= the link id), to the child, in the client's portal. Nothing of
 * anyone else; switched off by the rule fixed_assets.portal_shows_lent.
 */
class PortalAssetsController extends Controller
{
    public function __construct(private Handovers $handovers, private RuleResolver $rules, private RuleContextFactory $contexts) {}

    public function index(Request $request): JsonResponse
    {
        $record = $request->validate(['record' => ['nullable', 'string', 'size:26']])['record'] ?? null;
        $me = app(PortalStudents::class)->resolve($record) ?? throw FixedAssetsException::notFound('student');
        $company = $me['company'];
        $shown = (bool) $this->rules->get('fixed_assets.portal_shows_lent', $this->contexts->forOrganization($company));

        return response()->json(['data' => [
            'student' => ['name' => $me['student']['name'], 'code' => $me['student']['code']],
            'assets' => $shown ? $this->handovers->heldBy($company, [['student', (string) $me['student']['id']]]) : [],
        ]]);
    }
}
