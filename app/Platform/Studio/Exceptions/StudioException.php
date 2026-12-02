<?php

namespace App\Platform\Studio\Exceptions;

use App\Platform\Studio\Services\Packages;
use App\Platform\Tenancy\Exceptions\TenancyException;

class StudioException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'studio.errors.'.$this->errorCode;
    }

    /** The Studio belongs to the platform (the house partner) only. */
    public static function notHouse(): self
    {
        return new self('not_house', 403);
    }

    /** VB-6c: the partner's agreement does not have the Studio. */
    public static function studioOff(): self
    {
        return new self('studio_off', 403);
    }

    /** VB-6c: another partner already published an app with this key. */
    public static function keyOwnedElsewhere(): self
    {
        return new self('key_owned_elsewhere', 422, [], ['field' => 'key']);
    }

    public static function notFound(): self
    {
        return new self('not_found', 404);
    }

    public static function keyTaken(): self
    {
        return new self('key_taken', 422, [], ['field' => 'key']);
    }

    public static function changedMeanwhile(): self
    {
        return new self('changed_meanwhile', 409);
    }

    public static function unknownModule(): self
    {
        return new self('unknown_module', 422, [], ['field' => 'from_module']);
    }

    /** VB-6a: no usable template by that id. */
    public static function unknownTemplate(): self
    {
        return new self('unknown_template', 422, [], ['field' => 'from_template']);
    }

    /** VB-6b: the file is not a Studio package. */
    public static function notPackage(): self
    {
        return new self('not_package', 422, [], ['field' => 'package']);
    }

    /** VB-6b: a package made by a newer (or unknown) format version. */
    public static function packageVersion(): self
    {
        return new self('package_version', 422, [], ['field' => 'package']);
    }

    /** VB-6b: a package whose shape is wrong (unknown parts, no items, too many or too large, a key twice). */
    public static function badPackage(): self
    {
        return new self('bad_package', 422, ['max' => (string) Packages::MAX_ITEMS], ['field' => 'package']);
    }

    /** VB-6b: a chosen key is not in the package. */
    public static function packageItemMissing(string $key): self
    {
        return new self('package_item_missing', 422, ['key' => $key], ['field' => 'keys']);
    }

    /** VB-6b: a chosen item is damaged or has problems: nothing was imported. */
    public static function packageRefused(array $items): self
    {
        return new self('package_refused', 422, [], ['items' => $items]);
    }

    /** Code is made on a developer machine only. */
    public static function generateOff(): self
    {
        return new self('generate_off', 403);
    }

    /** VB-4: the AI cannot read now (no key, slow, refused, month's limit): no draft was made. */
    public static function aiUnavailable(): self
    {
        return new self('ai_unavailable', 503);
    }

    /** VB-4: the AI answered something that is not a blueprint: no draft was made. */
    public static function aiBadDraft(): self
    {
        return new self('ai_bad_draft', 422);
    }

    /** VB-5a: a version of this app already waits for a decision. */
    public static function alreadyPending(): self
    {
        return new self('already_pending', 409);
    }

    /** VB-5a: the one who sent a version cannot approve it (maker-checker). */
    public static function ownPublication(): self
    {
        return new self('own_publication', 403);
    }

    public static function publicationNotFound(): self
    {
        return new self('publication_not_found', 404);
    }

    /** VB-5a: someone decided (or retired) it meanwhile. */
    public static function publicationDecided(): self
    {
        return new self('publication_decided', 409);
    }

    /** The blueprint (or the code it makes) has problems: nothing was written. */
    public static function hasProblems(array $problems): self
    {
        return new self('has_problems', 422, [], ['problems' => $problems]);
    }

    /** VB-6d: the app is now a code module: no new versions; where installed it is read-only. */
    public static function appPromoted(): self
    {
        return new self('app_promoted', 409);
    }

    /** VB-6d: only the newest approved (or retired) version, the one companies run, is promoted. */
    public static function notPromotable(): self
    {
        return new self('not_promotable', 422);
    }
}
