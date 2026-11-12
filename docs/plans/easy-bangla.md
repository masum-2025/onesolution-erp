# Easy for Bangladeshi users: every module, every page (EB)

Agreed with the owner on 2026-11-12. Goal: a school clerk, a shop keeper or a
nurse in Bangladesh understands every menu, form, rule and page without
training. **Each step runs in its own new session.** Start a session by
reading this file. Show the step's plan, wait for "go", then build, test,
commit and merge. Push only when the owner asks.

## What every step does for its modules

1. **Menu**: plain Bangla labels people already use at work (and clear English).
   Daily work comes first and settings or rare work comes last. Every menu
   item a role cannot use stays hidden, as today.
2. **Forms**: every label, placeholder and hint in plain Bangla. Show which fields are
   required and which are optional. Use the shared inputs (`MoneyInput`, `DateInput`, and
   mobile in 01XXXXXXXXX form). Bangla digits are accepted. Every error says what to do next.
3. **Guide on every page**: `<PageFrame guide="<module>.guide.<page>">` with title, 3–7
   steps, tips, common mistakes and `settings` (bn + en), written from the page's
   real buttons and words. If the page has rules, add `:guide-settings` pointing at the
   module's settings. Portal pages (parents, students, patients, employees) use
   even simpler words.
4. **The module's rules stay in the module**: every rule of the module appears on
   its own settings page (`/m/<module>/settings`, ModuleSettingsPage), with a
   Bangla label and a one-line description that says what changes for the user,
   and grouped by category. The module's menu, or its main page, links to it. The
   page shows where a value comes from (inherited or locked).
5. **States**: loading, empty (what to do first) and error texts in plain words.
6. **Not changed**: business logic, tables and endpoints, unless the owner agrees in
   the step's plan. A step that needs a code change says so in its plan.

## Reusable code (owner's rule, must hold in every step)

- Never copy a component, helper or text into a module. If two modules need the same
  thing, it goes in the shared layer once (`@/ui`, `resources/js/components`,
  `resources/js/lib`), and then every module uses it.
- Common words live in one shared translation namespace (labels such as mobile, name,
  date, amount, save, cancel, search, and the empty/loading/error texts) and modules
  use those keys. The word list below becomes these keys in the first step that needs them.
- Common form fields are shared components (for example a mobile-number input, a
  person-name input, a class/section picker used by all education modules), with one
  validation and one error text each. The server side uses shared rules or Form Request
  traits, not copies.
- Guides: the shape is shared (`PageFrame guide` + `GuideButton`). A step shared by many
  pages (for example "search, then open") is one shared text key, used by reference.
- The module settings link, its "where this value comes from" badge and the rule
  descriptions use the existing ModuleSettingsPage and rule components. They are never
  rebuilt per module.
- Each step's plan lists what it will add to the shared layer and which existing
  shared pieces it reuses. A new shared piece gets a unit test (Vitest or Pest).
- **Rearrange what exists**: when a step finds the same component, helper, text or
  validation copied in its modules (or already elsewhere), it moves it into the shared
  layer and points every copy at the shared one. Behaviour does not change, and the
  modules' existing tests must stay green. The step's plan lists each such move before "go".
- **Where the shared layer lives (EB-6a):** the `core` namespace, always loaded, is the shared
  namespace. Its keys stay (`core.actions.*`, `core.states.*`, `core.optional`), because 133 uses
  and partners' own wording in the language editor point at them. New common words go in
  `core.words.*`. Shared guide steps go in `core.guide_steps.*`, and a page's step uses one by
  writing `@core.guide_steps.<name>` as its text (`lib/guide.js`).
- Copy buttons use `copyText()` from `lib/clipboard.js` (EB-6b) with `core.words.copy`, `copied` and
  `copy_failed`. Shared guide steps added in EB-6b: `save_live`, `rule_find`, `rule_open`.
