<?php

namespace App\Platform\Install\Http;

use App\Platform\Install\Installation;
use App\Platform\Install\InstallSettings;
use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The web installer's form. "check" tests the database (and Redis) only;
 * "install" needs every field. Both need the install token from the server.
 * Errors re-show the page (there is no session to flash them into yet).
 */
class InstallRequest extends StrictFormRequest
{
    /** Fields the "check" button needs. */
    private const CHECK_FIELDS = ['app_url', 'app_env', 'locale', 'db_driver', 'db_host', 'db_port', 'db_database', 'db_username', 'db_password', 'services', 'redis_host', 'redis_port', 'redis_password'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = InstallSettings::rules();
        if ($this->input('action') === 'check') {
            // The other fields may still be empty; keep them allowed but optional.
            $rules = array_map(fn () => ['nullable'], $rules);
            $rules = array_merge($rules, Arr::only(InstallSettings::rules(), self::CHECK_FIELDS));
        }

        return $rules + [
            'action' => ['required', Rule::in(['check', 'install'])],
            'token' => ['required', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            ...parent::after(),
            function (Validator $validator) {
                $token = (string) $this->input('token');
                if ($token !== '' && ! hash_equals(app(Installation::class)->token(), trim($token))) {
                    $validator->errors()->add('token', __('install.errors.token'));
                }
            },
        ];
    }

    protected function failedValidation(ValidatorContract $validator): void
    {
        throw new HttpResponseException(app(InstallController::class)->page(
            InstallSettings::from($this->all())->publicValues(),
            $validator->errors()->toArray(),
            status: 422,
        ));
    }
}
