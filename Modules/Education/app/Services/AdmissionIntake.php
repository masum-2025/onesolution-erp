<?php

namespace Modules\Education\Services;

use App\Platform\Notifications\Services\Notifier;
use App\Platform\Payments\PaymentCollectables;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Support\Digits;
use App\Platform\Support\MoneyText;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Education\Exceptions\EducationException;
use Modules\Education\Models\Admission;
use Modules\Education\Models\AdmissionFile;
use Modules\Education\Models\AdmissionRound;
use Modules\Education\Models\Level;
use Modules\Education\Models\ListItem;
use Modules\Education\Models\Program;
use Modules\Education\Models\Session;
use Modules\Education\Payments\AdmissionFeeCollectable;

/**
 * EDU-3a: online applications, Education's public service for the website
 * (EduWebsite shows the form; nothing here knows how a page looks).
 *
 * - Only an open round inside its dates takes applications, and only while
 *   education.online_admission_open is on at its campus.
 * - The phone is kept as a keyed hash for limits: at most
 *   education.admission_max_per_phone applications to a round, and the same
 *   child (same name) once while undecided. A full round puts new
 *   applications on the waiting list.
 * - With education.admission_verify_phone on, the guardian confirms an SMS
 *   code first; until then the office does not see the application, and it
 *   is removed after CONFIRM_HOURS. With it off, it reaches the office at once.
 * - Photo and papers are checked (kind and size) and kept on the private disk.
 * - The applicant sees only their own application, by its number and phone.
 * - The fee (the round's) is paid through the company's own online payments.
 */
class AdmissionIntake
{
    public const CONFIRM_HOURS = 24;

    public const MAX_TRIES = 5;

    public const PHOTO_KB = 2048;

    public const PAPER_KB = 5120;

    public const PHOTO_MIMES = ['image/jpeg', 'image/png'];

    public const PAPER_MIMES = ['image/jpeg', 'image/png', 'application/pdf'];

    public function __construct(
        private Education $education,
        private Admissions $admissions,
        private AdmissionRounds $rounds,
        private Students $students,
        private Fields $fields,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private Notifier $notifier,
        private PaymentCollectables $collectables,
    ) {}

    /**
     * The rounds taking applications now, with what the form needs.
     *
     * @return list<array<string, mixed>>
     */
    public function openRounds(Organization $company): array
    {
        $rounds = $this->education->query(AdmissionRound::class, $company)->where('status', 'open')->orderBy('closes_on')->get()
            ->filter(fn (AdmissionRound $round) => $this->rounds->taking($company, $round))->values();
        if ($rounds->isEmpty()) {
            return [];
        }
        $names = fn (string $model, string $column) => $this->education->query($model, $company)->whereKey($rounds->pluck($column)->unique()->all())->get()->keyBy('id');
        [$levels, $programs, $sessions] = [$names(Level::class, 'level_id'), $names(Program::class, 'program_id'), $names(Session::class, 'session_id')];

        return $rounds->map(fn (AdmissionRound $round) => [
            'id' => $round->getKey(),
            'name' => $round->texts('name'),
            'instructions' => $round->texts('instructions'),
            'level' => $levels->get($round->level_id)?->texts('name') ?? [],
            'program' => $programs->get($round->program_id)?->texts('name') ?? [],
            'session' => $sessions->get($round->session_id)?->texts('name') ?? [],
            'opens_on' => $round->opens_on->toDateString(),
            'closes_on' => $round->closes_on->toDateString(),
            'test_on' => $round->test_on?->toDateString(),
            'fee_minor' => $round->fee_minor,
            'currency' => $round->currency_code,
            'documents' => $round->documents ?? [],
            'photo_required' => $round->photo_required,
            'full' => $round->seats !== null && $this->rounds->admitted($company, $round) >= $round->seats,
        ])->all();
    }

    /**
     * What the form asks besides the fixed questions: genders and relations
     * (the institution's lists) and its own admission fields (not the private ones,
     * which the office takes at the desk).
     *
     * @return array{genders: list<array{key: string, name: array<string, string>}>, relations: list<array{key: string, name: array<string, string>}>, fields: list<array<string, mixed>>}
     */
    public function form(Organization $company): array
    {
        $list = fn (string $kind) => $this->education->query(ListItem::class, $company)->where('kind', $kind)->where('is_active', true)->orderBy('sort_order')->get()
            ->map(fn (ListItem $item) => ['key' => $item->key, 'name' => $item->texts('name')])->values()->all();

        return [
            'genders' => $list('gender'),
            'relations' => $list('relation'),
            'fields' => $this->fields->of($company, 'admission')->where('is_sensitive', false)->map(fn ($field) => $this->fields->values($field))->values()->all(),
        ];
    }

