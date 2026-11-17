/**
 * Calendar helpers: days as "YYYY-MM-DD" strings (no time zone surprises),
 * the month grid, the Bangla date (Bangladesh's revised calendar of 2019)
 * and the Hijri date (the browser's Umm al-Qura calendar).
 */

const WEEKDAYS = { sun: 0, mon: 1, tue: 2, wed: 3, thu: 4, fri: 5, sat: 6 };

/** A day string to a UTC Date, and back. */
export function toDate(iso) {
    const [year, month, day] = String(iso).split('-').map(Number);
    return new Date(Date.UTC(year, month - 1, day));
}

export function toIso(date) {
    return date.toISOString().slice(0, 10);
}

export function addDays(iso, days) {
    const date = toDate(iso);
    date.setUTCDate(date.getUTCDate() + days);
    return toIso(date);
}

/** The first day of the month of a day, and of the month before or after. */
export function monthStart(iso, step = 0) {
    const date = toDate(iso);
    return toIso(new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth() + step, 1)));
}

export function monthEnd(iso) {
    const date = toDate(iso);
    return toIso(new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth() + 1, 0)));
}

/**
 * The weeks shown for a month: whole weeks from the week's first day
 * (rule regional.week_start), each day with whether it is in the month.
 *
 * @returns {Array<Array<{ iso: string, inMonth: boolean }>>}
 */
export function monthGrid(iso, weekStart = 'sat') {
    const first = monthStart(iso);
    const last = monthEnd(iso);
    const startDay = WEEKDAYS[weekStart] ?? 6;
    const back = (toDate(first).getUTCDay() - startDay + 7) % 7;
    const ahead = 6 - ((toDate(last).getUTCDay() - startDay + 7) % 7);
    const weeks = [];
    for (let day = addDays(first, -back), end = addDays(last, ahead); day <= end; day = addDays(day, 1)) {
        if (!weeks.length || weeks[weeks.length - 1].length === 7) weeks.push([]);
        weeks[weeks.length - 1].push({ iso: day, inMonth: day >= first && day <= last });
    }
    return weeks;
}

/** The first and last day a month grid shows (for the agenda request). */
export function gridSpan(iso, weekStart = 'sat') {
    const weeks = monthGrid(iso, weekStart);
    return { from: weeks[0][0].iso, to: weeks[weeks.length - 1][6].iso };
}

/** Weekday indexes in the order the week is shown (0 Sunday ... 6 Saturday). */
export function weekOrder(weekStart = 'sat') {
    const start = WEEKDAYS[weekStart] ?? 6;
    return Array.from({ length: 7 }, (_, index) => (start + index) % 7);
}

/** Items on a day (an item from - to covers every day between). */
export function itemsOn(items, iso) {
    return (items ?? []).filter((item) => item.starts_on <= iso && (item.ends_on ?? item.starts_on) >= iso);
}

/** Items grouped by their first day within a span, in day order. */
export function byDay(items, from, to) {
    const groups = new Map();
    for (const item of items ?? []) {
        const day = item.starts_on < from ? from : item.starts_on;
        if (day > to || (item.ends_on ?? item.starts_on) < from) continue;
        if (!groups.has(day)) groups.set(day, []);
        groups.get(day).push(item);
    }
    return [...groups.entries()].sort(([a], [b]) => a.localeCompare(b)).map(([day, list]) => ({ day, items: list }));
}

export const BANGLA_MONTHS = ['বৈশাখ', 'জ্যৈষ্ঠ', 'আষাঢ়', 'শ্রাবণ', 'ভাদ্র', 'আশ্বিন', 'কার্তিক', 'অগ্রহায়ণ', 'পৌষ', 'মাঘ', 'ফাল্গুন', 'চৈত্র'];
export const BANGLA_MONTHS_LATIN = ['Boishakh', 'Joishtho', 'Asharh', 'Shrabon', 'Bhadro', 'Ashwin', 'Kartik', 'Ogrohayon', 'Poush', 'Magh', 'Falgun', 'Choitro'];

const isLeap = (year) => (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0;

/**
 * The Bangla date of a day by Bangladesh's revised calendar (2019): the year
 * starts on 14 April; Boishakh to Ashwin have 31 days, Kartik to Magh and
 * Choitro 30, Falgun 29 (30 when that February has a 29th).
 *
 * @returns {{ day: number, month: number, year: number }} month 0 (Boishakh) to 11 (Choitro)
 */
export function banglaDate(iso) {
    const date = toDate(iso);
    const year = date.getUTCFullYear();
    const newYear = Date.UTC(year, 3, 14);
    const startYear = date.getTime() >= newYear ? year : year - 1;
    let offset = Math.round((date.getTime() - Date.UTC(startYear, 3, 14)) / 86400000);
    const lengths = [31, 31, 31, 31, 31, 31, 30, 30, 30, 30, isLeap(startYear + 1) ? 30 : 29, 30];
    let month = 0;
    while (month < 11 && offset >= lengths[month]) {
        offset -= lengths[month];
        month += 1;
    }
    return { day: offset + 1, month, year: startYear - 593 };
}

/** A whole number in Bangla digits (the browser's own Bangla numbers, no grouping). */
const bnNumbers = new Intl.NumberFormat('bn-BD', { useGrouping: false });
export const bnDigits = (value) => bnNumbers.format(Number(value));

/** "১ পৌষ ১৪৩৩" in Bangla, "1 Poush 1433" otherwise. */
export function banglaDateText(iso, locale = 'bn', withYear = true) {
    const { day, month, year } = banglaDate(iso);
    if (locale === 'bn') return [bnDigits(day), BANGLA_MONTHS[month], withYear ? bnDigits(year) : null].filter(Boolean).join(' ');
    return [day, BANGLA_MONTHS_LATIN[month], withYear ? year : null].filter(Boolean).join(' ');
}

/** The Hijri date (Umm al-Qura) in the reader's language, or '' where the browser cannot tell. */
export function hijriDateText(iso, locale = 'bn', withYear = true) {
    try {
        const options = { day: 'numeric', month: 'long', timeZone: 'UTC', ...(withYear ? { year: 'numeric' } : {}) };
        return new Intl.DateTimeFormat(`${locale === 'bn' ? 'bn-BD' : locale}-u-ca-islamic-umalqura`, options).format(toDate(iso));
    } catch {
        return '';
    }
}

/** The extra dates the rule asks for beside a day. */
export function extraDates(iso, extras, locale, withYear = false) {
    return (extras ?? []).map((kind) => (kind === 'bangla' ? banglaDateText(iso, locale, withYear) : kind === 'hijri' ? hijriDateText(iso, locale, withYear) : '')).filter(Boolean);
}

/** A colour (tone) per kind of item: holidays red, staff days off amber, exams brand, events by kind. */
export function itemTone(item) {
    if (item.source === 'school_holiday') return 'bad';
    if (item.source === 'staff_holiday') return 'warn';
    if (item.source === 'exam') return 'brand';
    return { sports: 'ok', cultural: 'ok', meeting: 'neutral', academic: 'brand', religious: 'warn' }[item.kind] ?? 'neutral';
}

/** A stable key of an item across sources. */
export const itemKey = (item) => `${item.source}:${item.id}`;
