<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Plus, Scale } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { procurementApi } from '../api';
import { day, RFQ_STATUSES, statusTone } from '../lib';

/** Requests for quotation of the unit and below, newest first; filter by status. */
const procurement = procurementApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const status = ref(route.query.status ?? '');
const list = useResource(() => procurement.list('rfqs', status.value ? { status: status.value } : {}));
watch(status, () => {
    router.replace({ query: status.value ? { status: status.value } : {} });
    list.reload();
});
const rows = computed(() => list.data.value?.data ?? []);

const exported = computed(() => ({
    module: 'procurement',
    page: 'procurement.rfqs',
    columns: [
        { key: 'number', label: t('procurement.fields.number') },
        { key: 'created_at', label: t('procurement.fields.date'), type: 'date', value: (row) => row.created_at?.slice(0, 10) },
        { key: 'due_date', label: t('procurement.fields.due_date'), type: 'date' },
        { key: 'note', label: t('procurement.fields.note') },
        { key: 'status', label: t('procurement.fields.status'), value: (row) => t(`procurement.status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="procurement.guide.rfqs" :guide-settings="{ name: 'module-settings', params: { module: 'procurement' } }" :title="t('procurement.rfqs.title')" :description="t('procurement.rfqs.text')" width="full" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Scale, title: t('procurement.rfqs.empty'), text: t('procurement.rfqs.empty_text') }">
        <template #actions>
            <AppButton v-if="can('procurement.manage')" variant="primary" :icon="Plus" :to="{ name: 'procurement-rfq-new' }">{{ t('procurement.rfqs.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 print:hidden">
                <select v-model="status" class="field-input w-auto" :aria-label="t('procurement.fields.status')">
                    <option value="">{{ t('procurement.common.any_status') }}</option>
                    <option v-for="value in RFQ_STATUSES" :key="value" :value="value">{{ t(`procurement.status.${value}`) }}</option>
                </select>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'procurement-rfq', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium"><span class="font-mono" dir="ltr">{{ row.number }}</span><template v-if="row.note"> · {{ row.note }}</template></span>
                            <span class="block text-[12.5px] text-muted">{{ t('procurement.rfqs.due', { date: day(row.due_date) }) }}</span>
                        </span>
                        <AppBadge :tone="statusTone(row.status)" dot>{{ t(`procurement.status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
