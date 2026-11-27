<?php

use Symfony\Component\Finder\Finder;

/*
 * Static checks on the browser app source: no raw HTML injection, no tokens
 * or personal data in browser storage, logical CSS properties (RTL-ready),
 * and every Bangla / English translation key present in both languages.
 */

/** The app's own screens and the business modules' screens (Modules/*\/resources/js). */
function frontendFiles(): Finder
{
    return (new Finder)->files()->in([resource_path('js'), ...glob(base_path('Modules/*/resources/js'), GLOB_ONLYDIR)])->name(['*.vue', '*.js']);
}

it('sees the business modules\' screens too', function () {
    expect(collect(frontendFiles())->contains(fn ($file) => str_contains($file->getPathname(), 'Hrm')))->toBeTrue();
});

it('never renders raw HTML', function () {
    foreach (frontendFiles() as $file) {
        expect($file->getContents())->not->toMatch('/v-html|innerHTML|outerHTML|insertAdjacentHTML|document\.write/', $file->getRelativePathname());
    }
});

it('only touches browser storage through the preferences helper', function () {
    // The offline store (Phase 7-2) is the one other place: everything it writes to
    // IndexedDB is sealed with AES-GCM first (tests/js/offline.test.js checks at rest).
    $offlineStore = ['lib/offline/db.js', 'lib/offline/store.js'];

    foreach (frontendFiles() as $file) {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname());
        if ($path === 'lib/storage.js') {
            continue;
        }
        $pattern = in_array($path, $offlineStore, true) ? '/localStorage|sessionStorage/' : '/localStorage|sessionStorage|indexedDB/';
        expect($file->getContents())->not->toMatch($pattern, $path);
    }
});

it('reaches the server through the app\'s folder, never a hard "/" address (SUBDIR-1)', function () {
    // In a folder of the host (example.com/erp) "/api/..." would leave the app: fetch, links,
    // pictures and page loads go through api() / appUrl() (lib/basePath.js) or the router.
    $raw = '/\bfetch\(\s*[\'"`]\/|\b(?:href|src|action)="\/(?!\/)|location\.(?:assign|replace)\(\s*[\'"`]\/|location(?:\.href)?\s*=\s*[\'"`]\/|serviceWorker\.register\(\s*[\'"`]\//';
    foreach (frontendFiles() as $file) {
        expect($file->getContents())->not->toMatch($raw, $file->getRelativePathname());
    }
    // The page tells the app its folder; its own links carry it.
    $shell = (string) file_get_contents(resource_path('views/app.blade.php'));
    expect($shell)->toContain('<meta name="app-base" content="{{ $base }}">')
        ->and($shell)->not->toMatch('/(?:href|src)="\/(?!\/)/');
});

it('reads typed numbers through the shared helpers, never through a module\'s own copy', function () {
    // One Bangla digit table and one reader for typed numbers (resources/js/lib/numbers.js);
    // modules import them (or @/ui), so a change there reaches every money and number field.
    foreach (frontendFiles() as $file) {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname());
        if ($path === 'lib/numbers.js') {
            continue;
        }
        expect($file->getContents())->not->toMatch('/০১২৩৪৫৬৭৮৯|function (cleanNumber|minorToText|latinDigits)\(/', $path);
    }
});

it('frames export and print through the shared menu, never a module\'s own file writer', function () {
    // CSV, XLSX and DOCX are built in lib/pageExport.js only (rules, audit, formula guard).
    foreach (frontendFiles() as $file) {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname());
        if ($path === 'lib/pageExport.js') {
            continue;
        }
        expect($file->getContents())->not->toMatch("/from 'write-excel-file|import\\('write-excel-file|from 'docx'|import\\('docx'\\)/", $path);
    }
});

