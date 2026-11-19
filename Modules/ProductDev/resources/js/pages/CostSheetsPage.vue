<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Calculator, Scale } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { productDevApi } from '../api';
import { money, SHEET_STATUSES, statusTone } from '../lib';

/** Cost sheets of the unit and below, newest first, by status (for who costs or approves). A new one starts from a style. */
const dev = productDevApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const status = ref(route.query.status ?? '');
const list = useResource(() => dev.costSheets(status.value ? { status: status.value } : {}));
watch(status, () => {
    router.replace({ query: status.value ? { status: status.value } : {} });
    list.reload();
});
const rows = computed(() => list.data.value?.data ?? []);

const exported = computed(() => ({
    module: 'product_dev',
    page: 'product_dev.cost_sheets',
    columns: [
        { key: 'number', label: t('product_dev.fields.number'), value: (row) => `${row.number} / ${row.revision}` },
        { key: 'style_code', label: t('product_dev.fields.style') },
        { key: 'currency_code', label: t('product_dev.fields.currency') },
        { key: 'total_cost_minor', label: t('product_dev.sheet.total_cost'), value: (row) => money(row.total_cost_minor, row.currency_code) },
        { key: 'piece_price_minor', label: t('product_dev.sheet.piece'), value: (row) => money(row.piece_price_minor, row.currency_code) },
        { key: 'status', label: t('product_dev.fields.status'), value: (row) => t(`product_dev.status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="product_dev.guide.cost_sheets" :guide-settings="{ name: 'module-settings', params: { module: 'product_dev' } }" :title="t('product_dev.sheets.title')" :description="t('product_dev.sheets.text')" width="full" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Calculator, title: t('product_dev.sheets.empty'), text: t('product_dev.sheets.empty_text') }">
        <template #actions>
            <div class="flex flex-wrap gap-2">
                <AppButton variant="secondary" :icon="Calculator" :to="{ name: 'product-dev-styles' }">{{ t('product_dev.sheets.from_style') }}</AppButton>
                <AppButton variant="secondary" :icon="Scale" :to="{ name: 'product-dev-costing' }">{{ t('product_dev.costing.title') }}</AppButton>
            </div>
        </template>
        <template #top>
            <div class="mb-4 print:hidden">
                <select v-model="status" class="field-input w-auto" :aria-label="t('product_dev.fields.status')">
                    <option value="">{{ t('product_dev.common.any_status') }}</option>
                    <option v-for="value in SHEET_STATUSES" :key="value" :value="value">{{ t(`product_dev.status.${value}`) }}</option>
                </select>
            </div>
        </template>
        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'product-dev-cost-sheet', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2" :class="row.status === 'superseded' ? 'opacity-70' : ''">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.style_code }} · {{ row.style_name }}</span>
                            <span class="block text-[12.5px] text-muted">
                                <span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t('product_dev.sheet.revision', { n: row.revision }) }}
                                · {{ t('product_dev.sheet.piece_price', { price: money(row.piece_price_minor, row.currency_code) }) }}<template v-if="row.created_by"> · {{ row.created_by }}</template>
                            </span>
                        </span>
                        <AppBadge :tone="statusTone(row.status)" dot>{{ t(`product_dev.status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
