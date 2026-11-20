import { formatDecimal } from '@/lib/format';
import { amountToMinor, cleanNumber, minorToText } from '@/lib/numbers';

import { milliToText, quantityToMilli as sharedQuantityToMilli } from '@/lib/quantities';
import { bpToPercent, percentToBp } from '@/lib/percent';

// Shared helpers, passed on so this module's screens keep importing them from here.
export { amountToMinor, bpToPercent, cleanNumber, milliToText, minorToText, percentToBp };

/**
 * Factory helpers for the screens: typed numbers (Bangla digits understood)
 * to integer thousandths and minor units without floats, order sheet
 * totals, the same need rule the server uses (to preview), and own-field
 * values to and from inputs.
 */

/** "2.5" -> 2500; null when not a quantity above zero with at most 3 decimals (shared reader). */
export function quantityToMilli(text) {
    return sharedQuantityToMilli(text, { aboveZero: true, wholeDigits: 9 });
}

/** Thousandths for reading: the reader's digits and thousands separators ("১৩,৮৬৬.৮"). */
export function formatMilli(milli) {
    return milli === null || milli === undefined ? '—' : formatDecimal(milliToText(milli));
}

/** Pieces as whole numbers (empty is 0); null when not a whole number. */
export function piecesOf(text) {
    const clean = cleanNumber(text);
    if (clean === '') return 0;
    return /^\d{1,8}$/.test(clean) ? Number(clean) : null;
}

/*
 * Variants, as the server keeps them: a style's attributes in order
 * (variant_values: [{code, values}]) and a key per variant, its values
 * joined by "|" ("M|Navy", "Oak|Matt|180", "" without attributes).
 */
const SEPARATOR = '|';

/** Every combination of the lists, in order (one empty combination for none). */
function combinations(lists) {
    return lists.reduce((all, values) => all.flatMap((parts) => values.map((value) => [...parts, value])), [[]]);
}

/**
 * How a sheet lays out a style's variants: the first attribute across
 * (sizes), the others combined down the rows (colours; "Matt / 180").
 * Without attributes: one column and one row, the key "".
 */
export function variantLayout(axes = []) {
    const columns = axes.length ? axes[0].values : [''];
    const rows = combinations(axes.slice(1).map((axis) => axis.values)).map((parts) => ({ id: parts.join(SEPARATOR), parts, label: parts.join(' / ') }));
    return { columns, rows, key: (column, row) => (axes.length ? [column, ...row.parts].join(SEPARATOR) : '') };
}

/** Every variant key of a style, in sheet order. */
export function variantKeys(axes = []) {
    const layout = variantLayout(axes);
    return layout.rows.flatMap((row) => layout.columns.map((column) => layout.key(column, row)));
}

/** A key as the server takes it: {"size": "M", "color": "Navy"} ({} without attributes). */
export function variantOf(axes = [], key = '') {
    const values = key === '' ? [] : String(key).split(SEPARATOR);
    return Object.fromEntries(axes.map((axis, index) => [axis.code, values[index] ?? '']).filter(([, value]) => value !== ''));
}

/** A key from some values ({"color": "Navy"} -> "|Navy"); null when none is given (every variant). */
export function variantPattern(axes = [], variant = {}) {
    const parts = axes.map((axis) => variant[axis.code] ?? '');
    return parts.some((part) => part !== '') ? parts.join(SEPARATOR) : null;
}

/** A key for reading: "M / Navy"; "" without attributes (the page says "pieces"). */
export function variantLabel(key) {
    return key === null || key === undefined ? '' : String(key).split(SEPARATOR).filter((part) => part !== '').join(' / ');
}

/**
 * A sheet's totals: per column (first attribute), per row and in all.
 * cells: {variantKey: pieces}
 */
export function sheetTotals(axes, cells) {
    const layout = variantLayout(axes);
    const byColumn = Object.fromEntries(layout.columns.map((column) => [column, layout.rows.reduce((sum, row) => sum + (cells[layout.key(column, row)] ?? 0), 0)]));
    const byRow = Object.fromEntries(layout.rows.map((row) => [row.id, layout.columns.reduce((sum, column) => sum + (cells[layout.key(column, row)] ?? 0), 0)]));
    return { byColumn, byRow, total: Object.values(byColumn).reduce((sum, value) => sum + value, 0) };
}

