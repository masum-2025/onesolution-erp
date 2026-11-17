<script setup>
import { computed, ref, watch } from 'vue';
import { BookCheck, CalendarClock, TrendingDown } from 'lucide-vue-next';
import { AppBadge, AppButton, AppField, EmptyState, ErrorState, PageFrame, SkeletonRows, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { useAssetsSetup } from '../setup';
import { closedMonths, monthText, nameOf } from '../lib';

/**
 * A month's depreciation: pick a finished month, see what each asset loses
 * (missed months caught up), then post it once, into the books when
 * Accounting keeps them. Months go in order; the posted ones are listed.
 */
const api = assetsApi(currentOrganization().id);
const setup = useAssetsSetup();
const runs = useResource(() => api.runs());
const posted = computed(() => runs.data.value?.data ?? []);
const canPost = computed(() => runs.data.value?.meta?.can_post === true);
const months = computed(() => closedMonths(setup.today.value));
const period = ref('');
watch(() => runs.data.value, (data) => {
    if (data && !period.value) period.value = data.meta?.suggested_period ?? '';
}, { immediate: true });

const preview = useResource(() => (period.value && canPost.value ? api.preview(period.value) : Promise.resolve(null)), { immediate: false });
watch([period, canPost], () => preview.reload());
const lines = computed(() => preview.data.value?.data ?? []);
const info = computed(() => preview.data.value?.meta ?? {});
const money = (amount, currency = setup.currency.value) => formatMoney({ amount, currency });

const posting = ref(false);
async function post() {
    const yes = await confirmAction({
        title: t('fixed_assets.depreciation.post_title', { month: monthText(period.value) }),
        message: t('fixed_assets.depreciation.post_text', { amount: money(info.value.total_minor), n: formatNumber(lines.value.length) }),
        confirmLabel: t('fixed_assets.depreciation.post'),
    });
    if (!yes) return;
    posting.value = true;
    try {
        const run = (await api.post(period.value)).data;
        toast.success(t(run.in_books ? 'fixed_assets.depreciation.posted_books' : 'fixed_assets.depreciation.posted'));
        runs.reload();
        preview.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        posting.value = false;
    }
}

const exported = computed(() => ({
    module: 'fixed_assets',
    page: 'fixed_assets.depreciation',
    columns: [
        { key: 'period', label: t('fixed_assets.fields.month'), value: (run) => monthText(run.period) },
        { key: 'asset_count', label: t('fixed_assets.depreciation.assets'), type: 'number' },
        { key: 'total_minor', label: t('fixed_assets.depreciation.total'), type: 'money' },
        { key: 'posted_at', label: t('fixed_assets.depreciation.posted_on'), type: 'date' },
    ],
    rows: posted.value,
}));
</script>

<template>
    <PageFrame guide="fixed_assets.guide.depreciation" :guide-settings="{ name: 'module-settings', params: { module: 'fixed_assets' } }" :title="t('fixed_assets.depreciation.title')" :description="t('fixed_assets.depreciation.text')" width="lg" :export="exported">
        <SkeletonRows v-if="runs.loading.value && !runs.data.value" :rows="5" />
        <ErrorState v-else-if="runs.error.value" :error="runs.error.value" @retry="runs.reload()" />
        <div v-else class="space-y-4">
            <section v-if="canPost" class="card space-y-3 p-4 print:hidden">
                <div class="flex flex-wrap items-end gap-3">
                    <AppField v-slot="{ id }" :label="t('fixed_assets.fields.month')" class="min-w-48">
                        <select :id="id" v-model="period" class="field-input">
                            <option v-for="month in months" :key="month" :value="month">{{ monthText(month) }}</option>
                        </select>
                    </AppField>
                    <AppButton variant="primary" :icon="BookCheck" :disabled="!lines.length || info.posted" :loading="posting" @click="post">{{ t('fixed_assets.depreciation.post') }}</AppButton>
                </div>
                <SkeletonRows v-if="preview.loading.value" :rows="3" />
                <ErrorState v-else-if="preview.error.value" :error="preview.error.value" @retry="preview.reload()" />
                <p v-else-if="info.posted" class="text-[13.5px] text-ok">{{ t('fixed_assets.depreciation.already') }}</p>
                <EmptyState v-else-if="!lines.length" :icon="CalendarClock" :title="t('fixed_assets.depreciation.nothing_title')" :text="t('fixed_assets.depreciation.nothing_text')" />
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-[13.5px]">
                        <thead class="text-[12px] text-muted">
                            <tr>
                                <th class="py-1.5 text-start font-medium">{{ t('fixed_assets.fields.name') }}</th>
                                <th class="py-1.5 text-end font-medium">{{ t('fixed_assets.depreciation.months') }}</th>
                                <th class="py-1.5 text-end font-medium">{{ t('fixed_assets.depreciation.loses') }}</th>
                                <th class="py-1.5 text-end font-medium">{{ t('fixed_assets.fields.book_value') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="line in lines" :key="line.asset_id" class="border-t border-line">
                                <td class="py-1.5">{{ nameOf(line.name) }} <span class="text-[12px] text-muted tabular" dir="ltr">{{ line.tag_no }}</span></td>
                                <td class="py-1.5 text-end tabular">{{ formatNumber(line.months) }}</td>
                                <td class="py-1.5 text-end tabular">{{ money(line.amount_minor, info.currency) }}</td>
                                <td class="py-1.5 text-end tabular">{{ money(line.book_value_minor, info.currency) }}</td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr class="border-t border-line font-semibold">
                                <td class="py-2" colspan="2">{{ t('fixed_assets.depreciation.total') }}</td>
                                <td class="py-2 text-end tabular">{{ money(info.total_minor, info.currency) }}</td>
                                <td />
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>

            <section class="card p-4">
                <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('fixed_assets.depreciation.posted_months') }}</h2>
                <EmptyState v-if="!posted.length" :icon="TrendingDown" :title="t('fixed_assets.depreciation.none_title')" :text="t('fixed_assets.depreciation.none_text')" />
                <ul v-else class="divide-y divide-line text-[13.5px]">
                    <li v-for="run in posted" :key="run.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span class="font-medium">{{ monthText(run.period) }}</span>
                        <span class="flex items-center gap-2 text-fg-2">
                            <span class="tabular">{{ money(run.total_minor, run.currency) }}</span>
                            · {{ t('fixed_assets.depreciation.n_assets', { n: formatNumber(run.asset_count) }) }}
                            · {{ formatDate(run.posted_at) }}
                            <AppBadge :tone="run.in_books ? 'ok' : 'neutral'">{{ t(run.in_books ? 'fixed_assets.depreciation.in_books' : 'fixed_assets.depreciation.not_in_books') }}</AppBadge>
                        </span>
                    </li>
                </ul>
            </section>
        </div>
    </PageFrame>
</template>
