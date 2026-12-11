<?php

namespace App\Platform\Access;

use App\Platform\Modules\ModuleRegistry;
use App\Platform\Studio\Services\RuntimeApps;
use App\Platform\Tenancy\Context\CurrentContext;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * SHOW-4: says why an action was refused: which permission is missing, who
 * can give it and how. It only explains; AccessResolver alone decides.
 *
 * Portal users, support staff and connected providers get the general text:
 * a client's permissions and modules are not theirs to know. No person's
 * name and no other unit's name is ever given. Scoped per request or job.
 */
class RefusalExplainer
{
    private const DEFAULT_TEXT = 'This action is unauthorized.';

    private const MOST_SHOWN = 5;

    /** @var list<string> permissions refused in a row, for the same target, since the last one allowed */
    private array $refused = [];

    private ?Organization $target = null;

    public function __construct(
        private CurrentContext $context,
        private AccessResolver $access,
        private PermissionCatalog $catalog,
        private ModuleRegistry $modules,
        private RuntimeApps $apps,
    ) {}

    /**
     * Remembers a permission check, so a bare abort(403) right after
     * Gate::any([...]) can be explained too.
     */
    public function checked(string $permission, ?Organization $target, bool $allowed): void
    {
        if ($allowed || $this->target?->getKey() !== $target?->getKey()) {
            $this->refused = [];
        }
        $this->target = $target;
        if (! $allowed) {
            $this->refused = array_values(array_unique([...$this->refused, $permission]));
        }
    }

    /**
     * The answer to a refused request; null leaves it as it is (it has its
     * own text, or there is nothing to explain).
     */
    public function render(HttpException $exception): ?JsonResponse
    {
        if ($exception->getStatusCode() !== 403) {
            return null;
        }

        $previous = $exception->getPrevious();
        $response = $previous instanceof AuthorizationException ? $previous->response() : null;

        $answer = match (true) {
            $response instanceof RefusedPermission => $this->explain($response->permissions, $response->target),
            $response === null && in_array($exception->getMessage(), ['', self::DEFAULT_TEXT, __('tenancy.errors.forbidden')], true) => $this->explain($this->refused, $this->target),
            default => null,
        };

        return $answer === null ? null : response()->json($answer, 403, $exception->getHeaders());
    }

    /**
     * @param  list<string>  $permissions  any one of them would have been enough
     * @return array{message: string, code: string, missing: list<array{key: string, label: string, module: string}>}|null
     */
    public function explain(array $permissions, ?Organization $target): ?array
    {
        if ($target === null || ! $this->context->hasOrganization()
            || $this->access->isPortal() || $this->context->isSupport() || $this->context->isConnection()) {
            return null;
        }

        // Another partner's no-code app is unknown to this company, its name too.
        $own = $this->context->organization();
        $permissions = array_values(array_filter(
            $permissions,
            fn (string $key) => $this->catalog->has($key) && ! $this->apps->hiddenFrom($key, $own->partner_id),
        ));
        if ($permissions === []) {
            return null;
        }

        if (! $this->access->manages($target)) {
            return $this->answer('outside_unit', __('access.refused.outside_unit', ['organization' => $own->displayName()]));
        }

        $usable = array_values(array_filter($permissions, fn (string $key) => $this->access->moduleEnabled($key, $target)));
        if ($usable === []) {
            return $this->answer('module_disabled', __('modules.errors.module_disabled', ['module' => $this->moduleLabel($permissions[0])]));
        }

        // An owner lacks a permission only because of a separation-of-duties pair.
        foreach ($this->access->isOwner() || count($usable) === 1 ? $usable : [] as $key) {
            $other = $this->access->separatedFrom($key);
            if ($other !== null) {
                return $this->answer('permission_separated', __('access.refused.'.($this->access->isOwner() ? 'separated_owner' : 'separated'), [
                    'permission' => $this->label($key),
                    'other' => $this->label($other),
                ]), [$key]);
            }
        }

        $usable = array_slice($usable, 0, self::MOST_SHOWN);
        $names = array_map(fn (string $key) => '"'.$this->label($key).'" ('.$this->moduleLabel($key).')', $usable);

        return $this->answer(
            'permission_missing',
            __(count($usable) === 1 ? 'access.refused.missing' : 'access.refused.missing_any', ['permissions' => implode(', ', $names)]),
            $usable,
        );
    }

    /**
     * @param  list<string>  $missing
     * @return array{message: string, code: string, missing: list<array{key: string, label: string, module: string}>}
     */
    private function answer(string $code, string $message, array $missing = []): array
    {
        return [
            'message' => $message,
            'code' => $code,
            'missing' => array_map(fn (string $key) => ['key' => $key, 'label' => $this->label($key), 'module' => $this->moduleLabel($key)], $missing),
        ];
    }

    private function label(string $key): string
    {
        return $this->catalog->has($key) ? $this->catalog->get($key)->label() : $key;
    }

    private function moduleLabel(string $key): string
    {
        $permission = $this->catalog->get($key);

        return $permission->isCore() ? __('access.groups.'.$permission->group) : $this->modules->get($permission->moduleKey)->label();
    }
}
