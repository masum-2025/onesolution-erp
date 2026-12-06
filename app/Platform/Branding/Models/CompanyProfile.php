<?php

namespace App\Platform\Branding\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * What a company prints on its invoices, receipts and reports (BR-1). The
 * logo is on the private disk and served by /company-logos/{organization}.
 */
#[Table('company_profiles')]
#[Fillable(['name', 'address', 'phone', 'email', 'website', 'registrations', 'footer', 'show_logo'])]
class CompanyProfile extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'address' => 'array',
            'registrations' => 'array',
            'footer' => 'array',
            'show_logo' => 'boolean',
            'version' => 'integer',
        ];
    }
}
