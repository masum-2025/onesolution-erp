<?php

namespace Modules\EduWebsite\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Demo\Services\Demos;
use App\Platform\Modules\ModuleResolver;
use App\Platform\Sites\SiteResolver;
use App\Platform\Support\MoneyText;
use App\Platform\Tenancy\Exceptions\TenancyException;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Education\Services\AdmissionIntake;
use Modules\EduWebsite\Models\Site;
use Modules\EduWebsite\Services\Place;
use Modules\EduWebsite\Services\PublicSite;
use Modules\EduWebsite\Services\Sites;
use Symfony\Component\HttpFoundation\Response;

/**
 * EDU-3a: online admission on a school's published website ("/apply"):
 *
 * - the rounds taking applications now, then the form of the chosen round
 *   (the applicant, a guardian and mobile, the school's own public fields,
 *   a photo and the papers the round asks for);
 * - the SMS code, when the school asks for one (education.admission_verify_phone);
 * - the application number, and the status page (number + mobile) with a
 *   link to pay the fee online.
 *
 * Only while the site is published, the website and Education are on.
 * No session or cookie: the form carries a signed token, robots (the hidden
 * field filled, or sent within seconds) are told it went and nothing is
 * kept, and each visitor (address) may send a few an hour. Applications go
 * through Education's public service; nothing here touches its tables.
 */
class ApplyController extends Controller
{
    /** People need at least this long to fill the form. */
    public const MIN_SECONDS = 5;

    /** A form is taken for this long after its page was made. */
    public const TOKEN_HOURS = 24;

    /** Per visitor (address) an hour: applications, codes tried, status checks. */
    private const LIMITS = ['apply' => 10, 'confirm' => 20, 'status' => 30];

    public function __construct(
        private SiteResolver $resolver,
        private ModuleResolver $modules,
        private Place $place,
        private PublicSite $public,
    ) {}

    /** POST "/s/{slug}/apply[/confirm|/status]" on the app's own host. */
    public function byPath(Request $request, string $slug, ?string $step = null): Response
    {
        $slug = strtolower($slug);

        return match ($step) {
            'confirm' => $this->confirm($request, $slug, '/s/'.$slug),
            'status' => $this->status($request, $slug, '/s/'.$slug),
            default => $this->submit($request, $slug, '/s/'.$slug),
        };
    }

    /** GET "apply" (the rounds, or ?round= its form) and "apply/status". */
    public function show(Request $request, string $slug, string $path, string $base): Response
    {
        [$company, $site] = $this->site($slug);
        if ($company === null) {
            return $this->unavailable();
        }
        $locale = $this->locale($site, $request->query('lang'));
        if ($path === 'apply/status') {
            return $this->render($company, $site, $locale, $base, ['step' => 'status']);
        }
        $rounds = $this->intake()->openRounds($company);
        $chosen = collect($rounds)->firstWhere('id', (string) $request->query('round', ''));
        if ($chosen === null && count($rounds) === 1) {
            $chosen = $rounds[0];
        }

        return $chosen === null
            ? $this->render($company, $site, $locale, $base, ['step' => 'rounds', 'rounds' => $rounds])
            : $this->form($company, $site, $locale, $base, $chosen);
    }

