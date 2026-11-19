<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { FilePlus2, Inbox } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { merchandisingApi } from '../api';
import { day, INQUIRY_STATUSES, money, statusTone } from '../lib';

/** Buyers' inquiries of the unit and below, newest first; filter by status, search by number or title. */
const merchandising = merchandisingApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const status = ref(route.query.status ?? '');
const search = ref('');
const query = () => ({ ...(status.value ? { status: status.value } : {}), ...(search.value.trim() ? { q: search.value.trim() } : {}) });
const list = useResource(() => merchandising.inquiries(query()));
watch(status, () => {
    router.replace({ query: status.value ? { status: status.value } : {} });
    list.reload();
});
let timer = null;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(() => list.reload(), 350);
});
const rows = computed(() => list.data.value?.data ?? []);

const exported = computed(() => ({
    module: 'merchandising',
    page: 'merchandising.inquiries',
    columns: [
        { key: 'number', label: t('merchandising.fields.number') },
        { key: 'received_on', label: t('merchandising.fields.received_on'), type: 'date' },
        { key: 'buyer', label: t('merchandising.fields.buyer') },
        { key: 'title', label: t('merchandising.fields.title') },
        { key: 'quantity', label: t('merchandising.fields.quantity') },
        { key: 'target_ship_on', label: t('merchandising.fields.target_ship_on'), type: 'date' },
        { key: 'status', label: t('merchandising.fields.status'), value: (row) => t(`merchandising.status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="merchandising.guide.inquiries" :guide-settings="{ name: 'module-settings', params: { module: 'merchandising' } }" :title="t('merchandising.inquiries.title')" :description="t('merchandising.inquiries.text')" width="full" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Inbox, title: t('merchandising.inquiries.empty'), text: t('merchandising.inquiries.empty_text') }">
        <template #actions>
            <AppButton v-if="can('merchandising.manage')" variant="primary" :icon="FilePlus2" :to="{ name: 'merchandising-inquiry-new' }">{{ t('merchandising.inquiries.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap gap-2 print:hidden">
                <select v-model="status" class="field-input w-auto" :aria-label="t('merchandising.fields.status')">
                    <option value="">{{ t('merchandising.common.any_status') }}</option>
                    <option v-for="value in INQUIRY_STATUSES" :key="value" :value="value">{{ t(`merchandising.status.${value}`) }}</option>
                </select>
                <input v-model="search" type="search" class="field-input w-full sm:w-64" maxlength="60" :placeholder="t('merchandising.inquiries.search')" :aria-label="t('merchandising.inquiries.search')" />
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'merchandising-inquiry', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-surface-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.buyer ?? '—' }} · {{ row.title }}</span>
                            <span class="block text-[12.5px] text-muted">
                                <span class="font-mono" dir="ltr">{{ row.number }}</span>
                                · {{ t('merchandising.inquiries.pieces', { count: row.quantity }) }}
                                <template v-if="row.target_price_minor !== null"> · {{ t('merchandising.inquiries.target', { price: money(row.target_price_minor, row.currency_code) }) }}</template>
                                <template v-if="row.target_ship_on"> · {{ t('merchandising.inquiries.ship', { date: day(row.target_ship_on) }) }}</template>
                            </span>
                        </span>
                        <AppBadge :tone="statusTone(row.status)" dot>{{ t(`merchandising.status.${row.status}`) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