/**
 * What "fill in what is left" gives for a material: still to give, at most
 * what the stores hold, in whole steps of its unit (decimals 0: whole
 * pieces). Up to the next step while the stores have it, else down.
 */
export function fillQuantity(toIssueMilli, onHandMilli, decimals = 3) {
    const step = 10 ** Math.max(0, 3 - Math.min(3, decimals));
    const up = Math.ceil(toIssueMilli / step) * step;
    if (up <= onHandMilli) return up;
    return Math.floor(Math.min(toIssueMilli, onHandMilli) / step) * step;
}

/** A stage's share of the order, whole per cent, 0-100. */
export function stagePercent(value, ordered) {
    return ordered > 0 ? Math.min(100, Math.round((value * 100) / ordered)) : 0;
}

/**
 * Pieces of a size and colour a line can still write: cut, less good and
 * rejected already (what the server checks). cell: {cut, good, rejects}.
 */
export function sewLeft(cell) {
    return Math.max(0, (cell?.cut ?? 0) - (cell?.good ?? 0) - (cell?.rejects ?? 0));
}

/** Pieces an hour at the target, as the server works it out: people × 60 ÷ SMV × target, rounded down. */
export function hourTarget(people, smvMilli, targetBp) {
    return smvMilli > 0 ? Math.floor((people * 60 * 1000 * targetBp) / (smvMilli * 10000)) : 0;
}

/** Efficiency in basis points: earned (thousandths of a minute) over available minutes; null when none available. */
export function efficiencyBp(earnedMilli, availableMinutes) {
    return availableMinutes > 0 ? Math.floor((earnedMilli * 10) / availableMinutes) : null;
}

/** Defects per hundred pieces in basis points of a unit (320 = 3.2), as the server works it out; null with nothing checked. */
export function dhuBp(defects, checked) {
    return checked > 0 ? Math.floor((defects * 10000) / checked) : null;
}

/** "3.2" from a DHU in basis points. */
export function dhuText(bp) {
    return bp === null || bp === undefined ? '—' : (Math.floor((bp + 5) / 10) / 10).toFixed(1);
}

/** Sample size and most defects accepted for a lot, from the AQL rows the server sends ([{up_to, sample, accept}]). */
/** Badge tone of a CAPA: overdue and open red, done brand, closed green, cancelled grey. */
export function packingTone(status) {
    return { draft: 'warn', confirmed: 'brand', shipped: 'ok', cancelled: 'neutral' }[status] ?? 'neutral';
}

/** Grams as kilograms with up to 2 decimals ("12.5"). */
export function kilograms(grams) {
    return Math.round((grams ?? 0) / 10) / 100;
}

/** Cubic centimetres as cubic metres with 3 decimals (CBM). */
export function cubicMetres(cm3) {
    return Math.round((cm3 ?? 0) / 1000) / 1000;
}

export function capaTone(capa) {
    if (capa.overdue) return 'bad';
    return { open: 'warn', done: 'brand', closed: 'ok', cancelled: 'neutral' }[capa.status] ?? 'neutral';
}

export function aqlSample(levels, lot) {
    if (!(lot >= 2)) return null;
    const row = levels.find((level) => level.up_to === null || lot <= level.up_to);
    return row ? { sample: Math.min(row.sample, lot), accept: row.accept, acceptMinor: row.accept_minor ?? null } : null;
}

/** What a piece ticket pays, as the server works it out: pieces × rate (÷ 12 for a dozen, half up). */
export function ticketAmount(pieces, rateMinor, per) {
    return Math.floor((pieces * rateMinor * 2 + per) / (2 * per));
}

/**
 * A packing list's totals from its carton runs ({from_no, to_no, pieces_each, net_grams_each, gross_grams_each, length_mm, width_mm, height_mm}):
 * cartons, pieces, net and gross grams, and volume in cubic millimetres (integers).
 */
