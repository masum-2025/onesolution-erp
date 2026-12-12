<?php

namespace Modules\Hrm\Http\Requests;

use App\Platform\Support\Digits;
use App\Platform\Support\FreePhone;
use App\Platform\Support\Http\StrictFormRequest;
use Modules\Hrm\Services\EmployeeCodes;

/**
 * Hiring someone. Which kinds of employment are offered and which details
 * are required are rules of the unit (checked by EmployeeLifecycle).
 */
class HireEmployeeRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function detailRules(): array
    {
        return [
            'full_name' => ['string', 'min:2', 'max:150'],
            'full_name_local' => ['nullable', 'string', 'max:150'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', 'string', 'in:female,male,other,undisclosed'],
            'phone' => FreePhone::rules(),
            'email' => ['nullable', 'email', 'max:190'],
            'address' => ['nullable', 'array:line1,line2,city,district,postcode,country'],
            'address.*' => ['nullable', 'string', 'max:150'],
            'emergency_contact' => ['nullable', 'array:name,relation,phone'],
            'emergency_contact.*' => ['nullable', 'string', 'max:100'],
            'national_id' => ['nullable', 'string', 'max:40'],
            'tax_id' => ['nullable', 'string', 'max:40'],
            'employment_type' => ['string', 'max:30'],
            'manager_id' => ['nullable', 'string', 'size:26'],
            // Extra fields, key => value; checked against the unit's fields by CustomFields.
            'custom' => ['nullable', 'array', 'max:100'],
        ];
    }

    /** Phone numbers typed with Bangla digits read as 0-9 before the checks (EB-8). */
    public static function latinPhones(array $input): array
    {
        $out = [];
        if (is_string($input['phone'] ?? null)) {
            $out['phone'] = Digits::latin($input['phone']);
        }
        if (is_array($input['emergency_contact'] ?? null) && is_string($input['emergency_contact']['phone'] ?? null)) {
            $out['emergency_contact'] = [...$input['emergency_contact'], 'phone' => Digits::latin($input['emergency_contact']['phone'])];
        }

        return $out;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(self::latinPhones($this->all()));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = self::detailRules();
        $rules['full_name'] = ['required', ...$rules['full_name']];
        $rules['employment_type'] = ['required', ...$rules['employment_type']];

        return [
            ...$rules,
            // The unit they work in (the route's organization when left out).
            'organization_id' => ['nullable', 'string', 'size:26'],
            'position_id' => ['nullable', 'string', 'size:26'],
            'joined_on' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:500'],
            // A code typed in by hand (rule hrm.employee_code_manual); left out, the format gives the next one.
            'employee_code' => ['nullable', 'string', 'regex:'.EmployeeCodes::MANUAL_PATTERN],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['employee_code.regex' => __('hrm::hrm.validation.code_format')];
    }
}
