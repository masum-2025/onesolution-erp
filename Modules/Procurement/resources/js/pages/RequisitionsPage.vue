<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ClipboardList, FilePlus2 } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { procurementApi } from '../api';
import { day, REQUISITION_STATUSES, statusTone } from '../lib';

/** Requisitions of the unit and below, newest first; filter by status. */
const procurement = procurementApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const status = ref(route.query.status ?? '');
const list = useResource(() => procurement.list('requisitions', status.value ? { status: status.value } : {}));
watch(status, () => {
    router.replace({ query: status.value ? { status: status.value } : {} });
    list.reload();
});
const rows = computed(() => list.data.value?.data ?? []);

const exported = computed(() => ({
    module: 'procurement',
    page: 'procurement.requisitions',
    columns: [
        { key: 'number', label: t('procurement.fields.number') },
        { key: 'created_at', label: t('procurement.fields.date'), type: 'date', value: (row) => row.created_at?.slice(0, 10) },
        { key: 'needed_by', label: t('procurement.fields.needed_by'), type: 'date' },
        { key: 'purpose', label: t('procurement.fields.purpose') },
        { key: 'status', label: t('procurement.fields.status'), value: (row) => t(`procurement.status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="procurement.guide.requisitions" :guide-settings="{ name: 'module-settings', params: { module: 'procurement' } }" :title="t('procurement.requisitions.title')" :description="t('procurement.requisitions.text')" width="full" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: ClipboardList, title: t('procurement.requisitions.empty'), text: t('procurement.requisitions.empty_text') }">
        <template #actions>
            <AppButton v-if="can('procurement.request') || can('procurement.manage')" variant="primary" :icon="FilePlus2" :to="{ name: 'procurement-requisition-new' }">{{ t('procurement.requisitions.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 print:hidden">
                <select v-model="status" class="field-input w-auto" :aria-label="t('procurement.fields.status')">
                    <option value="">{{ t('procurement.common.any_status') }}</option>
                    <option v-for="value in REQUISITION_STATUSES" :key="value" :value="value">{{ t(`procurement.status.${value}`) }}</option>
                </select>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'procurement-requisition', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium"><span class="font-mono" dir="ltr">{{ row.number }}</span><template v-if="row.purpose"> · {{ row.purpose }}</template></span>
                            <span class="block text-[12.5px] text-muted">{{ t('procurement.home.needed_by', { date: day(row.needed_by) }) }}<template v-if="row.source"> · {{ t('procurement.requisitions.from_module', { module: row.source.module }) }}</template></span>
                        </span>
                        <AppBadge :tone="statusTone(row.status)" dot>{{ t(`procurement.status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
