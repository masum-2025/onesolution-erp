<?php

namespace Modules\NoCode\Runtime;

use App\Platform\Modules\Generator\ModuleDefinition;
use App\Platform\Studio\Models\StudioPublication;
use App\Platform\Tenancy\Models\Organization;
use Modules\NoCode\Exceptions\NoCodeException;
use Modules\NoCode\Models\Install;

/**
 * Where a runtime call works (VB-5b): the unit in the address, its company,
 * the company's install of the app, the approved version it runs (read as a
 * blueprint) and, for record calls, one entity of it. Built only by Apps.
 */
final readonly class Workspace
{
    /**
     * @param  list<string>  $units  the unit and every unit below it
     * @param  array<string, mixed>|null  $entity  the normalised entity (ModuleDefinition::entities())
     */
    public function __construct(
        public Organization $unit,
        public Organization $company,
        public array $units,
        public Install $install,
        public StudioPublication $publication,
        public ModuleDefinition $definition,
        public ?array $entity = null,
        public bool $promoted = false,
    ) {}

    /** VB-6d: the app is now a code module; its records here are read-only until they are moved. */
    public function assertWritable(): void
    {
        if ($this->promoted) {
            throw NoCodeException::promoted();
        }
    }

    public function app(): string
    {
        return $this->install->app_key;
    }

    /** A permission of the app ("{app}.view"). */
    public function permission(string $name): string
    {
        return $this->app().'.'.$name;
    }

    public function entityName(): string
    {
        return (string) $this->entity['name'];
    }

    /** @return array<string, array<string, mixed>> */
    public function fields(): array
    {
        return $this->entity['fields'];
    }

    /** @param  array<string, mixed>  $entity */
    public function with(array $entity): self
    {
        return new self($this->unit, $this->company, $this->units, $this->install, $this->publication, $this->definition, $entity, $this->promoted);
    }
}
