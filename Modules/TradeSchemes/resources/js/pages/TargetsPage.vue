<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Plus, Search, Target } from 'lucide-vue-next';
import { AppBadge, AppButton, ListPager, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { tradeSchemesApi } from '../api';
import TargetDialog from '../components/TargetDialog.vue';
import { targetTone } from '../lib';

/**
 * Dealer targets of the unit and below: by status and period, found by
 * number or name. Each row shows what it counts and its days; a target
 * opens to see each dealer's line and how far it has got.
 */
const ts = tradeSchemesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const mayEdit = can('trade_schemes.edit');
const STATUSES = ['draft', 'pending', 'active', 'rejected', 'closed'];
const PERIODS = ['monthly', 'quarterly'];
const status = ref(route.query.status ?? '');
const period = ref(route.query.period ?? '');
const search = ref(route.query.q ?? '');
const page = ref(Number(route.query.page) || 1);
const filters = () => ({ ...(status.value ? { status: status.value } : {}), ...(period.value ? { period: period.value } : {}), ...(search.value.trim() ? { q: search.value.trim() } : {}) });
const list = useResource(() => ts.targets({ ...filters(), page: page.value }));
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
let typing;
watch([status, period], () => { page.value = 1; reload(); });
watch(search, () => {
    clearTimeout(typing);
    typing = setTimeout(() => { page.value = 1; reload(); }, 350);
});
function reload() {
    router.replace({ query: { ...filters(), ...(page.value > 1 ? { page: page.value } : {}) } });
    list.reload();
}
function goPage(next) {
    page.value = next;
    reload();
}

const creating = ref(false);
function saved(data) {
    creating.value = false;
    router.push({ name: 'trade-schemes-target', params: { id: data.id } });
}

const exported = computed(() => ({
    module: 'trade_schemes',
    page: 'trade_schemes.targets',
    columns: [
        { key: 'number', label: t('trade_schemes.fields.number') },
        { key: 'name', label: t('trade_schemes.fields.name') },
        { key: 'basis', label: t('trade_schemes.fields.target_basis'), value: (row) => t(`trade_schemes.target_bases.${row.basis}`) },
        { key: 'period', label: t('trade_schemes.fields.period'), value: (row) => t(`trade_schemes.periods.${row.period}`) },
        { key: 'starts_on', label: t('trade_schemes.fields.starts_on'), value: (row) => formatDate(row.starts_on) },
        { key: 'ends_on', label: t('trade_schemes.fields.ends_on'), value: (row) => formatDate(row.ends_on) },
        { key: 'status', label: t('trade_schemes.fields.status'), value: (row) => t(`trade_schemes.target_status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="trade_schemes.guide.targets" :title="t('trade_schemes.targets.title')" :description="t('trade_schemes.targets.text')" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Target, title: t('trade_schemes.targets.none'), text: t(mayEdit ? 'trade_schemes.targets.none_text' : 'trade_schemes.targets.none_text_read') }">
        <template #actions>
            <AppButton v-if="mayEdit" variant="primary" :icon="Plus" @click="creating = true">{{ t('trade_schemes.targets.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-3 print:hidden">
                <div class="relative min-w-[12rem] flex-1">
                    <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                    <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('trade_schemes.schemes.find')" :aria-label="t('trade_schemes.schemes.find')" maxlength="100" />
                </div>
                <select v-model="status" class="field-input w-auto" :aria-label="t('trade_schemes.fields.status')">
                    <option value="">{{ t('trade_schemes.common.any_status') }}</option>
                    <option v-for="value in STATUSES" :key="value" :value="value">{{ t(`trade_schemes.target_status.${value}`) }}</option>
                </select>
                <select v-model="period" class="field-input w-auto" :aria-label="t('trade_schemes.fields.period')">
                    <option value="">{{ t('trade_schemes.targets.any_period') }}</option>
                    <option v-for="value in PERIODS" :key="value" :value="value">{{ t(`trade_schemes.periods.${value}`) }}</option>
                </select>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'trade-schemes-target', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.name }}</span>
                            <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t(`trade_schemes.target_bases.${row.basis}`) }} · {{ t(`trade_schemes.periods.${row.period}`) }} · {{ formatDate(row.starts_on) }} – {{ formatDate(row.ends_on) }}</span>
                        </span>
                        <AppBadge :tone="targetTone(row.status)" dot>{{ t(`trade_schemes.target_status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
        <ListPager :page="meta.current_page ?? 1" :pages="meta.last_page ?? 1" @go="goPage" />
        <TargetDialog :open="creating" :api="ts" @close="creating = false" @saved="saved" />
    </PageFrame>
</template>