    /**
     * Take an application. The caller has checked the shape (lengths, file
     * kinds and sizes); this checks the round, the phone, the lists, the
     * own fields, the limits and the papers asked for.
     *
     * @param  array{round_id: string, name: string, name_local?: string|null, gender?: string|null, date_of_birth?: string|null, previous_school?: string|null, guardian_name: string, relation: string, phone: string, email?: string|null, extra?: array<string, mixed>}  $data
     * @param  array<string, UploadedFile>  $files  "photo" and the round's paper keys.
     * @return array{admission: Admission, confirm: bool}
     */
    public function apply(Organization $company, array $data, array $files, string $locale): array
    {
        /** @var AdmissionRound|null $round */
        $round = $this->education->query(AdmissionRound::class, $company)->whereKey($data['round_id'])->first();
        if ($round === null || ! $this->rounds->taking($company, $round)) {
            throw EducationException::roundClosed();
        }
        $phone = $this->students->phone($company, $data['phone'], 'phone');
        $this->checkLists($company, $data);
        $this->checkPapers($round, $files);
        $unit = Organization::query()->findOrFail($round->unit_id);
        $context = $this->contexts->forOrganization($unit);
        $confirm = (bool) $this->rules->get('education.admission_verify_phone', $context);
        $max = (int) $this->rules->get('education.admission_max_per_phone', $context);
        $hash = Admission::phoneHash($phone);
        $code = $confirm ? (string) random_int(100000, 999999) : null;
        $stored = [];

        try {
            $admission = $this->education->transaction($company, function () use ($company, $round, $data, $files, $locale, $phone, $hash, $max, $confirm, $code, &$stored) {
                // One at a time per round: the limits and the seats are counted inside.
                $round = $this->education->query(AdmissionRound::class, $company)->whereKey($round->getKey())->lockForUpdate()->firstOrFail();
                $same = $this->education->query(Admission::class, $company)->where('round_id', $round->getKey())->where('phone_hash', $hash)->get(['id', 'applicant', 'status']);
                $name = mb_strtolower(trim($data['name']));
                if ($same->contains(fn (Admission $other) => ! in_array($other->status, ['rejected', 'withdrawn'], true) && mb_strtolower(trim((string) ($other->applicant['name'] ?? ''))) === $name)) {
                    throw EducationException::alreadyApplied();
                }
                if ($same->count() >= $max) {
                    throw EducationException::tooManyApplications($max);
                }
                $full = $round->seats !== null && $this->rounds->admitted($company, $round) >= $round->seats;

                $admission = $this->admissions->create($company, $round->unit_id, [
                    'program_id' => $round->program_id, 'level_id' => $round->level_id, 'session_id' => $round->session_id,
                    'applicant' => [
                        'name' => trim($data['name']),
                        'name_local' => trim((string) ($data['name_local'] ?? '')) ?: null,
                        'gender' => $data['gender'] ?? null,
                        'date_of_birth' => $data['date_of_birth'] ?? null,
                        'previous_school' => trim((string) ($data['previous_school'] ?? '')) ?: null,
                        'email' => $data['email'] ?? null,
                        'guardians' => [['name' => trim($data['guardian_name']), 'phone' => $phone, 'relation' => $data['relation'], 'is_primary' => true]],
                        'extra' => $this->publicExtra($company, (array) ($data['extra'] ?? [])),
                    ],
                ], null, 'online', null, [
                    'round_id' => $round->getKey(), 'phone_hash' => $hash, 'fee_minor' => $round->fee_minor, 'locale' => $locale,
                    'confirmed_at' => $confirm ? null : now(), 'status' => $full ? 'waiting' : 'applied',
                ]);
                if ($code !== null) {
                    $admission->forceFill(['code_hash' => $this->codeHash($admission, $code)])->save();
                }
                foreach ($files as $kind => $file) {
                    $path = $file->storeAs("education/admissions/{$company->getKey()}/{$admission->getKey()}", Str::ulid()->toBase32().'.'.($file->guessExtension() ?: 'bin'), 'local');
                    $stored[] = $path;
                    (new AdmissionFile)->fill([
                        'organization_id' => $company->getKey(), 'admission_id' => $admission->getKey(), 'kind' => $kind,
                        'path' => $path, 'mime' => (string) $file->getMimeType(), 'size' => (int) $file->getSize(),
                    ])->save();
                }

                return $admission;
            });
        } catch (\Throwable $failed) {
            Storage::disk('local')->delete($stored);
            throw $failed;
        }

        DB::afterCommit(fn () => $code !== null
            ? $this->tell($company, $admission, 'education.admission_code', ['code' => $code, 'minutes' => (string) (self::CONFIRM_HOURS * 60)])
            : $this->tell($company, $admission, 'education.admission_received'));

        return ['admission' => $admission, 'confirm' => $confirm];
    }