    /** POST "apply": the form of a round, with its files. */
    public function submit(Request $request, string $slug, string $base): Response
    {
        if ($limited = $this->limited($request, 'apply')) {
            return $limited;
        }
        [$company, $site] = $this->site($slug);
        if ($company === null) {
            return $this->unavailable();
        }
        $locale = $this->locale($site, $request->input('lang'));
        // RELEASE-2: a demo school takes no applications (the form is only shown).
        if (app(Demos::class)->forOrganization($company) !== null) {
            return $this->render($company, $site, $locale, $base, ['step' => 'rounds', 'rounds' => $this->intake()->openRounds($company), 'alert' => __('demo.read_only', [], $locale)], 403);
        }
        $round = collect($this->intake()->openRounds($company))->firstWhere('id', (string) $request->input('round_id', ''));
        if ($round === null) {
            return $this->render($company, $site, $locale, $base, ['step' => 'rounds', 'rounds' => $this->intake()->openRounds($company), 'alert' => __('edu_website::public.apply_closed', [], $locale)], 409);
        }
        $old = array_map(fn ($value) => is_array($value) ? $value : (string) $value, $request->only(['name', 'name_local', 'gender', 'date_of_birth', 'previous_school', 'guardian_name', 'relation', 'phone', 'email', 'extra']));
        $again = fn (array $errors, int $status = 422) => $this->form($company, $site, $locale, $base, $round, $errors, $old, $status);

        $check = $this->check($site, $request->input('t'));
        if (filled($request->input('website')) || $check === 'fast') {
            // A robot: told it went; nothing is kept.
            return $this->render($company, $site, $locale, $base, ['step' => 'done', 'number' => null]);
        }
        if ($check === 'bad') {
            return $again(['form' => [__('edu_website::public.enquiry_expired', [], $locale)]]);
        }
        $files = array_filter((array) $request->file('files', []), fn ($file) => $file instanceof UploadedFile);
        $ui = fn (string $key, array $replace = []) => __("edu_website::public.{$key}", $replace, $locale);
        $validator = Validator::make([...$old, 'files' => $files], [
            'name' => ['required', 'string', 'max:150'],
            'name_local' => ['nullable', 'string', 'max:150'],
            'gender' => ['nullable', 'string', 'max:40'],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'previous_school' => ['nullable', 'string', 'max:150'],
            'guardian_name' => ['required', 'string', 'max:150'],
            'relation' => ['required', 'string', 'max:40'],
            'phone' => ['required', 'string', 'max:30'],
            'email' => ['nullable', 'email:rfc', 'max:190'],
            'extra' => ['nullable', 'array', 'max:50'],
            'files' => ['array', 'max:13'],
            'files.photo' => ['sometimes', 'file', 'mimetypes:'.implode(',', AdmissionIntake::PHOTO_MIMES), 'max:'.AdmissionIntake::PHOTO_KB],
            'files.*' => ['file', 'mimetypes:'.implode(',', AdmissionIntake::PAPER_MIMES), 'max:'.AdmissionIntake::PAPER_KB],
        ], [
            'required' => $ui('enquiry_required'), 'max' => $ui('enquiry_too_long'),
            'files.photo.mimetypes' => $ui('apply_bad_photo', ['kb' => AdmissionIntake::PHOTO_KB]), 'files.photo.max' => $ui('apply_bad_photo', ['kb' => AdmissionIntake::PHOTO_KB]),
            'files.*.mimetypes' => $ui('apply_bad_paper', ['kb' => AdmissionIntake::PAPER_KB]), 'files.*.max' => $ui('apply_bad_paper', ['kb' => AdmissionIntake::PAPER_KB]),
            'files.*.file' => $ui('apply_bad_paper', ['kb' => AdmissionIntake::PAPER_KB]),
            'date_of_birth.date_format' => $ui('apply_bad_date'), 'date_of_birth.before' => $ui('apply_bad_date'),
            'email' => $ui('apply_bad_email'),
        ]);
        if ($validator->fails()) {
            return $again($validator->errors()->toArray());
        }
        $data = $validator->validated();
        unset($data['files']);
        $data = array_map(fn ($value) => $value === '' ? null : $value, $data);

        try {
            $made = $this->inLocale($locale, fn () => $this->intake()->apply($company, ['round_id' => $round['id'], ...$data], $files, $locale));
        } catch (ValidationException $invalid) {
            return $again($invalid->errors());
        } catch (TenancyException $refused) {
            return $again(['form' => [$this->inLocale($locale, fn () => $refused->userMessage())]], $refused->status());
        }
        $admission = $made['admission'];

        return $made['confirm']
            ? $this->render($company, $site, $locale, $base, ['step' => 'code', 'number' => $admission->number])
            : $this->render($company, $site, $locale, $base, ['step' => 'done', 'number' => $admission->number, 'waiting' => $admission->status === 'waiting', 'fee' => $this->fee($admission->feeDue(), $round, $locale)]);
    }

    /** POST "apply/confirm": the SMS code. */
    public function confirm(Request $request, string $slug, string $base): Response
    {
        if ($limited = $this->limited($request, 'confirm')) {
            return $limited;
        }
        [$company, $site] = $this->site($slug);
        if ($company === null) {
            return $this->unavailable();
        }
        $locale = $this->locale($site, $request->input('lang'));
        $number = mb_substr(trim((string) $request->input('number', '')), 0, 40);
        try {
            $admission = $this->inLocale($locale, fn () => $this->intake()->confirm($company, $number, mb_substr((string) $request->input('code', ''), 0, 12)));
        } catch (ValidationException $invalid) {
            return $this->render($company, $site, $locale, $base, ['step' => 'code', 'number' => $number, 'errors' => $invalid->errors()], 422);
        }
        $round = collect($this->intake()->openRounds($company))->firstWhere('id', $admission->round_id);

        return $this->render($company, $site, $locale, $base, ['step' => 'done', 'number' => $admission->number, 'waiting' => $admission->status === 'waiting', 'fee' => $round === null ? null : $this->fee($admission->feeDue(), $round, $locale)]);
    }

