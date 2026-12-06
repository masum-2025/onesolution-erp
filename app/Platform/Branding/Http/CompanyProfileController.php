<?php

namespace App\Platform\Branding\Http;

use App\Http\Controllers\Controller;
use App\Platform\Branding\Exceptions\BrandingException;
use App\Platform\Branding\Http\Requests\CompanyProfileRequest;
use App\Platform\Branding\Services\CompanyProfiles;
use App\Platform\Partners\Http\Requests\UploadBrandAssetRequest;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Http\Controllers\Api\Concerns\FindsVisibleOrganizations;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A company's general settings: the name, logo, contacts and registration
 * numbers its papers carry (BR-1). Changed by people holding
 * organizations.manage at the company; a branch reads its company's.
 */
class CompanyProfileController extends Controller
{
    use FindsVisibleOrganizations;

    public function __construct(private CompanyProfiles $profiles, private RuleResolver $rules, private RuleContextFactory $contexts) {}

    public function show(string $organization): JsonResponse
    {
        return response()->json(['data' => $this->state($this->company($organization))]);
    }

    public function update(CompanyProfileRequest $request, string $organization): JsonResponse
    {
        $company = $this->editable($organization);
        $this->profiles->update($company, $request->integer('base_version'), $request->safe()->except('base_version'), $request->user());

        return response()->json(['data' => $this->state($company), 'message' => __('branding.messages.profile_saved')]);
    }

    public function storeLogo(UploadBrandAssetRequest $request, string $organization): JsonResponse
    {
        $company = $this->editable($organization);
        $this->profiles->storeLogo($company, $request->file('file'), $request->user());

        return response()->json(['data' => $this->state($company), 'message' => __('branding.messages.logo_saved')]);
    }

    public function destroyLogo(Request $request, string $organization): JsonResponse
    {
        $company = $this->editable($organization);
        $this->profiles->removeLogo($company, $request->user());

        return response()->json(['data' => $this->state($company), 'message' => __('branding.messages.logo_removed')]);
    }

    private function company(string $organization): Organization
    {
        return $this->profiles->companyOf($this->findVisible($organization)) ?? throw BrandingException::notCompany();
    }

    private function editable(string $organization): Organization
    {
        $company = $this->company($organization);
        if (! Gate::allows('organizations.manage', $company)) {
            throw BrandingException::profileForbidden();
        }

        return $company;
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Organization $company): array
    {
        $profile = $this->profiles->of($company);

        return [
            'company' => ['id' => $company->getKey(), 'name' => $company->texts('name')],
            'can_edit' => Gate::allows('organizations.manage', $company),
            'version' => $profile->version,
            'name' => (object) ($profile->name ?? []),
            'address' => (object) ($profile->address ?? []),
            'phone' => $profile->phone,
            'email' => $profile->email,
            'website' => $profile->website,
            'registrations' => $profile->registrations ?? [],
            'registration_labels' => $this->rules->get('regional.registration_labels', $this->contexts->forOrganization($company)),
            'footer' => (object) ($profile->footer ?? []),
            'show_logo' => $profile->show_logo,
            'logo_url' => $this->profiles->logoUrl($company, $profile),
        ];
    }
}
