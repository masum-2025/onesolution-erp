<script setup>
import { computed } from 'vue';
import { HeartPulse, Lock, TriangleAlert } from 'lucide-vue-next';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { HEALTH_PARTS, healthTone, money } from '../lib';

/**
 * A dealer's health score (0–100, worked out each night): the five parts
 * with what each is made of, the warning and auto-hold lines (company
 * rules), and the scores before it as a small bar row. Colour always comes
 * with the number or word.
 */
const props = defineProps({
    data: { type: Object, default: null },
    currency: { type: String, default: null },
});
const latest = computed(() => props.data?.latest ?? null);
const warnBelow = computed(() => props.data?.warning_below ?? 50);
const history = computed(() => [...(props.data?.history ?? [])].reverse());
const TONE_BG = { ok: 'bg-ok', warn: 'bg-warn', bad: 'bg-bad', neutral: 'bg-line' };

function detail(part, values) {
    if (part === 'payment_days') return values.average_days === null ? t('dealer_sales.health.no_payments') : t('dealer_sales.health.payment_days_is', { days: formatNumber(values.average_days), credit: formatNumber(values.credit_days) });
    if (part === 'bounces') return t('dealer_sales.health.bounces_is', { count: formatNumber(values.count) });
    if (part === 'growth') return t('dealer_sales.health.growth_is', { now: money(values.delivered_minor, props.currency), before: money(values.previous_minor, props.currency) });
    if (part === 'returns') return t('dealer_sales.health.returns_is', { amount: money(values.returned_minor, props.currency) });
    return t('dealer_sales.health.credit_use_is', { owed: money(values.owed_minor, props.currency), limit: money(values.limit_minor, props.currency) });
}
</script>

<template>
    <div v-if="!latest" class="card px-5 py-6 text-center">
        <HeartPulse class="mx-auto mb-2 size-6 text-muted" aria-hidden="true" />
        <p class="text-[14px] font-medium">{{ t('dealer_sales.health.none') }}</p>
        <p class="text-[13px] text-muted">{{ t('dealer_sales.health.none_text') }}</p>
    </div>
    <div v-else>
        <section class="card mb-5 flex flex-wrap items-center gap-5 p-5">
            <span class="grid size-20 shrink-0 place-items-center rounded-full text-[26px] font-semibold tabular-nums"
                  :class="{ ok: 'bg-ok-soft', warn: 'bg-warn-soft', bad: 'bg-bad-soft' }[healthTone(latest.score, warnBelow)]">{{ formatNumber(latest.score) }}</span>
            <div class="min-w-0 flex-1 text-[13.5px]">
                <p class="text-[15px] font-semibold">{{ t('dealer_sales.health.score_of', { score: formatNumber(latest.score) }) }}</p>
                <p class="text-muted">{{ t('dealer_sales.health.scored', { when: formatDate(latest.scored_on) }) }}</p>
                <p class="text-muted">{{ t('dealer_sales.health.lines', { warn: formatNumber(warnBelow) }) }}<template v-if="data.hold_below"> · {{ t('dealer_sales.health.hold_line', { hold: formatNumber(data.hold_below) }) }}</template></p>
                <p v-if="latest.held" class="mt-2 inline-flex items-center gap-1.5 rounded-md bg-bad-soft px-3 py-1.5"><Lock class="size-4" aria-hidden="true" />{{ t('dealer_sales.health.held_text') }}</p>
                <p v-else-if="latest.warned" class="mt-2 inline-flex items-center gap-1.5 rounded-md bg-warn-soft px-3 py-1.5"><TriangleAlert class="size-4" aria-hidden="true" />{{ t('dealer_sales.health.warned_text') }}</p>
            </div>
        </section>

        <section class="card mb-5">
            <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.health.parts') }}</h2>
            <ul class="divide-y divide-line">
                <li v-for="part in HEALTH_PARTS.filter((key) => latest.parts?.[key])" :key="part" class="px-5 py-3 text-[13.5px]">
                    <div class="flex flex-wrap items-center gap-x-3">
                        <span class="flex-1 font-medium">{{ t(`dealer_sales.health_parts.${part}`) }}</span>
                        <span class="font-semibold tabular-nums">{{ formatNumber(latest.parts[part].score) }}</span>
                    </div>
                    <div class="mt-1.5 h-1.5 rounded-full bg-surface-2" role="progressbar" :aria-valuenow="latest.parts[part].score" aria-valuemin="0" aria-valuemax="100" :aria-label="t(`dealer_sales.health_parts.${part}`)">
                        <div class="h-1.5 rounded-full" :class="TONE_BG[healthTone(latest.parts[part].score, warnBelow)]" :style="{ inlineSize: `${latest.parts[part].score}%` }" />
                    </div>
                    <p class="mt-1 text-[12.5px] text-muted">{{ detail(part, latest.parts[part]) }}</p>
                </li>
            </ul>
        </section>

        <section v-if="history.length > 1" class="card p-5">
            <h2 class="mb-3 text-[14.5px] font-semibold">{{ t('dealer_sales.health.history') }}</h2>
            <ol class="flex h-24 items-end gap-1" :aria-label="t('dealer_sales.health.history')">
                <li v-for="row in history" :key="row.scored_on" class="flex-1 rounded-t" :class="TONE_BG[healthTone(row.score, warnBelow)]" :style="{ blockSize: `${Math.max(4, row.score)}%` }"
                    :title="`${formatDate(row.scored_on)}: ${formatNumber(row.score)}`"><span class="sr-only">{{ formatDate(row.scored_on) }}: {{ formatNumber(row.score) }}</span></li>
            </ol>
        </section>
    </div>
</template>
