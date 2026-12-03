<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Gift, Plus, Search } from 'lucide-vue-next';
import { AppBadge, AppButton, ListPager, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { tradeSchemesApi } from '../api';
import SchemeDialog from '../components/SchemeDialog.vue';
import { money, schemeTone } from '../lib';

/**
 * Trade schemes of the unit and below: by status and kind, found by number
 * or name. Each row shows who it is for, its days and what it has cost so
 * far. A new scheme starts as a draft; it opens to be sent for approval.
 */
const ts = tradeSchemesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const mayEdit = can('trade_schemes.edit');
const STATUSES = ['draft', 'pending', 'active', 'rejected', 'ended'];
const KINDS = ['slab_discount', 'free_goods', 'cash_back', 'combo'];
const status = ref(route.query.status ?? '');
const kind = ref(route.query.kind ?? '');
const search = ref(route.query.q ?? '');
const page = ref(Number(route.query.page) || 1);
const filters = () => ({ ...(status.value ? { status: status.value } : {}), ...(kind.value ? { kind: kind.value } : {}), ...(search.value.trim() ? { q: search.value.trim() } : {}) });
const list = useResource(() => ts.schemes({ ...filters(), page: page.value }));
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
let typing;
watch([status, kind], () => { page.value = 1; reload(); });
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

const forText = (row) => row.dealer_name ?? ([row.tier_name, row.territory_name].filter(Boolean).join(' · ') || t('trade_schemes.for.all'));
const creating = ref(false);
function saved(data) {
    creating.value = false;
    router.push({ name: 'trade-schemes-scheme', params: { id: data.id } });
}

const exported = computed(() => ({
    module: 'trade_schemes',
    page: 'trade_schemes.schemes',
    columns: [
        { key: 'number', label: t('trade_schemes.fields.number') },
        { key: 'name', label: t('trade_schemes.fields.name') },
        { key: 'kind', label: t('trade_schemes.fields.kind'), value: (row) => t(`trade_schemes.kinds.${row.kind}`) },
        { key: 'for', label: t('trade_schemes.fields.for'), value: forText },
        { key: 'starts_on', label: t('trade_schemes.fields.starts_on'), value: (row) => formatDate(row.starts_on) },
        { key: 'ends_on', label: t('trade_schemes.fields.ends_on'), value: (row) => formatDate(row.ends_on) },
        { key: 'spent_minor', label: t('trade_schemes.fields.spent'), value: (row) => money(row.spent_minor, row.currency) },
        { key: 'status', label: t('trade_schemes.fields.status'), value: (row) => t(`trade_schemes.scheme_status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="trade_schemes.guide.schemes" :title="t('trade_schemes.schemes.title')" :description="t('trade_schemes.schemes.text')" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Gift, title: t('trade_schemes.schemes.none'), text: t(mayEdit ? 'trade_schemes.schemes.none_text' : 'trade_schemes.schemes.none_text_read') }">
        <template #actions>
            <AppButton v-if="mayEdit" variant="primary" :icon="Plus" @click="creating = true">{{ t('trade_schemes.schemes.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-3 print:hidden">
                <div class="relative min-w-[12rem] flex-1">
                    <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                    <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('trade_schemes.schemes.find')" :aria-label="t('trade_schemes.schemes.find')" maxlength="100" />
                </div>
                <select v-model="status" class="field-input w-auto" :aria-label="t('trade_schemes.fields.status')">
                    <option value="">{{ t('trade_schemes.common.any_status') }}</option>
                    <option v-for="value in STATUSES" :key="value" :value="value">{{ t(`trade_schemes.scheme_status.${value}`) }}</option>
                </select>
                <select v-model="kind" class="field-input w-auto" :aria-label="t('trade_schemes.fields.kind')">
                    <option value="">{{ t('trade_schemes.common.any_kind') }}</option>
                    <option v-for="value in KINDS" :key="value" :value="value">{{ t(`trade_schemes.kinds.${value}`) }}</option>
                </select>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'trade-schemes-scheme', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.name }}</span>
                            <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t(`trade_schemes.kinds.${row.kind}`) }} · {{ forText(row) }} · {{ formatDate(row.starts_on) }} – {{ formatDate(row.ends_on) }}</span>
                        </span>
                        <span class="text-end text-[13px]">
                            <span class="block font-medium tabular-nums">{{ money(row.spent_minor, row.currency) }}</span>
                            <span class="block text-[12px] text-muted">{{ t('trade_schemes.fields.spent') }}</span>
                        </span>
                        <AppBadge :tone="schemeTone(row.status)" dot>{{ t(`trade_schemes.scheme_status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
        <ListPager :page="meta.current_page ?? 1" :pages="meta.last_page ?? 1" @go="goPage" />
        <SchemeDialog :open="creating" :api="ts" @close="creating = false" @saved="saved" />
    </PageFrame>
</template>
