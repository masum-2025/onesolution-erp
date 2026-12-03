<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { HandCoins, Store, Target } from 'lucide-vue-next';
import { AppBadge, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { portalTradeSchemesApi } from '../api';
import { claimTone, money, percent, reachedTone, targetAmount } from '../lib';

/**
 * A dealer in the client's portal (B2B2C): its own lines of approved
 * targets (running, or closed in the last year) with a bar of how far it
 * has got, and its own claims (cash-back, commission) with where each
 * stands. Staff names, other dealers and next steps never come here; the
 * server picks the dealer from the portal record alone.
 */
const route = useRoute();
const resource = useResource(() => portalTradeSchemesApi.show(route.params.record));
const data = computed(() => resource.data.value?.data ?? null);
const counts = (line) => (line.item_id ? (line.item_name ?? '—') : line.category_id ? t('trade_schemes.scheme.category', { name: line.category_name ?? '—' }) : t('trade_schemes.target.all_items'));
const barWidth = (bp) => `${Math.min(100, bp / 100)}%`;
</script>

<template>
    <PageFrame guide="trade_schemes.guide.portal" :title="t('trade_schemes.portal.title')" :description="data ? t('trade_schemes.portal.text', { name: data.dealer.name }) : ''" width="xl" :resource="resource"
               :not-found="{ icon: Store, title: t('trade_schemes.portal.no_dealer') }">
        <template v-if="data">
            <section class="mb-5">
                <h2 class="mb-3 text-[15px] font-semibold">{{ t('trade_schemes.portal.targets') }}</h2>
                <div v-if="!data.targets.length" class="card px-5 py-6 text-center">
                    <Target class="mx-auto mb-2 size-6 text-muted" aria-hidden="true" />
                    <p class="text-[13.5px] text-muted">{{ t('trade_schemes.portal.no_targets') }}</p>
                </div>
                <div v-else class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <article v-for="target in data.targets" :key="target.id" class="card p-5">
                        <div class="mb-3 flex flex-wrap items-center gap-2">
                            <h3 class="flex-1 text-[14.5px] font-semibold">{{ target.name }}</h3>
                            <AppBadge :tone="target.status === 'active' ? 'ok' : 'neutral'" dot>{{ t(`trade_schemes.portal.target_${target.status}`) }}</AppBadge>
                        </div>
                        <p class="mb-3 text-[12.5px] text-muted">{{ t(`trade_schemes.periods.${target.period}`) }} · {{ formatDate(target.starts_on) }} – {{ formatDate(target.ends_on) }}</p>
                        <ul class="space-y-3">
                            <li v-for="(line, index) in target.lines" :key="index">
                                <div class="flex flex-wrap items-center gap-x-3 text-[13.5px]">
                                    <span class="flex-1">{{ counts(line) }}</span>
                                    <span class="tabular-nums">{{ targetAmount(line.achieved, target.basis, target.currency) }} / {{ targetAmount(line.amount, target.basis, target.currency) }}</span>
                                    <AppBadge :tone="reachedTone(line.achievement_bp)">{{ percent(line.achievement_bp) }}</AppBadge>
                                </div>
                                <span class="mt-1.5 block h-2 overflow-hidden rounded-full bg-surface-2" role="img" :aria-label="t('trade_schemes.target.reached_aria', { pct: percent(line.achievement_bp) })">
                                    <span class="block h-full rounded-full" :class="{ ok: 'bg-ok', warn: 'bg-warn', bad: 'bg-bad' }[reachedTone(line.achievement_bp)]" :style="{ inlineSize: barWidth(line.achievement_bp) }" />
                                </span>
                            </li>
                        </ul>
                    </article>
                </div>
                <p v-if="data.targets.length" class="mt-2 text-[12.5px] text-muted">{{ t('trade_schemes.target.achieved_hint') }}</p>
            </section>

            <section class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('trade_schemes.portal.claims') }}</h2>
                <div v-if="!data.claims.length" class="px-5 py-6 text-center">
                    <HandCoins class="mx-auto mb-2 size-6 text-muted" aria-hidden="true" />
                    <p class="text-[13.5px] text-muted">{{ t('trade_schemes.portal.no_claims') }}</p>
                </div>
                <ul v-else class="divide-y divide-line">
                    <li v-for="claim in data.claims" :key="claim.id" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-[13.5px]">
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ t(`trade_schemes.claim_kinds.${claim.kind}`) }}<template v-if="claim.scheme_name"> · {{ claim.scheme_name }}</template></span>
                            <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ claim.number }}</span> · {{ formatDate(claim.created_at) }}<template v-if="claim.settled_at"> · {{ t('trade_schemes.portal.credited_on', { date: formatDate(claim.settled_at) }) }}</template></span>
                        </span>
                        <span class="font-medium tabular-nums">{{ money(claim.amount_minor, claim.currency) }}</span>
                        <AppBadge :tone="claimTone(claim.status)" dot>{{ t(`trade_schemes.portal.claim_${claim.status}`) }}</AppBadge>
                    </li>
                </ul>
            </section>
        </template>
    </PageFrame>
</template>
