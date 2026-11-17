<?php

namespace Modules\Library\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A title in the catalogue (name per language), its price and a private cover. */
#[Fillable(['organization_id', 'authors', 'isbn', 'publisher', 'edition', 'language', 'subject', 'shelf', 'price_minor', 'currency', 'is_active', 'created_by', 'version'])]
class Book extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $table = 'library_books';

    /** @var list<string> */
    public array $translatable = ['title'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['price_minor' => 'integer', 'is_active' => 'boolean', 'version' => 'integer'];
    }
}
