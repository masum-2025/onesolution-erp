<?php

namespace Modules\Library\Models;

use App\Platform\Support\HasTranslatedTexts;
use App\Platform\Tenancy\Concerns\BelongsToOrganization;
use App\Platform\Tenancy\Databases\UsesTenantDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** An e-book file for everyone or one class and subject, kept privately. */
#[Fillable(['organization_id', 'authors', 'edition', 'language', 'level_id', 'subject_id', 'file_path', 'file_mime', 'file_bytes', 'cover_path', 'cover_mime', 'is_active', 'created_by', 'version'])]
class Ebook extends Model
{
    use BelongsToOrganization, HasTranslatedTexts, HasUlids, UsesTenantDatabase;

    protected $table = 'library_ebooks';

    /** @var list<string> */
    public array $translatable = ['title'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['file_bytes' => 'integer', 'is_active' => 'boolean', 'version' => 'integer'];
    }
}