    /**
     * The SMS code for an application not confirmed yet. A few tries; a wrong
     * code, an unknown number or an old application give the same answer.
     */
    public function confirm(Organization $company, string $number, string $code): Admission
    {
        $code = Digits::latin(trim($code));
        $wrong = fn () => ValidationException::withMessages(['code' => __('education::education.validation.admission_code')]);

        $admission = $this->education->transaction($company, function () use ($company, $number, $code, $wrong) {
            /** @var Admission|null $admission */
            $admission = $this->education->query(Admission::class, $company)->where('number', trim($number))->where('source', 'online')
                ->whereNull('confirmed_at')->where('created_at', '>=', now()->subHours(self::CONFIRM_HOURS))->lockForUpdate()->first();
            if ($admission === null || $admission->code_hash === null || $admission->code_tries >= self::MAX_TRIES) {
                return null;
            }
            if (! hash_equals($admission->code_hash, $this->codeHash($admission, $code))) {
                $admission->forceFill(['code_tries' => $admission->code_tries + 1])->save();

                return null;
            }
            $admission->forceFill(['confirmed_at' => now(), 'code_hash' => null])->save();

            return $admission;
        });
        if ($admission === null) {
            throw $wrong();
        }
        $this->tell($company, $admission, 'education.admission_received');

        return $admission;
    }

    /**
     * The applicant's own application: by its number and the guardian's phone,
     * or null (one answer for every mismatch).
     *
     * @return array<string, mixed>|null
     */
    public function status(Organization $company, string $number, string $phone, string $locale): ?array
    {
        $normalized = trim($phone) === '' ? null : rescue(fn () => $this->students->phone($company, $phone, 'phone'), null, false);
        if ($normalized === null) {
            return null;
        }
        /** @var Admission|null $admission */
        $admission = $this->education->query(Admission::class, $company)->where('number', trim($number))->where('source', 'online')
            ->where('phone_hash', Admission::phoneHash($normalized))->whereNotNull('confirmed_at')->first();
        if ($admission === null) {
            return null;
        }
        $round = $admission->round_id === null ? null : $this->education->query(AdmissionRound::class, $company)->find($admission->round_id);
        $level = $this->education->query(Level::class, $company)->find($admission->level_id);
        $due = in_array($admission->status, Admission::FINAL, true) ? 0 : $admission->feeDue();
        $currency = $round?->currency_code;

        return [
            'number' => $admission->number,
            'name' => (string) ($admission->applicant['name'] ?? ''),
            'status' => $admission->status,
            'round' => $round?->textIn('name', $locale) ?? '',
            'level' => $level?->textIn('name', $locale) ?? '',
            'test_on' => $round?->test_on?->toDateString(),
            'applied_on' => $admission->created_at?->toDateString(),
            'fee_due' => $due > 0 && $currency !== null ? MoneyText::shown($due, $currency, $locale) : null,
            'pay_url' => $due > 0 ? $this->payLink($company, $admission, $locale) : null,
        ];
    }

    /** A short-lived signed link to pay the fee, when online payments take it here. */
    public function payLink(Organization $company, Admission $admission, ?string $locale = null): ?string
    {
        if (! $this->collectables->usable(AdmissionFeeCollectable::KIND, $company) || $admission->feeDue() === 0) {
            return null;
        }

        return URL::temporarySignedRoute('education.admission-pay', now()->addHours(2), [
            'organization' => $company->getKey(), 'admission' => $admission->getKey(), ...($locale === null ? [] : ['lang' => $locale]),
        ], absolute: false);
    }

