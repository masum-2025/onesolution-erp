# Shared frontend UI

Module screens are built from one shared set of pieces. Change a piece once and every module
follows; a module never draws its own header, sidebar, footer, money field or export.

## Where things live

| What | Where | Modules |
| --- | --- | --- |
| App frame: header, sidebar, footer, banners | `resources/js/layouts/` (AppShell, AppHeader, SidebarNav, AppFooter) | wraps every page already; never touched |
| Page pieces, form fields, dialogs | `resources/js/components/` | import from `@/ui` |
| Helpers: typed numbers, today, op ids | `resources/js/lib/` (numbers.js, dates.js, billing.js) | import from `@/ui` (or the lib) |
| Export and print | `resources/js/lib/pageExport.js` + `ExportMenu.vue` | through `PageFrame`'s `export` prop |

```js
import { PageFrame, AppButton, AppField, MoneyInput, DateInput, StatusBadge, amountToMinor } from '@/ui';
```

## PageFrame: a page in one line

```vue
<PageFrame :title="t('x.title')" :description="t('x.text')" width="full"
           :resource="list" :empty="{ when: !rows.length, icon: Inbox, title: t('x.empty'), text: t('x.empty_text') }"
           :export="{ module: 'x', page: 'x.list', columns, rows }">
    <template #actions><AppButton …>New</AppButton></template>
    …the page's own content…
</PageFrame>
```

- `width`: `md` (a form or one record), `lg` (default), `xl`, `full`.
- `resource`: a `useResource()` result; PageFrame shows loading, error (with retry) and empty.
  Pages whose states sit inside a card (with filters above) leave it out and keep their own.
- `export`: `{ module, page, columns, rows }`, or `fetchAll(maxRows)` instead of `rows` for a
  list the API serves page by page (`fetchPages` in `lib/pageExport.js` reads every page).
  `columns`: `{ key, label, type?: 'text' | 'number' | 'money' | 'date', currency?, value?: (row) => … }`.
- On paper: the organization's name and the print date head the page, and the header's buttons
  stay off it; mark filters and pagers `print:hidden`. A page that lays out its own paper (label
  sheets, a shipment's papers) adds `own-paper`: no header, name or date on it.

A record's page (its title comes with its data):

```vue
<PageFrame :title="employee ? employee.full_name : ''" :resource="record" :not-found="{ icon: UserX, title: t('hrm.profile.not_found') }">
    <template #before><AppButton … :icon="ArrowLeft">{{ t('hrm.profile.back') }}</AppButton></template>
    <template #actions>…</template>
    <template v-if="employee">…</template>
</PageFrame>
```

- The header shows once the title is there; `#before` holds the back link above it.
- `not-found`: shown for a 404 instead of the error. Pages that load in their own way (several
  calls, a form) leave out `resource` and keep their states; the title waits for the record.

## "How to?" guide

`<PageFrame guide="pharmacy.guide.sell" :guide-settings="{ name: 'module-settings', params: { module: 'pharmacy' } }">`
puts a **ⓘ কীভাবে করবেন? / How to?** button at the inline-end of the header. It opens a side
drawer (a bottom sheet on phones) with numbered steps, tips, common mistakes and where the
page's settings live. A full-screen tool without the frame places `<GuideButton guide="…" />`
in its own bar (the POS till does).

- Texts are plain translation strings in the module's bn and en files, so partners and companies
  reword them in the language editor without code:
  `guide.<page>.title`, `guide.<page>.steps.1…9`, optional `tips.1…`, `mistakes.1…`, `settings`.
- No title or no first step: no button (never raw keys). Text is shown as text, never HTML.
- `guide-video`: a partner's https link only.
- The button pulses until that page's guide was opened once; "Don't remind me again" stops it on
  every page. Remembered in this browser only (`lib/storage`).
- The drawer loads on the first click (nothing added to the first load).
- `FrontendSourceTest` checks that every `guide="…"` has a title and a first step in bn and en.

## Export and print

| Format | How | Notes |
| --- | --- | --- |
| PDF | the browser's print, "Save as PDF" | the only way Bangla letters join correctly |
| Excel (XLSX) | `write-excel-file` (loaded on click) | money and numbers as numbers, dates as dates |
| CSV | built in `lib/pageExport.js` | byte-order mark for Bangla in Excel; formulas made plain text |
| Word (DOCX) | `docx` (loaded on click) | title, date, the table |
| Print | `window.print()` | app frame hidden; organization and date shown |

The server decides what a page may offer (`GET /api/page-exports?module=`) and records every
export before the file is built (`POST /api/page-exports`, audited as `page_exported`, 30 a
minute per person). Rules: `ui.export_formats`, `ui.print_enabled`, `ui.export_modules_off`,
`ui.export_max_rows` (platform, partner, plan, group, company). A module that declares the
permission `{module}.export` (Payroll, HRM) offers export only to people holding it. Only the rows
the page itself may show are exported (same API, same permissions; masked ids stay masked).

The platform's own pages use `module: 'core.{page}'`: each exports only for the permission it
needs, from `PageExports::CORE_PAGES` (organizations, roles, approvals, support access). Partner
console pages use `module: 'partner'` with `page: 'partner.{page}'`: asked of
`/api/partner/page-exports`, allowed by partner role (`PageExports::PARTNER_PAGES`), the
partner's own rules decide, audited on the partner. API keys export their name, prefix and dates,
never a key; roles export how many hold each, never who.

Not exported on purpose: record and form pages, portal and "my" pages, pages with their own
paper (receipts, slips, marksheets, report cards, letters, labels), the teacher feedback results
(answers under the round's minimum stay hidden), and lists that already have their own server
export (CRM contacts, the student attendance register).

## Fields

- `MoneyInput`: `v-model` in minor units (null while empty or not an amount); reads Bangla or
  Latin digits; shows the currency. `v-model:invalid` is true while something typed is not an
  amount, so an optional amount is never saved as "none" by mistake.
  Fields with their own stricter reader keep it: Accounting (signed amounts, allocations), fee
  collection (never zero or minus), the POS till, and lines of documents and journals.
- `DateInput`: `v-model` "YYYY-MM-DD"; `not-future` / `not-past` use the reader's own today.
- `StatusBadge`: `:status` + `:tones` map, the word in the slot (never colour alone).
- `RichTextInput` / `RichText`: longer text with bold, italic, links, headings and lists (`inline`:
  one line, bold, italic and links only). Stored as plain text with a few marks
  (`lib/markdown.js`), shown as Vue elements: never HTML, never `v-html`. Links open only
  http, https and mailto addresses (an address typed without `https://` gets it). Colours are
  `{red}…{/red}` and highlights `{mark-yellow}…{/mark-yellow}` from fixed sets readable in light and
  dark themes (white, grey and dark backgrounds are never taken as highlights). Pasted text keeps its links,
  bold, italic, headings, lists, colours and highlights (`htmlToMarkdown`, to the nearest of each set);
  Ctrl/⌘ + Shift + V pastes words only.

## Rules the tests keep

`tests/Feature/Frontend/FrontendSourceTest.php`: no module keeps its own Bangla digit table or
number reader, no module builds XLSX, DOCX or CSV files itself, and every module page is drawn
in `PageFrame` (none names `PageHeader`). `tests/js/sharedUi.test.js` covers the frame and the
money field.

## A new module page

1. Wrap it in `PageFrame`; add `export` on a list (labels under the module's `export.*` keys).
2. Money fields `MoneyInput`, date fields `DateInput`; import from `@/ui`.
3. Build, run Vitest, and look at the page (screen and print).
