<?php

namespace Modules\FixedAssets\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Support\Digits;
use App\Platform\Support\MoneyText;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Ledger\LedgerLine;
use Modules\FixedAssets\Events\AssetAcquired;
use Modules\FixedAssets\Exceptions\FixedAssetsException;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Models\Assignment;
use Modules\FixedAssets\Models\Category;
use Modules\FixedAssets\Models\DepreciationLine;
use Modules\FixedAssets\Models\Disposal;
use Modules\FixedAssets\Models\Maintenance;
use Modules\FixedAssets\Models\Move;

/**
 * The asset register: what a company keeps, at which unit, what it cost and
 * how it loses value (taken from its category when it is registered). A
 * tag is a running number per company with the rule prefix, or one typed
 * in. Cheaper than fixed_assets.capitalisation_threshold is refused (an
 * expense, not an asset). Paid in cash, by bank or on credit: the purchase
 * is posted to the books; "none": it is already there. Money facts are
 * fixed once depreciation or a posting exists.
 */
class Register
{
    /** Minutes a signed document link works. */
    public const LINK_MINUTES = 10;

    public const DOCUMENT_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Fields that change what the asset is worth: fixed once it is in the books. */
    private const MONEY_FIELDS = ['cost_minor', 'residual_minor', 'acquired_on', 'method', 'life_months', 'rate_bp', 'category_id', 'paid_by', 'opening_depreciation_minor', 'opening_to'];