    /** Online applications never confirmed in time are removed, with their files. */
    public function prune(Organization $company): int
    {
        $old = $this->education->query(Admission::class, $company)->where('source', 'online')->whereNull('confirmed_at')
            ->where('created_at', '<', now()->subHours(self::CONFIRM_HOURS))->pluck('id')->all();
        if ($old === []) {
            return 0;
        }
        $files = $this->education->query(AdmissionFile::class, $company)->whereIn('admission_id', $old);
        Storage::disk('local')->delete($files->pluck('path')->all());
        $this->education->transaction($company, function () use ($company, $old) {
            $this->education->query(AdmissionFile::class, $company)->whereIn('admission_id', $old)->delete();
            $this->education->query(Admission::class, $company)->whereKey($old)->delete();
        });

        return count($old);
    }

    /**
     * An SMS to the applicant's guardian (in the language they applied in).
     *
     * @param  array<string, string>|callable(string): array<string, string>  $values  More placeholders (per language when callable).
     */
    public function tell(Organization $company, Admission $admission, string $key, array|callable $values = []): void
    {
        $guardian = (array) (($admission->applicant['guardians'] ?? [])[0] ?? []);
        if (($guardian['phone'] ?? '') === '') {
            return;
        }
        $this->notifier->notifyContacts($key, [['name' => (string) ($guardian['name'] ?? ''), 'phone' => $guardian['phone'], 'locale' => $admission->locale]], fn (string $locale) => [
            'organization' => $company->displayName($locale),
            'number' => $admission->number,
            'name' => (string) ($admission->applicant['name'] ?? ''),
            ...(is_callable($values) ? $values($locale) : $values),
        ], $company->partner, $company, ['sms']);
    }

    private function codeHash(Admission $admission, string $code): string
    {
        return hash_hmac('sha256', "education.admission_code|{$admission->getKey()}|{$code}", (string) config('app.key'));
    }

    /** @param  array<string, mixed>  $data */
    private function checkLists(Organization $company, array $data): void
    {
        $in = fn (string $kind, ?string $key) => $key === null || $this->education->query(ListItem::class, $company)->where('kind', $kind)->where('key', $key)->where('is_active', true)->exists();
        if (! $in('gender', $data['gender'] ?? null)) {
            throw ValidationException::withMessages(['gender' => __('education::education.validation.reference')]);
        }
        if (! $in('relation', $data['relation'])) {
            throw ValidationException::withMessages(['relation' => __('education::education.validation.reference')]);
        }
    }

    /**
     * A photo when the round asks for one, each required paper, and nothing
     * the round did not ask for.
     *
     * @param  array<string, UploadedFile>  $files
     */
    private function checkPapers(AdmissionRound $round, array $files): void
    {
        $papers = collect($round->documents ?? [])->keyBy('key');
        $errors = [];
        foreach (array_keys($files) as $kind) {
            if ($kind !== 'photo' && ! $papers->has($kind)) {
                $errors["files.{$kind}"] = __('education::education.validation.admission_paper_unknown');
            }
        }
        if ($round->photo_required && ! isset($files['photo'])) {
            $errors['files.photo'] = __('education::education.validation.admission_paper_missing');
        }
        foreach ($papers as $key => $paper) {
            if (($paper['required'] ?? false) && ! isset($files[$key])) {
                $errors["files.{$key}"] = __('education::education.validation.admission_paper_missing');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Only the institution's public admission fields are taken from the website.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function publicExtra(Organization $company, array $extra): array
    {
        $public = $this->fields->of($company, 'admission')->where('is_sensitive', false);
        $extra = array_intersect_key($extra, array_flip($public->pluck('key')->all()));
        // Required public fields are asked for here (private ones are taken at the desk).
        $missing = [];
        foreach ($public->where('is_required', true) as $field) {
            $value = $extra[$field->key] ?? null;
            if ($value === null || $value === '' || $value === []) {
                $missing["extra.{$field->key}"] = __('education::education.validation.admission_field_required');
            }
        }
        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }

        return $extra;
    }
}