- Money fields are `MoneyInput` (EB-7 moved Accounting's amount fields to it): the form keeps minor units, and
  `<field>_bad` holds its `v-model:invalid`. Bank statement balances stay text, as they can be below zero.
  Accounting's and EducationFees' amount readers now wrap `lib/numbers.js` (EB-3; the fee reader still gives null for 0).
  EducationFees' money fields (counter, advance refund, fixed discount, structure lines) are `MoneyInput` (EB-3).
- A page without PageFrame gets its guide from `GuideButton` with `:settings` (EB-3: the fee bill and a student's fees).
- EB-4: CourseRegistration, EducationLectures and TeacherFeedback now use `core.actions.cancel`, `save`, `close` and
  `core.words.reason` (their own copies are gone). A share rule written in basis points says "out of 10000" with examples.
- Bangla digits on the server: `App\Platform\Support\Digits::latin()` (EB-8; used by `PhoneNumber` and Hrm's
  requests). Copies still in SocialCommerce, Accounting's bank file and Diagnostics move
  to it in their steps (EduWebsite's moved in EB-5). A free phone field (landlines too) shows `core.words.phone_hint` and 01XXXXXXXXX.
- A free phone field's server check is `App\Platform\Support\FreePhone::rules()` (EB-9; Hrm, Accounting, Compliance and
  Recruitment use it), and `FreePhone::read()` reads Bangla digits before the check. EduWebsite's contact phone uses it
  too (EB-5; its limit went from 40 to 30 characters), and its enquiry mobile reads digits with `Digits::latin()`.
- Quantities (thousandths) are `lib/quantities.js` (EB-10): `quantityToMilli(text, { decimals, signed, aboveZero,
  wholeDigits })`, `milliToText`, `formatQuantity(milli, empty)`. Inventory, Pos, Crm, FactoryErp and Projects wrap it
  with their limits (EB-11 moved the last two copies).
- Percentages (basis points) are `lib/percent.js` (EB-11): `percentToBp(text, { wholeDigits, max, empty })` and
  `bpToPercent(bp, empty)`. Accounting (empty = 0), Payroll (over 100% allowed), Pos (`?? 0`) and FactoryErp keep their
  own behaviour through the options; no copy is left. Pos showing a mistake instead of 0 is a later change, if the owner wants it.
- A phone kept as E.164 is shown with `phoneText()` from `lib/format.js` (EB-10; Crm and Education use it).
- A guide's settings link to the core rules uses `/rules?module=<key>` (for example `billing`, `identity`).
- Counts (pieces, quantities, ages, serial limits) are `CountInput` from `@/ui` with `wholeNumber()` from `lib/numbers.js`
  (EB-12): Bangla digits work, the model is a whole number or null. Never `type="number"`, which refuses Bangla digits.
- A generated list page links its guide to the module settings when the guide has a `settings` text (EB-12).
- EB-12 moved Diagnostics' Bangla digit copy to `Digits::latin()` and PatientBilling's percent copy to `bpToPercent()`.
- Before writing anything new, search for an existing helper. Section 8 of CLAUDE.md
  (reuse existing services) applies.

Pages without a guide (printed papers, labels, slips, waiting-room screens,
login and public pages, 404) are listed in the step's plan with the reason.
EB-13 added the tests (`FrontendSourceTest`): every framed page passes `guide=` unless it is in
`PAGES_WITHOUT_GUIDE` (printed papers, with the reason), and every generated list has a bn + en guide.
A new page without a guide fails the tests.

## Words

Use one word for one thing across all modules. Add to this list as steps go.
Familiar office English stays in English (SMS, PDF, print, login, password,
barcode, scan). Everything else in Bangla.

| English | বাংলা |
|---|---|
| student | শিক্ষার্থী |
| class / section | শ্রেণি / শাখা (section) |
| guardian | অভিভাবক |
| fee | ফি |
| due | বকেয়া |
| receipt | রসিদ |
| branch (organization) | শাখা অফিস |
| settings / rules | সেটিং (all of them: সব সেটিং) |
| role | পদ (menu: পদ ও অনুমতি) |
| workspace | কাজের জায়গা |
| audit log | পরিবর্তনের খাতা (menu and title: কে কী বদলেছে) |
| administration | অ্যাডমিন |
| invoice | বিল |
| data | তথ্য |
| provider (partner) | সেবাদাতা |
| support access | সাপোর্টকে অনুমতি (client gives); সাপোর্টের অনুমতি (partner asks) |
| partner rules | সব ক্লায়েন্টের সেটিং |
| draft / preview | খসড়া / কেমন দেখাবে |
| default | ডিফল্ট (kept: people know it) |
| sales invoice / purchase bill | বিক্রির বিল / কেনার বিল (portal: বিল) |
| credit note / vendor credit | ফেরতের নোট / সরবরাহকারীর ফেরত |
| receipt / payment (money) | পাওয়া টাকা / দেওয়া টাকা (menu: টাকা পাওয়া / টাকা দেওয়া) |
| journal, opening balance | জাবেদা, প্রারম্ভিক জের (kept: accountants know them) |
| position (job) / role (app) | পদবি / পদ |
| org chart | কে কার অধীনে |
| import (CSV) | আমদানি |
| document (paper) | কাগজ |
| attendance machine | হাজিরা মেশিন (its people: ব্যবহারকারী) |
| provident fund | প্রভিডেন্ট ফান্ড (menu: প্রভিডেন্ট ফান্ড (PF)) |
| final settlement | চাকরি ছাড়ার হিসাব |
| appraisal cycle | মূল্যায়নের পর্ব |
| increment round / band | বেতন বৃদ্ধির রাউন্ড / মূল্যায়নের ফল |
| item category | পণ্যের ধরন (শ্রেণি is a school class) |
| stock / receipts and issues | মজুদ (menu: কোন মাল কত আছে) / মাল আসা-যাওয়া |
| point of sale | দোকানের বিক্রি (POS) |
| contact (CRM) / deal | গ্রাহক (list: গ্রাহক তালিকা) / সম্ভাব্য বিক্রি (ডিল) |
| courier, parcel, payout | কুরিয়ার, পার্সেল, কুরিয়ারের পাঠানো টাকা |
| connect (Facebook) / comment / bot | যুক্ত করা / কমেন্ট / স্বয়ংক্রিয় উত্তর |
| conversation | কথোপকথন |
| promotion (school) | পরের শ্রেণিতে তোলা (প্রমোশন); a list: প্রমোশন তালিকা |
| session, roll | সেশন, রোল (kept: schools say them) |
| custom field | বাড়তি তথ্যের ঘর |
| ID card, certificate | আইডি কার্ড, সনদ |
| admission application | ভর্তির আবেদন |
| mark sheet | নম্বর তোলার পাতা |
| moderation (marks) | অনুমোদন / ফেরত পাঠানো |
| combination (final result) | চূড়ান্ত ফলাফল |
| transcript | শিক্ষার্থীর ফলাফল |
| report card | মার্কশিট |
| grading scheme | গ্রেডিং পদ্ধতি |
| rank / merit position | মেধাক্রম |
| mark correction | নম্বর সংশোধন |
| paper (exam) | পেপার |
| fee head / fee structure | ফির খাত / ফির কাঠামো |
| takings | আদায় (menu: আদায়ের হিসাব) |
| advance (fees) | অগ্রিম |
| discount / late fine / waive | ছাড় / বিলম্ব জরিমানা / মাফ |
| billing run | বিল তৈরি |
| void (receipt) | রসিদ বাতিল |
| course registration / offering | নিবন্ধন (রেজিস্টার নয়) / সেশনের বিষয় |
| waiting list | অপেক্ষার তালিকা |
| period (class) | পিরিয়ড |
| attendance register | মাসিক হাজিরা খাতা |
| lecture | লেকচার |
| feedback round | মূল্যায়ন পর্ব |
| link (web) | লিংক |
| template (website) | নকশা (template) |
| enquiry (admission) | ভর্তির জিজ্ঞাসা |
| buyer, style, size (garments) | বায়ার, স্টাইল, সাইজ (factory floor words, in Bangla letters) |
| BOM | উপকরণ-তালিকা (BOM) |
| commercial invoice (export paper) | কমার্শিয়াল ইনভয়েস (a sales or purchase invoice stays বিল) |
| import (file) | আমদানি |
| audit provider (Compliance) | অডিট প্রতিষ্ঠান |
| service provider (BusinessNetwork) | সেবাদাতা |
| task template | কাজের ধাপের টেমপ্লেট |
| test (lab) / test order | টেস্ট / টেস্ট অর্ডার (a billing category stays পরীক্ষা) |
| referring doctor | রেফার করা ডাক্তার (the commission: রেফারেলের কমিশন) |
| serial, chamber, follow-up | সিরিয়াল, চেম্বার, ফলো-আপ |
| admission / discharge paper | ভর্তি / ছাড়পত্র |
| ward round, vitals | রাউন্ড, প্রেশার-তাপমাত্রা |
| generic (medicine) | জেনেরিক |
| prescription template | প্রেসক্রিপশনের টেমপ্লেট |
| record (patient) | রেকর্ড |

## Steps (Education first)

| Step | Modules | Pages | Status |
|---|---|---|---|
| EB-1 | Education (students, classes, admission, guardians) | 17 | done |
| EB-2 | EducationExams | 12 | done |
| EB-3 | EducationFees | 15 | done |
| EB-4 | StudentAttendance, EducationLectures, CourseRegistration, TeacherFeedback | 17 | done |
| EB-5 | EduWebsite | 7 | done |
| EB-6a | Core: workspace, admin, account and portal pages | 26 | done |
| EB-6b | Core: partner console (24 pages, website pages included) | 24 | done |
| EB-7 | Accounting, Expenses | 27 | done |
| EB-8 | Hrm, Attendance, Leave, Zkteco | 27 | done |
| EB-9 | Payroll, Appraisals, Recruitment, Letters | 36 | done |
| EB-10 | Inventory, Pos, OnlineOrders, SocialCommerce, Crm | 39 | done |
| EB-11 | FactoryErp, Projects, Compliance, AiAssistant, BusinessNetwork | 25 | done |
| EB-12 | Pharmacy, Patients, PatientBilling, Diagnostics, Outpatient, Inpatient | 53 | done |
| EB-13 | Test: every framed page has a guide unless listed | — | done |

## Each step's checks

- `tests/Feature/Frontend/FrontendSourceTest.php` (guides have bn + en title and step 1)
- the module's own test folder, `tests/Feature/Modules/RegistryTest.php` when a manifest changes
- `npx vite build` and `npx vitest run`
- one screenshot of the main page in Bangla, only if the owner asks

## Pages left without a guide on purpose

- EB-1: the print page of cards and certificates (a printed paper), the design editor (a full-screen tool) and the public QR check (before sign-in).
- EB-2: the report cards print page and the portal's single report card (printed papers).
- EB-3: the fee receipt and the portal's receipt (printed papers). The bill has a guide button at the owner's request.
- EB-4: none. The attendance sheet (a full-screen tool without a frame) has a guide button.
- EB-5: the public website itself (pages, notices, "missing" and "unavailable" screens: before sign-in, for visitors).
- EB-10: the POS receipt and the CRM quote (printed papers). The till keeps its own guide button (a full-screen tool).
- EB-9: the payslip, bonus slip and final settlement slip, the offer letter and an issued letter (printed
  papers), and the letter design editor (a full-screen tool without a frame).
- EB-6b: the partner's invoice (a printed paper).
- EB-11: none. The portal pages of Projects and Compliance have guides in simpler words, without a settings link.
- EB-13: none. Fleet's two generated lists (vehicles, trips) got their guides.
- EB-12: the patient card, the bill receipt, sample labels, the lab report, the prescription, the serial slip and the
  discharge paper (printed papers), the waiting-room screen (a full-screen tool without a frame) and the public report
  link (before sign-in). The five portal pages have guides in simpler words, without a settings link.
- EB-7: the portal's single invoice (a printed paper without a frame).
- EB-6a: login, signup, forgot password, invitation, first password, welcome, choose a
  workspace, legal, portal join (before sign-in or public); invoice (a printed paper);
  404 and ModuleAppPage (no work of their own).
