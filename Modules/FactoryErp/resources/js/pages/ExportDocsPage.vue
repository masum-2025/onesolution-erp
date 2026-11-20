<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { FileStack, Plus } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';

/**
 * Export document sets: each with its L/C, value and where it stands (at
 * the bank, discrepant, the due date once accepted: soon in amber, past in
 * red); making one from an L/C's shipped shipments.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const route = useRoute();
const router = useRouter();
const status = ref(typeof route.query.status === 'string' ? route.query.status : 'all');
const statusOptions = computed(() => ['all', 'draft', 'submitted', 'discrepant', 'accepted', 'realised', 'cancelled'].map((value) => ({ value, label: t(`factory_erp.export_docs.filters.${value}`) })));
const list = useResource(() => api.exportDocs(status.value === 'all' ? {} : { status: status.value }));
const items = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });
const money = (minor, currency) => formatMoney({ amount: minor, currency });
const tones = { draft: 'neutral', submitted: 'info', discrepant: 'bad', accepted: 'warn', realised: 'ok', cancelled: 'neutral' };
function addDays(date, days) {
    const value = new Date(`${date}T00:00:00Z`);
    value.setUTCDate(value.getUTCDate() + days);
    return value.toISOString().slice(0, 10);
}
function badge(doc) {
    if (doc.status !== 'accepted' || !doc.due_on) return { label: t(`factory_erp.export_docs.statuses.${doc.status}`), tone: tones[doc.status] };
    const today = meta.value.today ?? '';
    return { label: t('factory_erp.export_docs.due', { date: day(doc.due_on) }), tone: doc.due_on < today ? 'bad' : doc.due_on <= addDays(today, meta.value.warn_days ?? 7) ? 'warn' : 'neutral' };
}

// Making one: pick the L/C, then its free shipped shipments.
const making = ref(false);
const lcs = ref([]);
const lcId = ref(null);
const free = ref([]);
const picked = ref([]);
const busy = ref(false);
async function start(preset = null) {
    making.value = true;
    lcId.value = preset;
    picked.value = [];
    try {
        lcs.value = (await api.lcs({ status: 'open' })).data;
    } catch (error) {
        toast.error(error.message);
    }
}
watch(lcId, async (id) => {
    free.value = [];
    picked.value = [];
    if (!id) return;
    try {
        free.value = (await api.exportFreeShipments(id)).data;
        picked.value = free.value.map((shipment) => shipment.id);
    } catch (error) {
        toast.error(error.message);
    }
});
onMounted(() => { if (typeof route.query.lc === 'string' && setup.can('commercial')) start(route.query.lc); });
const currency = computed(() => lcs.value.find((lc) => lc.id === lcId.value)?.currency ?? null);
const total = computed(() => free.value.filter((shipment) => picked.value.includes(shipment.id)).reduce((sum, shipment) => sum + shipment.value_minor, 0));
async function make() {
    busy.value = true;
    try {
        const { data } = await api.createExportDoc({ lc_id: lcId.value, shipment_ids: picked.value });
        toast.success(t('factory_erp.export_docs.made'));
        router.push({ name: 'fac-export-doc', params: { id: data.id } });
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

const exported = computed(() => ({
    module: 'factory_erp',
    page: 'factory_erp.export_docs',
    columns: [
        { key: 'number', label: t('factory_erp.export.number') },
        { key: 'lc', label: t('factory_erp.btb.master'), value: (doc) => meta.value.lcs?.[doc.lc_id] ?? '' },
        { key: 'value_minor', label: t('factory_erp.export.value'), type: 'money' },
        { key: 'submitted_on', label: t('factory_erp.export_docs.submitted_on'), type: 'date' },
        { key: 'bank_ref', label: t('factory_erp.export_docs.bank_ref') },
        { key: 'due_on', label: t('factory_erp.export_docs.due_on'), type: 'date' },
        { key: 'status', label: t('factory_erp.export.status'), value: (doc) => t(`factory_erp.export_docs.statuses.${doc.status}`) },
    ],
    rows: items.value,
}));
</script>

<template>
    <PageFrame guide="factory_erp.guide.export_docs" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.export_docs.title')" :description="t('factory_erp.export_docs.text')" width="full" :export="exported">
        <template v-if="setup.can('commercial')" #actions>
            <AppButton variant="primary" :icon="Plus" @click="start()">{{ t('factory_erp.export_docs.new') }}</AppButton>
        </template>
        <AppSegmented v-model="status" :options="statusOptions" class="mb-4 print:hidden" @update:model-value="list.reload()" />
        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <section v-else-if="!items.length" class="card"><EmptyState :icon="FileStack" :title="t('factory_erp.export_docs.empty_title')" :text="t('factory_erp.export_docs.empty_text')" /></section>
        <ul v-else class="card divide-y divide-line">
            <li v-for="doc in items" :key="doc.id">
                <RouterLink :to="{ name: 'fac-export-doc', params: { id: doc.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3 hover:bg-subtle/60">
                    <div class="min-w-0 flex-1">
                        <p class="font-mono text-[14px] font-semibold text-fg" dir="ltr">{{ doc.number }}</p>
                        <p class="text-[12.5px] text-muted">{{ t('factory_erp.btb.against', { number: meta.lcs?.[doc.lc_id] ?? '' }) }}<template v-if="doc.bank_ref"> · <span dir="ltr">{{ doc.bank_ref }}</span></template></p>
                    </div>
                    <AppBadge v-if="doc.discrepancies.length" tone="warn">{{ t('factory_erp.export_docs.with_discrepancies') }}</AppBadge>
                    <span class="tabular font-semibold">{{ money(doc.value_minor, doc.currency) }}</span>
                    <AppBadge :tone="badge(doc).tone" dot>{{ badge(doc).label }}</AppBadge>
                </RouterLink>
            </li>
        </ul>

        <AppDialog :open="making" size="lg" :icon="FileStack" :title="t('factory_erp.export_docs.new')" :description="t('factory_erp.export_docs.new_text')" @close="making = false">
            <AppField v-slot="{ id }" :label="t('factory_erp.btb.master')">
                <select :id="id" v-model="lcId" class="field-input">
                    <option :value="null" disabled>{{ t('factory_erp.btb.pick_master') }}</option>
                    <option v-for="lc in lcs" :key="lc.id" :value="lc.id">{{ lc.number }}</option>
                </select>
            </AppField>
            <fieldset v-if="lcId" class="mt-4">
                <legend class="mb-2 text-[13px] font-medium text-fg">{{ t('factory_erp.export_docs.shipments') }}</legend>
                <p v-if="!free.length" class="rounded-lg bg-subtle px-3 py-2 text-[12.5px] text-muted">{{ t('factory_erp.export_docs.no_free') }}</p>
                <ul v-else class="divide-y divide-line rounded-lg border border-line">
                    <li v-for="shipment in free" :key="shipment.id">
                        <label class="flex items-center gap-3 px-3 py-2 text-[13px]">
                            <input v-model="picked" type="checkbox" class="size-4 accent-brand" :value="shipment.id" />
                            <span class="font-mono font-medium" dir="ltr">{{ shipment.number }}</span>
                            <span class="text-muted">{{ day(shipment.ship_on) }}</span>
                            <span class="ms-auto tabular">{{ money(shipment.value_minor, shipment.currency) }}</span>
                        </label>
                    </li>
                </ul>
                <p v-if="picked.length" class="mt-2 text-end text-[13px] font-semibold">{{ t('factory_erp.export_docs.total', { value: money(total, currency) }) }}</p>
            </fieldset>
            <template #footer>
                <AppButton variant="ghost" @click="making = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!lcId || !picked.length" @click="make">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