    public function __construct(
        private Place $place,
        private Postings $postings,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** Assets kept at a unit and the units below it. @return Builder<Asset> */
    public function visible(Organization $company, Organization $unit): Builder
    {
        $query = $this->place->query(Asset::class, $company);

        return $unit->getKey() === $company->getKey() ? $query : $query->whereIn('unit_id', $this->place->subtreeIds($unit));
    }

    /** @param  array<string, mixed>  $data */
    public function create(Organization $company, Organization $unit, array $data, User $actor): Asset
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->place->query(Asset::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        $currency = $this->place->currency($company) ?? throw FixedAssetsException::noCurrency();
        $category = $this->category($company, (string) $data['category_id']);
        $unitId = $this->unitId($company, $unit, $data['unit_id'] ?? null);
        $context = $this->contexts->forOrganization(Organization::query()->find($unitId) ?? $company);
        $threshold = (int) $this->rules->get('fixed_assets.capitalisation_threshold', $context);
        if ((int) $data['cost_minor'] < $threshold) {
            throw FixedAssetsException::belowThreshold(MoneyText::format($threshold, $currency, app()->getLocale()));
        }
        $terms = $this->terms($category, $data);
        $acquired = CarbonImmutable::parse($data['acquired_on'], 'UTC');
        $from = $this->rules->get('fixed_assets.start_month', $context) === 'next' ? $acquired->startOfMonth()->addMonth() : $acquired->startOfMonth();
        [$opening, $depreciatedTo] = $this->opening($data, $terms, $from);
        $prefix = (string) $this->rules->get('fixed_assets.tag_prefix', $context);

        try {
            return $this->place->transaction($company, function () use ($company, $data, $actor, $currency, $category, $unitId, $terms, $acquired, $from, $opening, $depreciatedTo, $prefix) {
                [$seq, $tag] = $this->tag($company, $data['tag_no'] ?? null, $prefix);
                $asset = $this->place->query(Asset::class, $company)->make([
                    'organization_id' => $company->getKey(), 'unit_id' => $unitId, 'category_id' => $category->getKey(),
                    'tag_seq' => $seq, 'tag_no' => $tag, 'currency' => $currency, 'acquired_on' => $acquired, 'depreciation_from' => $from,
                    'depreciated_to' => $depreciatedTo, 'opening_depreciation_minor' => $opening, 'accumulated_minor' => $opening,
                    'paid_by' => $data['paid_by'] ?? 'none', 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 1,
                    ...$terms,
                    ...array_intersect_key($data, array_flip(['serial_no', 'location', 'supplier', 'warranty_until', 'note', 'condition'])),
                ]);
                $asset->putTexts('name', $this->texts($data['name']));
                $asset->search_text = $this->searchText($asset);
                $asset->save();

                if ($asset->paid_by !== 'none') {
                    $asset->journal_id = $this->postings->post($company, "fixed-assets-acquire-{$asset->getKey()}", $acquired,
                        __('fixed_assets::assets.narration.acquired', ['tag' => $asset->tag_no]), 'asset', $asset->getKey(), $currency, [
                            LedgerLine::debit($category->cost_key, $asset->cost_minor),
                            LedgerLine::credit('fixed_assets.'.$asset->paid_by, $asset->cost_minor),
                        ]);
                    $asset->save();
                }
                $this->audit->record('fixed_assets.asset_added', $asset, new: $this->snapshot($asset), actor: $actor, organizationId: $company->getKey());
                AssetAcquired::dispatch($company->getKey(), $asset->getKey());

                return $asset;
            });
        } catch (UniqueConstraintViolationException) {
            // The same tag (or the same op id) arrived at once from somewhere else.
            $again = ($data['op_id'] ?? null) === null ? null : $this->place->query(Asset::class, $company)->where('op_id', $data['op_id'])->first();

            return $again ?? throw FixedAssetsException::tagTaken();
        }
    }

    /** @param  array<string, mixed>  $data */
    public function update(Organization $company, Organization $unit, Asset $asset, array $data, User $actor): Asset
    {
        if ($asset->version !== (int) $data['base_version']) {
            throw FixedAssetsException::versionConflict(['version' => $asset->version, 'updated_at' => $asset->updated_at?->toIso8601String()]);
        }
        if ($asset->status === 'disposed') {
            throw FixedAssetsException::disposed();
        }
        $money = array_intersect_key($data, array_flip(self::MONEY_FIELDS));
        if ($money !== [] && $this->inBooks($company, $asset)) {
            throw FixedAssetsException::inUse();
        }
        if (isset($data['tag_no']) && $this->place->query(Asset::class, $company)->where('tag_no', $this->cleanTag($data['tag_no']))->whereKeyNot($asset->getKey())->exists()) {
            throw FixedAssetsException::tagTaken();
        }

        return $this->place->transaction($company, function () use ($company, $unit, $asset, $data, $money, $actor) {
            $old = $this->snapshot($asset);
            $asset->fill(array_intersect_key($data, array_flip(['serial_no', 'location', 'supplier', 'warranty_until', 'note', 'condition', 'status'])));
            if (isset($data['tag_no'])) {
                $asset->tag_no = $this->cleanTag($data['tag_no']);
                $asset->tag_seq = null;
            }
            if (isset($data['name'])) {
                $asset->putTexts('name', $this->texts($data['name']));
            }
            if (array_key_exists('unit_id', $data)) {
                $asset->unit_id = $this->unitId($company, $unit, $data['unit_id']);
            }
            if ($money !== []) {
                $category = $this->category($company, (string) ($data['category_id'] ?? $asset->category_id), $asset->category_id);
                $merged = [
                    'cost_minor' => $asset->cost_minor, 'residual_minor' => $asset->residual_minor, 'method' => $asset->method, 'life_months' => $asset->life_months, 'rate_bp' => $asset->rate_bp,
                    ...$data,
                ];
                $asset->category_id = $category->getKey();
                $asset->fill($this->terms($category, $merged, $asset));
                if (isset($data['acquired_on'])) {
                    $acquired = CarbonImmutable::parse($data['acquired_on'], 'UTC');
                    $next = $asset->depreciation_from->greaterThan($asset->acquired_on->startOfMonth());
                    $asset->acquired_on = $acquired;
                    $asset->depreciation_from = $next ? $acquired->startOfMonth()->addMonth() : $acquired->startOfMonth();
                }
                if (array_key_exists('opening_depreciation_minor', $data) || array_key_exists('opening_to', $data)) {
                    [$opening, $to] = $this->opening($data, ['cost_minor' => $asset->cost_minor, 'residual_minor' => $asset->residual_minor], $asset->depreciation_from);
                    $asset->opening_depreciation_minor = $opening;
                    $asset->accumulated_minor = $opening;
                    $asset->depreciated_to = $to;
                }
                if (isset($data['paid_by'])) {
                    $asset->paid_by = $data['paid_by'];
                }
            }
            $asset->search_text = $this->searchText($asset);
            $asset->version++;
            $asset->save();
            if ($money !== [] && $asset->paid_by !== 'none') {
                $category = $this->place->query(Category::class, $company)->whereKey($asset->category_id)->first();
                $asset->journal_id = $this->postings->post($company, "fixed-assets-acquire-{$asset->getKey()}", $asset->acquired_on,
                    __('fixed_assets::assets.narration.acquired', ['tag' => $asset->tag_no]), 'asset', $asset->getKey(), $asset->currency, [
                        LedgerLine::debit((string) $category?->cost_key, $asset->cost_minor),
                        LedgerLine::credit('fixed_assets.'.$asset->paid_by, $asset->cost_minor),
                    ]);
                $asset->save();
            }
            $this->audit->record('fixed_assets.asset_changed', $asset, old: $old, new: $this->snapshot($asset), actor: $actor, organizationId: $company->getKey());

            return $asset;
        });
    }

    /** Only a mistake can be removed: nothing posted, never handed over, no disposal. */
    public function delete(Organization $company, Asset $asset, User $actor): void
    {
        $handed = $this->place->query(Assignment::class, $company)->where('asset_id', $asset->getKey())->exists();
        $disposed = $this->place->query(Disposal::class, $company)->where('asset_id', $asset->getKey())->exists();
        if ($handed || $disposed || $this->inBooks($company, $asset)) {
            throw FixedAssetsException::inUse();
        }
        $this->place->transaction($company, function () use ($company, $asset, $actor) {
            $this->audit->record('fixed_assets.asset_deleted', $asset, old: $this->snapshot($asset), actor: $actor, organizationId: $company->getKey());
            foreach ([Move::class, Maintenance::class] as $model) {
                $this->place->query($model, $company)->where('asset_id', $asset->getKey())->delete();
            }
            $path = $asset->document_path;
            $asset->delete();
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
        });
    }

    /** Put (or replace) the bill or a photo: a PDF or picture by its content, up to fixed_assets.document_max_kb. */
    public function setDocument(Organization $company, Organization $unit, Asset $asset, UploadedFile $upload): Asset
    {
        $maxKb = (int) $this->rules->get('fixed_assets.document_max_kb', $this->contexts->forOrganization($unit));
        if ($upload->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['document' => __('fixed_assets::assets.validation.document_size', ['max' => $maxKb])]);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($upload->getRealPath());
        if (! isset(self::DOCUMENT_TYPES[$mime])) {
            throw FixedAssetsException::badDocument();
        }
        $path = (string) $upload->storeAs('fixed-assets/'.$company->getKey(), Str::ulid().'.'.self::DOCUMENT_TYPES[$mime], 'local');
        $old = $asset->document_path;
        $asset->update(['document_path' => $path, 'document_mime' => $mime, 'version' => $asset->version + 1]);
        if ($old !== null) {
            Storage::disk('local')->delete($old);
        }

        return $asset;
    }

    public function removeDocument(Asset $asset): Asset
    {
        $old = $asset->document_path;
        $asset->update(['document_path' => null, 'document_mime' => null, 'version' => $asset->version + 1]);
        if ($old !== null) {
            Storage::disk('local')->delete($old);
        }

        return $asset;
    }

    public function documentUrl(Asset $asset): ?string
    {
        return $asset->document_path === null ? null : URL::temporarySignedRoute('fixed_assets.files.show', now()->addMinutes(self::LINK_MINUTES), [
            'organization' => $asset->organization_id, 'asset' => $asset->getKey(),
        ], absolute: false);
    }

    /** Depreciation posted, or the purchase or a disposal in the books. */
    public function inBooks(Organization $company, Asset $asset): bool
    {
        return $asset->journal_id !== null
            || $this->place->query(DepreciationLine::class, $company)->where('asset_id', $asset->getKey())->exists();
    }

    public function cleanTag(string $tag): string
    {
        return strtoupper(trim(Digits::latin($tag)));
    }

    /** @return array<string, mixed> What is audited about an asset. */
    public function snapshot(Asset $asset): array
    {
        return [
            'tag_no' => $asset->tag_no, 'name' => $asset->texts('name'), 'unit_id' => $asset->unit_id, 'category_id' => $asset->category_id,
            'cost_minor' => $asset->cost_minor, 'residual_minor' => $asset->residual_minor, 'currency' => $asset->currency, 'acquired_on' => $asset->acquired_on?->toDateString(),
            'method' => $asset->method, 'life_months' => $asset->life_months, 'rate_bp' => $asset->rate_bp, 'accumulated_minor' => $asset->accumulated_minor,
            'paid_by' => $asset->paid_by, 'status' => $asset->status, 'location' => $asset->location,
        ];
    }

    private function category(Organization $company, string $id, ?string $current = null): Category
    {
        $category = $this->place->query(Category::class, $company)->whereKey($id)->first();
        if ($category === null || (! $category->is_active && $id !== $current)) {
            throw ValidationException::withMessages(['category_id' => __('fixed_assets::assets.validation.category')]);
        }

        return $category;
    }

    /** The unit the asset is kept at: the one asked (inside the unit of the address), else the address's unit. */
    private function unitId(Organization $company, Organization $unit, ?string $asked): string
    {
        if ($asked === null) {
            return $unit->getKey();
        }
        if (! in_array($asked, $this->place->subtreeIds($unit), true)) {
            throw FixedAssetsException::unitNotHere();
        }

        return $asked;
    }

    /**
     * Cost, residual and how it loses value: what was sent, else the category's.
     *
     * @param  array<string, mixed>  $data
     * @return array{cost_minor: int, residual_minor: int, method: string, life_months: ?int, rate_bp: ?int}
     */
    private function terms(Category $category, array $data, ?Asset $asset = null): array
    {
        $cost = (int) $data['cost_minor'];
        $method = (string) ($data['method'] ?? $asset?->method ?? $category->method);
        $life = $data['life_months'] ?? $asset?->life_months ?? $category->life_months;
        $rate = $data['rate_bp'] ?? $asset?->rate_bp ?? $category->rate_bp;
        $residual = array_key_exists('residual_minor', $data) && $data['residual_minor'] !== null
            ? (int) $data['residual_minor']
            : intdiv($cost * $category->residual_bp + 5000, 10000);
        if ($residual > $cost) {
            throw ValidationException::withMessages(['residual_minor' => __('fixed_assets::assets.validation.residual')]);
        }
        if ($method === 'straight_line' && ! $life) {
            throw ValidationException::withMessages(['life_months' => __('fixed_assets::assets.validation.life')]);
        }
        if ($method === 'reducing_balance' && ! $rate) {
            throw ValidationException::withMessages(['rate_bp' => __('fixed_assets::assets.validation.rate')]);
        }

        return ['cost_minor' => $cost, 'residual_minor' => $residual, 'method' => $method, 'life_months' => $life === null ? null : (int) $life, 'rate_bp' => $rate === null ? null : (int) $rate];
    }

    /**
     * Value already lost before this register (an old asset): the amount and the month it covers.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $terms
     * @return array{0: int, 1: ?CarbonImmutable}
     */
    private function opening(array $data, array $terms, CarbonImmutable $from): array
    {
        $amount = (int) ($data['opening_depreciation_minor'] ?? 0);
        $to = $data['opening_to'] ?? null;
        if ($amount === 0 && $to === null) {
            return [0, null];
        }
        if ($amount > $terms['cost_minor'] - $terms['residual_minor']) {
            throw ValidationException::withMessages(['opening_depreciation_minor' => __('fixed_assets::assets.validation.opening')]);
        }
        $end = CarbonImmutable::parse($to.'-01', 'UTC')->endOfMonth()->startOfDay();
        if ($end->lessThan($from)) {
            throw ValidationException::withMessages(['opening_to' => __('fixed_assets::assets.validation.opening_to')]);
        }

        return [$amount, $end];
    }

    /** @return array{0: ?int, 1: string} The running number (null for a typed tag) and the tag. */
    private function tag(Organization $company, ?string $typed, string $prefix): array
    {
        if ($typed !== null && trim($typed) !== '') {
            $tag = $this->cleanTag($typed);
            if ($this->place->query(Asset::class, $company)->where('tag_no', $tag)->exists()) {
                throw FixedAssetsException::tagTaken();
            }

            return [null, $tag];
        }
        $seq = (int) $this->place->query(Asset::class, $company)->max('tag_seq') + 1;
        do {
            $tag = $prefix.str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
            $taken = $this->place->query(Asset::class, $company)->where('tag_no', $tag)->exists();
            $seq += $taken ? 1 : 0;
        } while ($taken);

        return [$seq, $tag];
    }

    /** @return array<string, string> */
    private function texts(mixed $names): array
    {
        return array_filter((array) $names, fn ($text) => is_string($text) && trim($text) !== '');
    }

    private function searchText(Asset $asset): string
    {
        return mb_substr(mb_strtolower(implode(' ', [...array_values($asset->texts('name')), $asset->tag_no, (string) $asset->serial_no, (string) $asset->location])), 0, 500);
    }
}
