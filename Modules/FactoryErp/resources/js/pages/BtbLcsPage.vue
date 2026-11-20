<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { FilePenLine, Landmark, Plus } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import BtbForm from '../components/BtbForm.vue';

/**
 * Back-to-back L/Cs: each with its supplier, buyer's L/C, amount and what
 * comes next (expiry while open, the payment date once accepted: soon in
 * amber, due in red); opening one; and the L/C amendments waiting for
 * approval at the unit.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const route = useRoute();
const router = useRouter();
const tab = ref(route.query.tab === 'amendments' ? 'amendments' : 'list');
const status = ref(typeof route.query.status === 'string' ? route.query.status : 'live');
const statusOptions = computed(() => ['live', 'open', 'accepted', 'paid', 'closed', 'cancelled'].map((value) => ({ value, label: t(`factory_erp.btb.filters.${value}`) })));
const list = useResource(() => api.btbLcs(status.value === 'live' ? {} : { status: status.value }));
const items = computed(() => {
    const all = list.data.value?.data ?? [];
    return status.value === 'live' ? all.filter((btb) => ['open', 'accepted'].includes(btb.status)) : all;
});
const meta = computed(() => list.data.value?.meta ?? {});
const waiting = useResource(() => api.amendments());
const waitingItems = computed(() => waiting.data.value?.data ?? []);
const tabs = computed(() => [
    { key: 'list', label: t('factory_erp.btb.title') },
    { key: 'amendments', label: t('factory_erp.amendments.waiting'), count: waitingItems.value.length || undefined },
]);
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });
const money = (minor, currency) => formatMoney({ amount: minor, currency });
function addDays(date, days) {
    const value = new Date(`${date}T00:00:00Z`);
    value.setUTCDate(value.getUTCDate() + days);
    return value.toISOString().slice(0, 10);
}
function next(btb) {
    const today = meta.value.today ?? '';
    const soon = today ? addDays(today, meta.value.warn_days ?? 7) : '';
    if (btb.status === 'accepted') {
        return { label: t('factory_erp.btb.pay_on', { date: day(btb.maturity_on) }), tone: btb.maturity_on <= today ? 'bad' : btb.maturity_on <= soon ? 'warn' : 'neutral' };
    }
    if (btb.status === 'open') return { label: t('factory_erp.btb.expires', { date: day(btb.expires_on) }), tone: btb.expires_on < today ? 'bad' : 'neutral' };
    return { label: t(`factory_erp.btb.statuses.${btb.status}`), tone: btb.status === 'paid' || btb.status === 'closed' ? 'ok' : 'neutral' };
}

// Opening one.
const making = ref(false);
const options = ref({});
const lcs = ref([]);
const blank = () => ({ lc_id: null, supplier_id: null, currency: '', number: '', opened_on: meta.value.today ?? '', bank: '', amount_minor: null, purpose: 'fabric', usance_days: 0, expires_on: '', note: '', purchase_orders: [] });
const form = ref(blank());
const errors = ref({});
const overLimit = ref(false);
const acceptOver = ref(false);
const busy = ref(false);
async function start(lcId = null) {
    errors.value = {};
    overLimit.value = false;
    acceptOver.value = false;
    form.value = { ...blank(), lc_id: lcId };
    making.value = true;
    try {
        const [opts, open] = await Promise.all([api.btbOptions(), api.lcs({ status: 'open' })]);
        options.value = opts.data;
        lcs.value = open.data;
    } catch (error) {
        toast.error(error.message);
    }
}
onMounted(() => { if (typeof route.query.lc === 'string' && setup.can('commercial')) start(route.query.lc); });
const ready = computed(() => form.value.lc_id && form.value.supplier_id && form.value.number.trim() && form.value.bank.trim() && form.value.amount_minor > 0 && form.value.opened_on && form.value.expires_on);
async function make() {
    busy.value = true;
    errors.value = {};
    try {
        const { note, ...rest } = form.value;
        const { data } = await api.createBtbLc({ ...rest, number: rest.number.trim(), bank: rest.bank.trim(), usance_days: Number(rest.usance_days) || 0, ...(note.trim() ? { note: note.trim() } : {}), ...(acceptOver.value ? { accept_over_limit: true } : {}) });
        toast.success(t('factory_erp.btb.opened'));
        router.push({ name: 'fac-btb-lc', params: { id: data.id } });
    } catch (error) {
        if (error.code === 'btb_over_limit') overLimit.value = true;
        errors.value = Object.keys(error.errors ?? {}).length ? error.errors : (error.data?.field ? { [error.data.field]: [error.message] } : {});
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

const exported = computed(() => ({
    module: 'factory_erp',
    page: 'factory_erp.btb_lcs',
    columns: [
        { key: 'number', label: t('factory_erp.export.number') },
        { key: 'lc', label: t('factory_erp.btb.master'), value: (btb) => meta.value.lcs?.[btb.lc_id] ?? '' },
        { key: 'supplier', label: t('factory_erp.btb.supplier'), value: (btb) => meta.value.suppliers?.[btb.supplier_id] ?? '' },
        { key: 'purpose', label: t('factory_erp.btb.purpose'), value: (btb) => t(`factory_erp.btb.purposes.${btb.purpose}`) },
        { key: 'amount_minor', label: t('factory_erp.export.value'), type: 'money' },
        { key: 'expires_on', label: t('factory_erp.export.expires_on'), type: 'date' },
        { key: 'maturity_on', label: t('factory_erp.btb.maturity_on'), type: 'date' },
        { key: 'status', label: t('factory_erp.export.status'), value: (btb) => t(`factory_erp.btb.statuses.${btb.status}`) },
    ],
    rows: items.value,
}));
</script>

<template>
    <PageFrame guide="factory_erp.guide.btb_lcs" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.btb.title')" :description="t('factory_erp.btb.text')" width="full" :export="exported">
        <template v-if="setup.can('commercial')" #actions>
            <AppButton variant="primary" :icon="Plus" @click="start()">{{ t('factory_erp.btb.new') }}</AppButton>
        </template>
        <AppTabs v-model="tab" :tabs="tabs" :label="t('factory_erp.btb.title')" class="mb-4 print:hidden" />

        <template v-if="tab === 'list'">
            <AppSegmented v-model="status" :options="statusOptions" class="mb-4 print:hidden" @update:model-value="list.reload()" />
            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
            <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
            <section v-else-if="!items.length" class="card"><EmptyState :icon="Landmark" :title="t('factory_erp.btb.empty_title')" :text="t('factory_erp.btb.empty_text')" /></section>
            <ul v-else class="card divide-y divide-line">
                <li v-for="btb in items" :key="btb.id">
                    <RouterLink :to="{ name: 'fac-btb-lc', params: { id: btb.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3 hover:bg-subtle/60">
                        <div class="min-w-0 flex-1">
                            <p class="font-mono text-[14px] font-semibold text-fg" dir="ltr">{{ btb.number }}</p>
                            <p class="text-[12.5px] text-muted">{{ meta.suppliers?.[btb.supplier_id] ?? '—' }} · {{ t(`factory_erp.btb.purposes.${btb.purpose}`) }} · {{ t('factory_erp.btb.against', { number: meta.lcs?.[btb.lc_id] ?? '' }) }}</p>
                        </div>
                        <span class="tabular font-semibold">{{ money(btb.amount_minor, btb.currency) }}</span>
                        <AppBadge :tone="next(btb).tone" dot>{{ next(btb).label }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </template>

        <template v-else>
            <SkeletonRows v-if="waiting.loading.value && !waiting.data.value" :rows="3" />
            <ErrorState v-else-if="waiting.error.value" :error="waiting.error.value" @retry="waiting.reload()" />
            <section v-else-if="!waitingItems.length" class="card"><EmptyState :icon="FilePenLine" :title="t('factory_erp.amendments.none_waiting')" :text="t('factory_erp.amendments.none_waiting_text')" /></section>
            <ul v-else class="card divide-y divide-line">
                <li v-for="item in waitingItems" :key="item.id">
                    <RouterLink :to="item.lc_kind === 'btb' ? { name: 'fac-btb-lc', params: { id: item.lc_id } } : { name: 'fac-lc', params: { id: item.lc_id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-subtle/60">
                        <div class="min-w-0 flex-1">
                            <p class="text-[14px] font-semibold text-fg"><span class="font-mono" dir="ltr">{{ item.lc_number }}</span> · {{ t('factory_erp.amendments.number', { number: formatNumber(item.number) }) }}</p>
                            <p class="text-[12.5px] text-muted">{{ waiting.data.value.meta.people?.[item.requested_by] ?? '' }} · {{ item.reason }}</p>
                        </div>
                        <AppBadge tone="warn" dot>{{ t('factory_erp.amendments.changes_count', { count: formatNumber(Object.keys(item.changes).length) }) }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </template>

        <AppDialog :open="making" size="lg" :icon="Landmark" :title="t('factory_erp.btb.new')" :description="t('factory_erp.btb.new_text', { percent: formatNumber(options.rules?.btb_limit_percent ?? 0) })" @close="making = false">
            <BtbForm v-model="form" :options="options" :lcs="lcs" making :errors="errors" />
            <label v-if="overLimit" class="mt-3 flex items-start gap-2 rounded-lg bg-warn-soft px-3 py-2 text-[13px]">
                <input v-model="acceptOver" type="checkbox" class="mt-0.5 size-4 accent-brand" /> {{ t('factory_erp.btb.accept_over') }}
            </label>
            <template #footer>
                <AppButton variant="ghost" @click="making = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="make">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