it('draws every page in the shared page frame, never its own header', function () {
    // PageFrame: title, the loading / error / empty states, export and print in one place
    // (step B: module pages; step C: the platform's own and the partner console's).
    $pages = (new Finder)->files()->in([resource_path('js/pages'), ...glob(base_path('Modules/*/resources/js/pages'), GLOB_ONLYDIR)])->name('*.vue');
    expect(iterator_count($pages))->toBeGreaterThan(250);
    foreach ($pages as $file) {
        expect($file->getContents())->not->toMatch('/\bPageHeader\b/', $file->getRelativePathname());
    }
});

/*
 * Pages that draw no PageFrame on purpose. A new one is added here knowingly, with its reason;
 * every other page (and every future module's) is drawn in the frame.
 */
const PAGES_WITHOUT_FRAME = [
    // Outside the signed-in app: sign-in, sign-up, invitations, public checks, the shell's own fallbacks.
    'resources/js/pages/auth/ChooseContextPage.vue', 'resources/js/pages/auth/FirstPasswordPage.vue', 'resources/js/pages/auth/ForgotPage.vue',
    'resources/js/pages/auth/InvitationPage.vue', 'resources/js/pages/auth/LegalPage.vue', 'resources/js/pages/auth/LoginPage.vue',
    'resources/js/pages/auth/SignupPage.vue', 'resources/js/pages/auth/WelcomePage.vue', 'resources/js/pages/portal/JoinPage.vue',
    'resources/js/pages/NotFoundPage.vue', 'resources/js/pages/ModuleAppPage.vue', 'Modules/Education/resources/js/pages/VerifyPage.vue',
    'Modules/Diagnostics/resources/js/pages/PublicReportPage.vue',
    // Their own paper (an invoice, a receipt, a slip, a report card, a quotation, an offer, issued documents).
    'resources/js/pages/billing/InvoicePage.vue', 'Modules/Accounting/resources/js/pages/PortalInvoicePage.vue', 'Modules/Crm/resources/js/pages/QuotePage.vue',
    'Modules/Education/resources/js/pages/PrintPage.vue', 'Modules/EducationExams/resources/js/pages/PortalReportCardPage.vue',
    'Modules/EducationExams/resources/js/pages/ReportCardsPage.vue', 'Modules/EducationFees/resources/js/pages/BillPage.vue',
    'Modules/EducationFees/resources/js/pages/PortalReceiptPage.vue', 'Modules/EducationFees/resources/js/pages/ReceiptPage.vue',
    'Modules/Payroll/resources/js/pages/BonusSlipPage.vue', 'Modules/Payroll/resources/js/pages/SettlementSlipPage.vue',
    'Modules/Payroll/resources/js/pages/SlipPage.vue', 'Modules/Pos/resources/js/pages/ReceiptPage.vue', 'Modules/Recruitment/resources/js/pages/OfferPage.vue',
    'Modules/Letters/resources/js/pages/LetterPage.vue',
    // Full-screen tools: the shop's till, taking a class's attendance, the document designer.
    'Modules/Pos/resources/js/pages/TillPage.vue', 'Modules/StudentAttendance/resources/js/pages/SheetPage.vue', 'Modules/Education/resources/js/pages/DesignerPage.vue',
    'Modules/Letters/resources/js/pages/EditorPage.vue',
    // The waiting-room screen of a chamber (Outpatient): serial numbers only, on a TV.
    'Modules/Outpatient/resources/js/pages/QueuePage.vue',
    // A shared panel (also inside the student's page) draws this page's header.
    'Modules/EducationFees/resources/js/pages/StudentFeesPage.vue',
];

// Framed pages without a "How to" guide (EB-13): printed papers only, nothing to do on them but print.
// Every other framed page passes guide="<namespace>.guide.<page>" (docs/plans/easy-bangla.md).
const PAGES_WITHOUT_GUIDE = [
    'Modules/Patients/resources/js/pages/CardPage.vue', 'Modules/PatientBilling/resources/js/pages/ReceiptPage.vue',
    'Modules/Diagnostics/resources/js/pages/LabelsPage.vue', 'Modules/Diagnostics/resources/js/pages/ReportPage.vue',
    'Modules/Outpatient/resources/js/pages/PrescriptionPage.vue', 'Modules/Outpatient/resources/js/pages/SlipPage.vue',
    'Modules/Inpatient/resources/js/pages/DischargePaperPage.vue',
    // Asset QR tags (EDU-15b): a sticker sheet to print.
    'Modules/FixedAssets/resources/js/pages/LabelsPage.vue',
    // Bundle tickets (MF-5b): a ticket sheet to print.
    'Modules/FactoryErp/resources/js/pages/BundleTicketsPage.vue', 'Modules/FactoryErp/resources/js/pages/GatePassPage.vue',
    // Packing list paper and carton labels (MF-8): sheets to print.
    'Modules/FactoryErp/resources/js/pages/PackingPrintPage.vue',
];

