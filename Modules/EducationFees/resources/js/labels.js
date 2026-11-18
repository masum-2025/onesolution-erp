import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { billKind, percentText } from './lib';

/** What a bill is for, in words: "March 2026", "Session fees", "Admission fees"… */
export function billTitle(bill) {
    const { kind, month } = billKind(bill?.billing_key);
    if (kind === 'monthly' && month) {
        return t('education_fees.bill_kinds.monthly', { month: formatDate(`${month}-01T00:00:00Z`, { month: 'long', year: 'numeric', timeZone: 'UTC' }) });
    }
    return t(`education_fees.bill_kinds.${kind}`);
}

/** A plain date (Y-m-d) in the reader's language, never shifted by time zones. */
export function day(date) {
    return date ? formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' }) : '—';
}

/** What a scholarship gives, in words: "50% of Tuition", "৳ 500.00 of each bill". */
export function schemeAmount(scheme, money, headName) {
    if (!scheme) return '';
    const amount = scheme.mode === 'percent' ? t('education_fees.scholarships.percent_of', { percent: percentText(scheme.percent_bp) }) : t('education_fees.scholarships.fixed_of', { amount: money(scheme.amount_minor) });
    const on = scheme.head_id ? headName(scheme.head_id) : t('education_fees.scholarships.every_head');
    return `${amount} · ${on}`;
}

/** What a billing run bills: "March 2026", "Session fees", "Other heads". */
export function runTitle(run) {
    if (run?.kind === 'monthly' && run.period) {
        return formatDate(`${run.period}-01T00:00:00Z`, { month: 'long', year: 'numeric', timeZone: 'UTC' });
    }
    return t(`education_fees.run_kinds.${run?.kind ?? 'other'}`);
}
