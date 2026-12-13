<?php

namespace App\Platform\Notifications\Http\Requests;

use App\Platform\Notifications\Models\CompanyMailServer;
use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Validation\Rule;

/**
 * A company's own mail server (MAIL-CO). The password is asked for the
 * first time only; left empty later, the saved one stays.
 */
class CompanyMailServerRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $first = (int) $this->input('base_version') === 0;

        return [
            'base_version' => ['required', 'integer', 'min:0'],
            // A host name or an address; never a URL or a port.
            'host' => ['required', 'string', 'max:190', 'regex:/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$|^[0-9.]{7,15}$/'],
            'port' => ['required', 'integer', Rule::in(CompanyMailServer::PORTS)],
            'encryption' => ['required', 'string', Rule::in(CompanyMailServer::ENCRYPTIONS)],
            'username' => ['required', 'string', 'max:190', 'regex:/^[^\s<>]+$/'],
            'password' => [$first ? 'required' : 'nullable', 'string', 'max:190'],
            'from_address' => ['required', 'email', 'max:190'],
            'from_name' => ['nullable', 'string', 'max:120', 'regex:/^[^<>"\r\n]+$/u'],
            'reply_to' => ['nullable', 'email', 'max:190'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'host.regex' => __('notifications.validation.smtp_host'),
            'port.in' => __('notifications.validation.smtp_port'),
        ];
    }
}
