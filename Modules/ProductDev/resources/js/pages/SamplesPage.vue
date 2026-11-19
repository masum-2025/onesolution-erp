<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Plus, Shirt } from 'lucide-vue-next';
import { AppBadge, AppButton, AppSegmented, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { productDevApi } from '../api';
import SampleDialog from '../components/SampleDialog.vue';
import { day, SAMPLE_STATUSES, statusTone } from '../lib';

/**
 * Samples of the unit and below, newest first: all (by status), or only the
 * ones late or due this week (everyone's or mine). A new sample from here.
 */
const dev = productDevApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const view = ref(route.query.mine ? 'mine' : (route.query.due ? 'due' : 'all'));
const status = ref(route.query.status ?? '');
const list = useResource(() => (view.value === 'all'
    ? dev.samples(status.value ? { status: status.value } : {})
    : dev.due(view.value === 'mine' ? { mine: 1 } : {})));
watch([view, status], () => {
    router.replace({ query: { ...(view.value === 'due' ? { due: 1 } : {}), ...(view.value === 'mine' ? { mine: 1 } : {}), ...(view.value === 'all' && status.value ? { status: status.value } : {}) } });
    list.reload();
});
const rows = computed(() => list.data.value?.data ?? []);
const views = computed(() => [
    { value: 'all', label: t('product_dev.samples.all') },
    { value: 'due', label: t('product_dev.samples.due_view') },
    { value: 'mine', label: t('product_dev.samples.mine') },
]);

const lookups = useResource(() => dev.lookups());
const adding = ref(false);
function saved(sample) {
    adding.value = false;
    router.push({ name: 'product-dev-sample', params: { id: sample.id } });
}

const exported = computed(() => ({
    module: 'product_dev',
    page: 'product_dev.samples',
    columns: [
        { key: 'number', label: t('product_dev.fields.number'), value: (row) => `${row.number} / ${row.round}` },
        { key: 'style_code', label: t('product_dev.fields.style') },
        { key: 'buyer', label: t('product_dev.fields.buyer') },
        { key: 'sample_type', label: t('product_dev.fields.sample_type') },
        { key: 'variant', label: t('product_dev.fields.variant') },
        { key: 'quantity', label: t('product_dev.fields.quantity'), type: 'number' },
        { key: 'due_on', label: t('product_dev.fields.due_on'), type: 'date' },
        { key: 'sent_on', label: t('product_dev.fields.sent_on'), type: 'date' },
        { key: 'status', label: t('product_dev.fields.status'), value: (row) => t(`product_dev.status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="product_dev.guide.samples" :guide-settings="{ name: 'module-settings', params: { module: 'product_dev' } }" :title="t('product_dev.samples.title')" :description="t('product_dev.samples.text')" width="full" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Shirt, title: t('product_dev.samples.empty'), text: t('product_dev.samples.empty_text') }">
        <template #actions>
            <AppButton v-if="can('product_dev.manage')" variant="primary" :icon="Plus" @click="adding = true">{{ t('product_dev.samples.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
                <AppSegmented v-model="view" :options="views" :label="t('product_dev.samples.title')" />
                <select v-if="view === 'all'" v-model="status" class="field-input w-auto" :aria-label="t('product_dev.fields.status')">
                    <option value="">{{ t('product_dev.common.any_status') }}</option>
                    <option v-for="value in SAMPLE_STATUSES" :key="value" :value="value">{{ t(`product_dev.status.${value}`) }}</option>
                </select>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'product-dev-sample', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.style_code }} · {{ row.sample_type }}<template v-if="row.variant"> · {{ row.variant }}</template></span>
                            <span class="block text-[12.5px] text-muted">
                                <span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t('product_dev.samples.round', { n: row.round }) }}
                                <template v-if="row.buyer"> · {{ row.buyer }}</template>
                                · {{ t('product_dev.samples.pieces', { count: row.quantity }) }} · {{ t('product_dev.samples.due', { date: day(row.due_on) }) }}
                            </span>
                        </span>
                        <AppBadge :tone="statusTone(row.state === 'late' || row.state === 'due' ? row.state : row.status)" dot>
                            {{ row.state === 'late' || row.state === 'due' ? t(`product_dev.state.${row.state}`) : t(`product_dev.status.${row.status}`) }}
                        </AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>

        <SampleDialog :open="adding" :api="dev" :look="lookups.data.value?.data ?? null" @close="adding = false" @saved="saved" />
    </PageFrame>
</template>