    /** POST "apply/status": the applicant's own application, by number and mobile. */
    public function status(Request $request, string $slug, string $base): Response
    {
        if ($limited = $this->limited($request, 'status')) {
            return $limited;
        }
        [$company, $site] = $this->site($slug);
        if ($company === null) {
            return $this->unavailable();
        }
        $locale = $this->locale($site, $request->input('lang'));
        $old = ['number' => mb_substr(trim((string) $request->input('number', '')), 0, 40), 'phone' => mb_substr(trim((string) $request->input('phone', '')), 0, 30)];
        $found = $old['number'] === '' || $old['phone'] === '' ? null : $this->inLocale($locale, fn () => $this->intake()->status($company, $old['number'], $old['phone'], $locale));
        if ($found !== null && $found['pay_url'] !== null) {
            // The payment page lives on the app's own host.
            $found['pay_url'] = url($found['pay_url']);
        }

        return $this->render($company, $site, $locale, $base, ['step' => 'status', 'old' => $old, 'found' => $found, 'missing' => $found === null], $found === null ? 404 : 200);
    }

    // ---------------------------------------------------------------- inside

    /** "{time}.{signature}" for this site's application form. */
    public function token(Site $site, ?int $at = null): string
    {
        $at ??= now()->getTimestamp();

        return $at.'.'.hash_hmac('sha256', "edu_website.apply|{$site->getKey()}|{$at}", (string) config('app.key'));
    }

    /** ok, fast (a robot), or bad (not this site's form, or too old). */
    private function check(Site $site, mixed $token): string
    {
        if (! is_string($token) || preg_match('/^(\d{9,11})\.([0-9a-f]{64})$/', $token, $match) !== 1
            || ! hash_equals($this->token($site, (int) $match[1]), $token)) {
            return 'bad';
        }
        $age = now()->getTimestamp() - (int) $match[1];
        if ($age > self::TOKEN_HOURS * 3600 || $age < -60) {
            return 'bad';
        }

        return $age < self::MIN_SECONDS ? 'fast' : 'ok';
    }

    /** The company and its published site, while the website and Education are on. */
    private function site(string $slug): array
    {
        $company = $this->resolver->find(Sites::MODULE, $slug)?->organization;
        if ($company === null || ! class_exists(AdmissionIntake::class) || ! $this->modules->isEnabled(Sites::MODULE, $company) || ! $this->modules->isEnabled('education', $company)) {
            return [null, null];
        }
        $site = $this->place->query(Site::class, $company)->first();

        return $site?->status === Site::PUBLISHED ? [$company, $site] : [null, null];
    }

    private function intake(): AdmissionIntake
    {
        return app(AdmissionIntake::class);
    }

    private function locale(Site $site, mixed $asked): string
    {
        return $this->public->locale($site, is_string($asked) ? $asked : null);
    }

    /** Messages from Education in the visitor's language. */
    private function inLocale(string $locale, callable $callback): mixed
    {
        $before = App::getLocale();
        App::setLocale($locale);
        try {
            return $callback();
        } finally {
            App::setLocale($before);
        }
    }

    private function limited(Request $request, string $what): ?Response
    {
        if (RateLimiter::tooManyAttempts($key = "edu-website-apply-{$what}:".$request->ip(), self::LIMITS[$what])) {
            return response('', 429, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 3600);

        return null;
    }

    /** @param  array<string, mixed>  $round */
    private function fee(int $dueMinor, array $round, string $locale): ?string
    {
        return $dueMinor > 0 ? MoneyText::shown($dueMinor, $round['currency'], $locale) : null;
    }

    /**
     * @param  array<string, mixed>  $round
     * @param  array<string, list<string>>  $errors
     * @param  array<string, mixed>  $old
     */
    private function form(Organization $company, Site $site, string $locale, string $base, array $round, array $errors = [], array $old = [], int $status = 200): Response
    {
        return $this->render($company, $site, $locale, $base, [
            'step' => 'form', 'round' => $round, 'form' => $this->intake()->form($company), 'token' => $this->token($site),
            'fee' => $this->fee((int) $round['fee_minor'], $round, $locale), 'errors' => $errors, 'old' => $old,
        ], $status);
    }

    /** @param  array<string, mixed>  $apply */
    private function render(Organization $company, Site $site, string $locale, string $base, array $apply, int $status = 200): Response
    {
        $frame = $this->public->frame($company, $site, $this->public->pages($company, $site, false), $locale, $base);
        $frame['css'] = $this->public->css($frame['theme'], $base);
        $response = response()->view('edu_website::apply', [...$frame, 'page' => null, 'apply' => $apply], $status);

        return app(PublicSiteController::class)->guarded($response, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }

    private function unavailable(): Response
    {
        return app(PublicSiteController::class)->unavailable();
    }
}