it('gives every framed page a "How to" guide, except the reviewed printed papers', function () {
    $missing = [];
    $seen = [];
    $pages = (new Finder)->files()->in([resource_path('js/pages'), ...glob(base_path('Modules/*/resources/js/pages'), GLOB_ONLYDIR)])->name('*Page.vue');
    foreach ($pages as $file) {
        $path = str_replace([DIRECTORY_SEPARATOR, str_replace(DIRECTORY_SEPARATOR, '/', base_path()).'/'], ['/', ''], $file->getPathname());
        $source = $file->getContents();
        if (! str_contains($source, '<PageFrame')) {
            continue;
        }
        if (in_array($path, PAGES_WITHOUT_GUIDE, true)) {
            $seen[] = $path;

            continue;
        }
        // The <PageFrame …> tag itself (its attributes may span lines) carries guide= or :guide=.
        preg_match('/<PageFrame\b[^>]*>/s', $source, $tag);
        if (! preg_match('/\s:?guide=/', $tag[0] ?? '')) {
            $missing[] = $path;
        }
    }

    expect($missing)->toBe([])
        // A listed page that is gone, unframed or now has a guide leaves the list too.
        ->and(array_values(array_diff(PAGES_WITHOUT_GUIDE, $seen)))->toBe([]);
});

it('gives every generated list a "How to" guide in Bangla and English', function () {
    // GeneratedListPage shows <namespace>.guide.<entity> for each entity of a module's schema.js.
    $checked = 0;
    foreach (glob(base_path('Modules/*/resources/js/schema.js')) as $schema) {
        // A module made with the generation gap keeps its schema in generated/schema.js (VB-1a).
        $generated = dirname($schema).'/generated/schema.js';
        $source = file_get_contents(is_file($generated) ? $generated : $schema);
        preg_match('/"key":\s*"([a-z_]+)"/', $source, $key);
        preg_match_all('/\{\s*"name":\s*"([a-z_]+)",\s*"path"/', $source, $entities);
        foreach (['bn', 'en'] as $locale) {
            $file = dirname($schema)."/locales/{$locale}/{$key[1]}.json";
            $guides = is_file($file) ? (json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['guide'] ?? []) : [];
            foreach ($entities[1] as $entity) {
                expect(is_string($guides[$entity]['title'] ?? null) && is_string($guides[$entity]['steps']['1'] ?? null))
                    ->toBeTrue("{$key[1]}.guide.{$entity} has no title or first step in {$locale}");
                $checked++;
            }
        }
    }

    expect($checked)->toBeGreaterThan(0);
});

it('draws every page in PageFrame, except the reviewed own-paper, public and full-screen ones', function () {
    $missing = [];
    $seen = [];
    $pages = (new Finder)->files()->in([resource_path('js/pages'), ...glob(base_path('Modules/*/resources/js/pages'), GLOB_ONLYDIR)])->name('*Page.vue');
    foreach ($pages as $file) {
        $path = str_replace([DIRECTORY_SEPARATOR, str_replace(DIRECTORY_SEPARATOR, '/', base_path()).'/'], ['/', ''], $file->getPathname());
        if (in_array($path, PAGES_WITHOUT_FRAME, true)) {
            $seen[] = $path;

            continue;
        }
        if (! str_contains($file->getContents(), '<PageFrame')) {
            $missing[] = $path;
        }
    }

    expect($missing)->toBe([])
        // A reviewed page that is gone (or now framed) leaves the list too.
        ->and(array_values(array_diff(PAGES_WITHOUT_FRAME, $seen)))->toBe([]);
});