export function packingTotals(cartons) {
    return cartons.reduce((sum, row) => {
        const count = Math.max(0, row.to_no - row.from_no + 1);
        // Another variant in a carton already counted (from a packing list): pieces only.
        const boxes = row.shares_carton ? 0 : count;
        return {
            cartons: sum.cartons + boxes,
            pieces: sum.pieces + count * row.pieces_each,
            net: sum.net + count * (row.net_grams_each ?? 0),
            gross: sum.gross + count * (row.gross_grams_each ?? 0),
            volume: sum.volume + count * (row.length_mm ?? 0) * (row.width_mm ?? 0) * (row.height_mm ?? 0),
        };
    }, { cartons: 0, pieces: 0, net: 0, gross: 0, volume: 0 });
}

/** Cubic millimetres as cubic metres with three decimals ("1.234"). */
export function cbmText(volumeMm3) {
    const thousandths = Math.round(volumeMm3 / 1000000);
    return milliToText(thousandths) || '0';
}

/** The next run after the last one: numbers carry on, the same carton (or an empty one). */
export function nextCartonRun(rows, count = 1) {
    const last = rows[rows.length - 1];
    const from = last ? Number(last.to_no) + 1 : 1;
    return { ...(last ?? { variant: {}, pieces_each: '', net: '', gross: '', length: '', width: '', height: '' }), variant: { ...(last?.variant ?? {}) }, from_no: from, to_no: from + count - 1 };
}

/** A letter of credit as the form's texts (empty for a new one; documents the usual set). */
export function lcToForm(lc = null) {
    return {
        buyer_id: lc?.buyer_id ?? '', number: lc?.number ?? '', issued_on: lc?.issued_on ?? '', issuing_bank: lc?.issuing_bank ?? '', advising_bank: lc?.advising_bank ?? '',
        currency: lc?.currency ?? 'USD', amount: lc ? minorToText(lc.amount_minor, lc.currency) : '', tolerance: lc ? bpToPercent(lc.tolerance_bp) : '5',
        latest_ship_on: lc?.latest_ship_on ?? '', expires_on: lc?.expires_on ?? '', partial_allowed: lc?.partial_allowed ?? true, transshipment_allowed: lc?.transshipment_allowed ?? false,
        port_loading: lc?.port_loading ?? '', port_discharge: lc?.port_discharge ?? '', payment_days: String(lc?.payment_days ?? 0),
        documents: [...(lc?.documents ?? ['commercial_invoice', 'packing_list', 'bill_of_lading', 'bill_of_exchange', 'beneficiary_certificate'])],
    };
}

/** The form's texts as the API takes them; null when an amount, percent or number is not readable. */
export function lcFormToApi(form) {
    const amount = amountToMinor(form.amount, form.currency);
    const tolerance = form.tolerance === '' ? 0 : percentToBp(form.tolerance);
    const days = piecesOf(form.payment_days);
    if (amount === null || amount <= 0 || tolerance === null || days === null || !/^[A-Z]{3}$/.test(form.currency.trim().toUpperCase())) return null;
    return {
        number: form.number.trim(), issued_on: form.issued_on, issuing_bank: form.issuing_bank.trim(), advising_bank: form.advising_bank.trim() || null,
        currency: form.currency.trim().toUpperCase(), amount_minor: amount, tolerance_bp: tolerance, latest_ship_on: form.latest_ship_on, expires_on: form.expires_on,
        partial_allowed: form.partial_allowed, transshipment_allowed: form.transshipment_allowed, port_loading: form.port_loading.trim() || null,
        port_discharge: form.port_discharge.trim() || null, payment_days: days, documents: form.documents,
    };
}

/** The hour a phone is in (0-23), for a new entry. */
export function currentHour(now = new Date()) {
    return now.getHours();
}

/** A typed sheet ({variantKey: text}) -> lines with their key; blanks are 0. */
export function sheetToLines(sheet, axes = []) {
    return Object.entries(sheet).map(([key, text]) => ({ key, variant: variantOf(axes, key), quantity: piecesOf(text) ?? 0 }));
}

