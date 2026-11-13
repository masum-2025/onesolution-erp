<?php

namespace Modules\Notices\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\Notices\Exceptions\NoticeException;
use Modules\Notices\Models\Template;

/**
 * Wording kept for reuse by the company: a name, a title and a body per
 * language, with fields ({student_name}, {due_amount}…). Removing one never
 * touches notices already written from it.
 */
class Templates
{
    public function __construct(private Place $place) {}

    /** @param  array<string, mixed>  $data  name, title, body, is_active; base_version when changing */
    public function save(Organization $company, ?Template $template, array $data): Template
    {
        foreach (['title', 'body'] as $field) {
            foreach ($data[$field] ?? [] as $locale => $text) {
                if (($unknown = Fields::unknown((string) $text)) !== []) {
                    throw NoticeException::invalid('unknown_field', "{$field}.{$locale}", ['field' => '{'.$unknown[0].'}']);
                }
            }
        }

        return $this->place->transaction($company, function () use ($company, $template, $data) {
            if ($template !== null) {
                $template = $this->locked($company, $template, (int) ($data['base_version'] ?? 0));
            }
            $template ??= new Template(['organization_id' => $company->getKey(), 'version' => 0]);
            $template->fill(array_intersect_key($data, array_flip(['is_active'])));
            foreach (['name', 'title', 'body'] as $field) {
                if (array_key_exists($field, $data)) {
                    $template->putTexts($field, array_filter($data[$field], fn ($text) => trim((string) $text) !== ''));
                }
            }
            $template->forceFill(['version' => $template->version + 1])->save();

            return $template;
        });
    }

    public function remove(Organization $company, Template $template, int $baseVersion): void
    {
        $this->place->transaction($company, fn () => $this->locked($company, $template, $baseVersion)->delete());
    }

    private function locked(Organization $company, Template $template, int $baseVersion): Template
    {
        /** @var Template $found */
        $found = $this->place->query(Template::class, $company)->whereKey($template->getKey())->lockForUpdate()->firstOrFail();
        if ($found->version !== $baseVersion) {
            throw NoticeException::versionConflict(['version' => $found->version]);
        }

        return $found;
    }
}
