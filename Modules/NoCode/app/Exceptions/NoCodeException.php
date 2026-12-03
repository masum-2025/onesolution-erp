<?php

namespace Modules\NoCode\Exceptions;

use App\Platform\Tenancy\Exceptions\TenancyException;

/**
 * No-code app errors: a translated message (nocode::nocode.errors.*) that
 * says what to do next, and a stable code.
 */
class NoCodeException extends TenancyException
{
    protected function translationKey(): string
    {
        return 'nocode::nocode.errors.'.$this->errorCode;
    }

    /** Apps are installed by a company (a group, branch or department has none of its own). */
    public static function notCompany(): self
    {
        return new self('not_company', 422);
    }

    public static function appNotOffered(): self
    {
        return new self('app_not_offered', 404);
    }

    public static function notFound(): self
    {
        return new self('install_not_found', 404);
    }

    public static function alreadyInstalled(): self
    {
        return new self('already_installed', 409);
    }

    public static function changedMeanwhile(): self
    {
        return new self('changed_meanwhile', 409);
    }

    public static function upToDate(): self
    {
        return new self('up_to_date', 409);
    }

    /** VB-5b: the app is not installed for this company. */
    public static function notInstalled(): self
    {
        return new self('not_installed', 404);
    }

    /** VB-5b: the company switched the app off (its records are kept). */
    public static function appOff(): self
    {
        return new self('app_off', 403);
    }

    public static function unknownEntity(): self
    {
        return new self('unknown_entity', 404);
    }

    public static function recordNotFound(): self
    {
        return new self('record_not_found', 404);
    }

    /** @param  array<string, mixed>  $current */
    public static function versionConflict(array $current): self
    {
        return new self('version_conflict', 409, extra: ['current' => $current]);
    }

    /** Other records link to it: it stays. */
    public static function inUse(): self
    {
        return new self('in_use', 409);
    }

    /** The company has no currency set (needed by money fields). */
    public static function noCurrency(): self
    {
        return new self('no_currency', 422);
    }

    /** VB-5b-2: the entity has no such workflow step. */
    public static function unknownStep(): self
    {
        return new self('unknown_step', 404);
    }

    /** The step does not start from the record's status. */
    public static function wrongStatus(string $status): self
    {
        return new self('wrong_status', 409, [], ['status' => $status]);
    }

    /** The record's status keeps it as it is: no change, no removal. */
    public static function locked(string $status): self
    {
        return new self('locked', 409, [], ['status' => $status]);
    }

    /** VB-5d-1: the record is in the books: no change, no removal. */
    public static function posted(): self
    {
        return new self('posted', 409);
    }

    /** The one who made the record may not take this step on it. */
    public static function notByMaker(): self
    {
        return new self('not_by_maker', 403);
    }

    /** The one who sent the record for approval may not decide on it. */
    public static function notBySubmitter(): self
    {
        return new self('not_by_submitter', 403);
    }

    /** VB-5c-2: this list keeps no papers. */
    public static function noFiles(): self
    {
        return new self('no_files', 404);
    }

    public static function fileNotFound(): self
    {
        return new self('file_not_found', 404);
    }

    /** @param  list<string>  $modules */
    public static function needsModules(array $modules): self
    {
        return new self('needs_modules', 422, ['modules' => implode(', ', $modules)], ['modules' => $modules]);
    }

    /** VB-6d: the app is now a code module; its records are read-only until they are moved into it. */
    public static function promoted(): self
    {
        return new self('promoted', 409);
    }

    /** VB-6d-2: only an app promoted to a code module has records to move. */
    public static function notPromoted(): self
    {
        return new self('not_promoted', 422);
    }

    /** VB-6d-2: the code module is not in this installation yet (deploy it first). */
    public static function moduleNotDeployed(): self
    {
        return new self('module_not_deployed', 422);
    }

    public static function alreadyMoved(): self
    {
        return new self('already_moved', 409);
    }

    /** @return list<string> the problems a refused move lists */
    public function problems(): array
    {
        return array_values((array) ($this->extra['problems'] ?? []));
    }

    /** @param  list<string>  $problems */
    public static function cannotMove(array $problems): self
    {
        return new self('cannot_move', 422, [], ['problems' => $problems]);
    }
}
