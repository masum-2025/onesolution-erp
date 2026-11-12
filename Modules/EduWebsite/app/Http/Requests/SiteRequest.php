<?php

namespace Modules\EduWebsite\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Sites\SiteResolver;
use App\Platform\Support\FreePhone;
use App\Platform\Support\Http\StrictFormRequest;
use Modules\EduWebsite\Http\Requests\Concerns\MainLocale;

/**
 * Starting a website (address, name, template, language) or changing its
 * settings (with the version seen): names per language, colours as
 * #rrggbb, contact details, logo (a picture of the site).
 */
class SiteRequest extends StrictFormRequest
{
    use MainLocale;

    protected function prepareForValidation(): void
    {
        $contact = $this->input('contact');
        if (is_array($contact) && array_key_exists('phone', $contact)) {
            $this->merge(['contact' => [...$contact, 'phone' => FreePhone::read($contact['phone'])]]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $starting = $this->isMethod('post');
        $required = $starting ? 'required' : 'sometimes';
        $locales = LanguageRegistry::codes();
        $texts = fn (string $field, int $max, bool $needed) => [
            $field => [$needed ? $required : 'sometimes', 'nullable', 'array:'.implode(',', $locales)],
            "{$field}.*" => ['nullable', 'string', 'max:'.$max],
        ];

        return [
            'base_version' => [$starting ? 'prohibited' : 'required', 'integer', 'min:1'],
            'slug' => [$required, 'string', 'min:3', 'max:63', 'regex:/^'.SiteResolver::SLUG_PATTERN.'$/'],
            ...$texts('title', 120, true),
            // The name in the main language (the one chosen now, else the site's).
            "title.{$this->nameLocale($locales, $starting)}" => [$starting ? 'required' : 'required_with:title', 'string', 'min:2', 'max:120'],
            ...$texts('tagline', 160, false),
            'template' => [$required, 'string', 'max:30'],
            'default_locale' => [$required, 'string', 'in:'.implode(',', $locales)],
            'locales' => [$starting ? 'prohibited' : 'sometimes', 'array', 'min:1'],
            'locales.*' => ['string', 'distinct', 'in:'.implode(',', $locales)],
            'theme' => ['sometimes', 'array:primary,accent'],
            'theme.primary' => ['required_with:theme', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme.accent' => ['required_with:theme', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'contact' => ['sometimes', 'array:address,hours,phone,email,map_url'],
            'contact.address' => ['nullable', 'array:'.implode(',', $locales)],
            'contact.address.*' => ['nullable', 'string', 'max:300'],
            'contact.hours' => ['nullable', 'array:'.implode(',', $locales)],
            'contact.hours.*' => ['nullable', 'string', 'max:200'],
            // Mobile or landline, Bangla digits read as 0-9 (one check for every free phone field).
            'contact.phone' => FreePhone::rules(),
            'contact.email' => ['nullable', 'email', 'max:150'],
            'contact.map_url' => ['nullable', 'url:https', 'max:500'],
            'logo_media_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'share_media_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            // A short line above every page, as written (any script, such as Arabic).
            'motto' => ['sometimes', 'nullable', 'string', 'max:160'],
        ];
    }

    /** @param list<string> $locales */
    private function nameLocale(array $locales, bool $starting): string
    {
        $asked = $this->input('default_locale');

        return is_string($asked) && in_array($asked, $locales, true) ? $asked : ($starting ? 'en' : $this->mainLocale());
    }
}
