<?php

namespace App\Platform\Branding\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Branding\Exceptions\BrandingException;
use App\Platform\Branding\Models\CompanyProfile;
use App\Platform\Tenancy\Enums\OrganizationType;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A company's own identity on its papers (BR-1). Every client has it, on
 * every plan; the platform's or a partner's name and logo are never used
 * here. Branches and departments print their company's.
 */
class CompanyProfiles
{
    private const IMAGE_TYPES = ['image/png' => 'png', 'image/webp' => 'webp', 'image/jpeg' => 'jpg'];

    public function __construct(private AuditLogger $audit) {}

    /** The company (or personal workspace) a unit belongs to; null for a group. */
    public function companyOf(Organization $unit): ?Organization
    {
        $types = [OrganizationType::Company, OrganizationType::Personal];
        if (in_array($unit->type, $types, true)) {
            return $unit;
        }
        if ($unit->type === OrganizationType::Group) {
            return null;
        }

        return Organization::query()->whereKey($unit->ancestorIds())->whereIn('type', $types)->orderByDesc('depth')->first();
    }

    public function of(Organization $company): CompanyProfile
    {
        return CompanyProfile::query()->where('organization_id', $company->getKey())->first()
            ?? (new CompanyProfile)->forceFill(['organization_id' => $company->getKey(), 'show_logo' => true, 'version' => 0]);
    }

    /**
     * What a paper of this unit's company carries; null for a group.
     *
     * @return array<string, mixed>|null
     */
    public function paper(Organization $unit): ?array
    {
        $company = $this->companyOf($unit);
        if ($company === null) {
            return null;
        }
        $profile = $this->of($company);

        return [
            'company_id' => $company->getKey(),
            // Nobody has filled it in yet: the app reminds the people who can.
            'set' => $profile->exists,
            'name' => $profile->name ?: $company->texts('name'),
            'address' => (object) ($profile->address ?? []),
            'phone' => $profile->phone,
            'email' => $profile->email,
            'website' => $profile->website,
            'registrations' => $profile->registrations ?? [],
            'footer' => (object) ($profile->footer ?? []),
            'logo_url' => $profile->show_logo ? $this->logoUrl($company, $profile) : null,
        ];
    }

    /** The company's name on its papers, in one language. */
    public function nameIn(Organization $company, ?string $locale = null): string
    {
        return $this->text($this->of($company)->name, $locale) ?? $company->displayName($locale);
    }

    /** The company's address on its papers, in one language; null when it has none. */
    public function addressIn(Organization $company, ?string $locale = null): ?string
    {
        return $this->text($this->of($company)->address, $locale);
    }

    /** @param  array<string, string>|null  $texts */
    private function text(?array $texts, ?string $locale): ?string
    {
        $texts = array_filter($texts ?? []);

        return $texts[$locale ?? app()->getLocale()] ?? $texts['en'] ?? (array_values($texts)[0] ?? null);
    }

    public function logoUrl(Organization $company, CompanyProfile $profile): ?string
    {
        return $profile->logo_path === null ? null : "/company-logos/{$company->getKey()}?v={$profile->version}";
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(Organization $company, int $baseVersion, array $changes, User $actor): CompanyProfile
    {
        return DB::transaction(function () use ($company, $baseVersion, $changes, $actor) {
            $profile = $this->locked($company);
            if ($profile->version !== $baseVersion) {
                throw BrandingException::versionConflict($profile->version);
            }
            // MySQL keeps JSON keys sorted: the same texts must not count as a change.
            foreach (['name', 'address', 'footer'] as $field) {
                if (is_array($changes[$field] ?? null)) {
                    ksort($changes[$field]);
                }
            }
            $before = $profile->only($profile->getFillable());
            $profile->fill($changes);
            $fields = array_keys(array_intersect_key($profile->getDirty(), $before));
            if ($profile->exists && $fields === []) {
                return $profile;
            }
            $this->save($profile, $company, $actor);
            $this->record('organization.profile_updated', $profile, $company, $actor, array_intersect_key($before, array_flip($fields)), $profile->only($fields));

            return $profile;
        });
    }

    public function storeLogo(Organization $company, UploadedFile $file, User $actor): CompanyProfile
    {
        $extension = self::IMAGE_TYPES[$file->getMimeType()] ?? null;
        // The request checked type and size; this checks the content itself.
        if ($extension === null || @getimagesize($file->getRealPath()) === false) {
            throw BrandingException::badImage();
        }

        $path = $file->storeAs("company-logos/{$company->getKey()}", 'logo-'.Str::lower((string) Str::ulid()).'.'.$extension, 'local');

        return $this->changeLogo($company, $path, $actor, ['bytes' => $file->getSize(), 'type' => $extension]);
    }

    public function removeLogo(Organization $company, User $actor): CompanyProfile
    {
        $profile = $this->of($company);

        return $profile->logo_path === null ? $profile : $this->changeLogo($company, null, $actor, ['removed' => true]);
    }

    /**
     * @param  array<string, mixed>  $note
     */
    private function changeLogo(Organization $company, ?string $path, User $actor, array $note): CompanyProfile
    {
        [$profile, $previous] = DB::transaction(function () use ($company, $path, $actor, $note) {
            $profile = $this->locked($company);
            $previous = $profile->logo_path;
            $profile->logo_path = $path;
            $this->save($profile, $company, $actor);
            $this->record('organization.profile_logo_changed', $profile, $company, $actor, [], $note);

            return [$profile, $previous];
        });
        if ($previous !== null) {
            Storage::disk('local')->delete($previous);
        }

        return $profile;
    }

    /** The company's row is locked too, so two first saves at once cannot both insert. */
    private function locked(Organization $company): CompanyProfile
    {
        Organization::query()->whereKey($company->getKey())->lockForUpdate()->value('id');

        return $this->of($company);
    }

    private function save(CompanyProfile $profile, Organization $company, User $actor): void
    {
        $profile->forceFill(['organization_id' => $company->getKey(), 'updated_by' => $actor->getKey(), 'version' => $profile->version + 1])->save();
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function record(string $action, CompanyProfile $profile, Organization $company, User $actor, array $old, array $new): void
    {
        $this->audit->record(action: $action, target: $profile, old: $old, new: $new, actor: $actor, organizationId: $company->getKey(), partnerId: $company->partner_id);
    }
}