/** Lines as the API takes them: pieces above zero, without the screen's key. */
export function linesToApi(lines) {
    return lines.filter((line) => line.quantity > 0).map(({ variant, quantity }) => ({ variant, quantity }));
}

/** A marker lay's pieces per variant key: the marker's ratios × plies ({} without plies). */
export function markerPieces(ratios = [], plies = 0) {
    const count = Number.isInteger(plies) && plies > 0 ? plies : 0;
    return Object.fromEntries(ratios.filter((row) => row.ratio > 0 && count > 0).map((row) => [row.variant_key, row.ratio * count]));
}

/** Rolls typed on a lay: plies and material used added up (rows with bad numbers left out). */
export function rollTotals(rolls = []) {
    return rolls.reduce((sum, roll) => ({
        plies: sum.plies + (piecesOf(roll.plies) ?? 0),
        used_milli: sum.used_milli + (quantityToMilli(roll.used) ?? 0),
    }), { plies: 0, used_milli: 0 });
}

/** Material a marker lay should use, as the server works it out: ceil(plies × length × (10000 + end allowance) / 10000). */
export function plannedMilli(plies, lengthMilli, endAllowanceBp = 0) {
    if (!plies || !lengthMilli) return 0;
    return Math.ceil((plies * lengthMilli * (10000 + endAllowanceBp)) / 10000);
}

/** A typed ratio sheet ({variantKey: text}) -> the API's ratios (whole numbers above zero). */
export function sheetToRatios(sheet, axes = []) {
    return sheetToLines(sheet, axes).filter((line) => line.quantity > 0).map(({ variant, quantity }) => ({ variant, ratio: quantity }));
}

/** Most pieces of a size and colour that may be cut: ordered plus the allowance (basis points), rounded down as the server does. */
export function cutAllowed(ordered, allowanceBp) {
    return Math.floor((ordered * (10000 + allowanceBp)) / 10000);
}

/** The server's rule: ceil(pieces × consumption × (10000 + wastage) / (per × 10000)), per = 12 for a dozen. */
export function need(pieces, consumptionMilli, wastageBp, basis) {
    const bottom = (basis === 'dozen' ? 12 : 1) * 10000;
    return Math.floor((pieces * consumptionMilli * (10000 + wastageBp) + bottom - 1) / bottom);
}

/** An own field's stored value as the text of its input. */
export function fieldToInput(field, value, currency) {
    if (value === null || value === undefined) return '';
    if (field.type === 'money') return minorToText(value, currency);
    if (field.type === 'yes_no') return value ? 'yes' : 'no';
    return String(value);
}

/** Inputs of own fields -> what the API takes ({key: value}); money as minor units; empty clears. */
export function fieldsToApi(fields, inputs, currency) {
    const values = {};
    const errors = {};
    for (const field of fields) {
        if (!(field.key in inputs)) continue;
        const raw = inputs[field.key];
        const text = typeof raw === 'string' ? raw.trim() : raw;
        if (text === '' || text === null || text === undefined) {
            values[field.key] = null;
        } else if (field.type === 'money') {
            const minor = amountToMinor(text, currency);
            if (minor === null) errors[field.key] = true;
            else values[field.key] = minor;
        } else if (field.type === 'yes_no') {
            values[field.key] = text === 'yes' || text === true;
        } else if (field.type === 'number') {
            values[field.key] = cleanNumber(text);
        } else {
            values[field.key] = text;
        }
    }
    return { values, errors };
}

/** An own field's value as text to read (choices by their label). */
export function fieldText(field, value, money) {
    if (value === null || value === undefined || value === '') return '—';
    if (field.type === 'money') return money(value);
    if (field.type === 'choice') return field.options.find((option) => option.value === value)?.label ?? value;
    if (field.type === 'yes_no') return value ? '✓' : '✗';
    return String(value);
}

/** Order status -> badge tone. */
export function orderTone(status) {
    return { draft: 'neutral', confirmed: 'brand', in_production: 'warn', shipped: 'ok', cancelled: 'bad' }[status] ?? 'neutral';
}