it('frames the screens of generated modules too', function () {
    expect(file_get_contents(resource_path('js/components/generated/GeneratedListPage.vue')))
        ->toContain('<PageFrame')->toContain(':export="exported"')->not->toMatch('/\bPageHeader\b/');
});

it('uses logical instead of physical left/right utilities', function () {
    foreach (frontendFiles() as $file) {
        expect($file->getContents())->not->toMatch('/\b(?:ml|mr|pl|pr|left|right)-(?:\d|\[|px|auto)|\btext-(?:left|right)\b|\bborder-[lr]\b|\brounded-[lr]-/', $file->getRelativePathname());
    }
});

it('keeps each text file at its own top level, never wrapped in its namespace', function () {
    // A file is loaded as its namespace: t('website.title') reads website.json's "title". A file
    // wrapped as {"website": {...}} showed raw keys on every screen using it (fixed 2026-11-10).
    foreach ([...glob(resource_path('js/locales/*/*.json')), ...glob(base_path('Modules/*/resources/js/locales/*/*.json'))] as $file) {
        $data = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $namespace = basename($file, '.json');

        expect(count($data) === 1 && array_key_first($data) === $namespace)->toBeFalse("{$file} is wrapped in \"{$namespace}\"");
    }
});

it('has the same translation keys in Bangla and English', function () {
    $keys = function (array $data, string $prefix = '') use (&$keys): array {
        $out = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            $out = [...$out, ...(is_array($value) ? $keys($value, $path) : [$path])];
        }

        return $out;
    };

    foreach ([...glob(resource_path('js/locales/en/*.json')), ...glob(base_path('Modules/*/resources/js/locales/en/*.json'))] as $english) {
        $bangla = str_replace(DIRECTORY_SEPARATOR.'en'.DIRECTORY_SEPARATOR, DIRECTORY_SEPARATOR.'bn'.DIRECTORY_SEPARATOR, $english);
        $bangla = str_replace('/en/', '/bn/', $bangla);

        expect(file_exists($bangla))->toBeTrue(basename($english).' has no Bangla file');

        $en = $keys(json_decode(file_get_contents($english), true, flags: JSON_THROW_ON_ERROR));
        $bn = $keys(json_decode(file_get_contents($bangla), true, flags: JSON_THROW_ON_ERROR));
        sort($en);
        sort($bn);

        expect($bn)->toBe($en, basename($english).' keys differ between en and bn');
    }
});

it('gives every "How to" guide a title and a first step in Bangla and English', function () {
    // <PageFrame guide="pharmacy.guide.sell"> or <GuideButton guide="…">: the button hides without these keys,
    // so a missing text would silently drop the guide (see lib/guide.js).
    $texts = function (string $locale, string $namespace): array {
        $files = [resource_path("js/locales/{$locale}/{$namespace}.json"), ...glob(base_path("Modules/*/resources/js/locales/{$locale}/{$namespace}.json"))];
        foreach ($files as $file) {
            if (is_file($file)) {
                return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return [];
    };

    $guides = [];
    foreach (frontendFiles()->name('*.vue') as $file) {
        preg_match_all('/\bguide="([a-z_]+)\.guide\.([a-z_]+)"/', $file->getContents(), $found, PREG_SET_ORDER);
        foreach ($found as [, $namespace, $page]) {
            $guides["{$namespace}.guide.{$page}"] = [$namespace, $page];
        }
    }

    expect($guides)->not->toBeEmpty();
    foreach ($guides as $key => [$namespace, $page]) {
        foreach (['bn', 'en'] as $locale) {
            $guide = $texts($locale, $namespace)['guide'][$page] ?? [];
            expect(is_string($guide['title'] ?? null) && is_string($guide['steps']['1'] ?? null))
                ->toBeTrue("{$key} has no title or first step in {$locale}");
        }
    }
});
