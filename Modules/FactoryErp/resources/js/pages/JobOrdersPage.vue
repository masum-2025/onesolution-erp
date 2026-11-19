<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { Plus, Truck } from 'lucide-vue-next';
import { DateInput, MoneyInput, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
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

/**
 * Job work (subcontract): pieces of an order's stage (print, embroidery,
 * wash …) given to outside vendors. Open job orders first, flagged when due
 * soon or late, with what is out with the vendor. A new job order picks the
 * order, its stage, the vendor (Accounting's vendors), the rate per piece or
 * per dozen and the due day. All with factory_erp.subcontract.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const router = useRouter();
const status = ref('open');
const tabs = computed(() => ['open', 'closed', 'cancelled'].map((key) => ({ key, label: t(`factory_erp.jobs.statuses.${key}`) })));
const list = useResource(() => api.jobOrders({ status: status.value }));
watch(status, () => list.reload());
const jobs = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? { orders: [], vendors: [] });
const vendorName = (id) => meta.value.vendors.find((vendor) => vendor.id === id)?.name ?? '—';
const orderNumber = (id) => meta.value.orders.find((order) => order.id === id)?.number ?? '—';
const stageName = (job) => meta.value.orders.find((order) => order.id === job.order_id)?.stages.find((stage) => stage.id === job.stage_id)?.name ?? '—';
const money = (minor, currency) => formatMoney({ amount: minor, currency });
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });

// A new job order.
const making = ref(false);
const vendors = ref([]);
const form = reactive({ order_id: '', stage_id: '', vendor_party_id: '', rate_minor: null, rate_bad: false, rate_per: 'piece', due_on: '', note: '' });
const errors = ref({});
const saving = ref(false);
const openOrders = computed(() => meta.value.orders.filter((order) => order.status !== 'shipped' && order.stages.length));
const stages = computed(() => meta.value.orders.find((order) => order.id === form.order_id)?.stages ?? []);
watch(() => form.order_id, () => { form.stage_id = stages.value[0]?.id ?? ''; });
async function openForm() {
    Object.assign(form, { order_id: openOrders.value[0]?.id ?? '', vendor_party_id: '', rate_minor: null, rate_bad: false, rate_per: 'piece', due_on: '', note: '' });
    form.stage_id = stages.value[0]?.id ?? '';
    errors.value = {};
    making.value = true;
    try {
        vendors.value = (await api.jobVendors()).data;
    } catch (error) {
        toast.error(error.message);
    }
}
const ready = computed(() => form.order_id && form.stage_id && form.vendor_party_id && form.rate_minor > 0 && !form.rate_bad && form.due_on);
async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const job = (await api.createJobOrder({
            order_id: form.order_id, stage_id: form.stage_id, vendor_party_id: form.vendor_party_id, rate_minor: form.rate_minor,
            rate_per: form.rate_per, due_on: form.due_on, ...(form.note.trim() ? { note: form.note.trim() } : {}),
        })).data;
        toast.success(t('factory_erp.jobs.made', { number: job.number }));
        router.push({ name: 'fac-job-order', params: { id: job.id } });
    } catch (error) {
        errors.value = error.errors ?? {};
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}

const exported = computed(() => ({
    module: 'factory_erp',
    page: 'factory_erp.job_orders',
    columns: [
        { key: 'number', label: t('factory_erp.export.number') },
        { key: 'order', label: t('factory_erp.jobs.order'), value: (job) => orderNumber(job.order_id) },
        { key: 'stage', label: t('factory_erp.jobs.stage'), value: stageName },
        { key: 'vendor', label: t('factory_erp.jobs.vendor'), value: (job) => vendorName(job.vendor_party_id) },
        { key: 'sent', label: t('factory_erp.jobs.sent'), type: 'number', value: (job) => job.totals.sent },
        { key: 'out', label: t('factory_erp.jobs.out'), type: 'number', value: (job) => job.totals.out },
        { key: 'due_on', label: t('factory_erp.jobs.due_on'), type: 'date' },
        { key: 'status', label: t('factory_erp.export.status'), value: (job) => t(`factory_erp.jobs.statuses.${job.status}`) },
    ],
    rows: jobs.value,
}));
</script>

<template>
    <PageFrame guide="factory_erp.guide.jobs" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.jobs.title')" :description="t('factory_erp.jobs.text')" width="full" :export="exported">
        <template v-if="setup.can('subcontract')" #actions>
            <AppButton variant="primary" :icon="Plus" @click="openForm">{{ t('factory_erp.jobs.new') }}</AppButton>
        </template>
        <AppTabs v-model="status" :tabs="tabs" :label="t('factory_erp.jobs.title')" class="mb-4" />
        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <section v-else-if="!jobs.length" class="card"><EmptyState :icon="Truck" :title="t('factory_erp.jobs.empty_title')" :text="status === 'open' ? t('factory_erp.jobs.empty_text') : ''" /></section>
        <ul v-else class="card divide-y divide-line">
            <li v-for="job in jobs" :key="job.id">
                <RouterLink :to="{ name: 'fac-job-order', params: { id: job.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-subtle">
                    <span class="font-mono text-[13px] font-semibold text-brand" dir="ltr">{{ job.number }}</span>
                    <span class="min-w-0 flex-1 truncate text-[13px]">
                        <span class="font-medium text-fg">{{ vendorName(job.vendor_party_id) }}</span>
                        <span class="text-muted"> · {{ orderNumber(job.order_id) }} · {{ stageName(job) }}</span>
                    </span>
                    <span class="tabular text-[12.5px] text-muted">{{ t('factory_erp.jobs.sent_out', { sent: formatNumber(job.totals.sent), out: formatNumber(job.totals.out) }) }}</span>
                    <span class="tabular text-[12.5px] text-muted">{{ money(job.rate_minor, job.currency) }} / {{ t(`factory_erp.jobs.per.${job.rate_per}`) }}</span>
                    <AppBadge v-if="job.overdue" tone="bad" dot>{{ t('factory_erp.jobs.overdue', { date: day(job.due_on) }) }}</AppBadge>
                    <AppBadge v-else-if="job.due_soon" tone="warn" dot>{{ t('factory_erp.jobs.due', { date: day(job.due_on) }) }}</AppBadge>
                    <span v-else-if="job.status === 'open'" class="text-[12.5px] text-muted">{{ t('factory_erp.jobs.due', { date: day(job.due_on) }) }}</span>
                    <AppBadge v-if="job.bill_id" tone="ok">{{ t('factory_erp.jobs.billed') }}</AppBadge>
                </RouterLink>
            </li>
        </ul>

        <AppDialog :open="making" :icon="Truck" :title="t('factory_erp.jobs.new')" :description="t('factory_erp.jobs.dialog_text')" @close="making = false">
            <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="ready && save()">
                <AppField v-slot="{ id }" :label="t('factory_erp.jobs.order')" :error="errors.order_id?.[0] ?? null">
                    <select :id="id" v-model="form.order_id" class="field-input">
                        <option v-for="order in openOrders" :key="order.id" :value="order.id">{{ order.number }} · {{ order.style_code }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.jobs.stage')" :error="errors.stage_id?.[0] ?? null">
                    <select :id="id" v-model="form.stage_id" class="field-input">
                        <option v-for="stage in stages" :key="stage.id" :value="stage.id">{{ stage.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.jobs.vendor')" :hint="vendors.length ? '' : t('factory_erp.jobs.no_vendors')" :error="errors.vendor_party_id?.[0] ?? null">
                    <select :id="id" v-model="form.vendor_party_id" class="field-input">
                        <option value="" disabled>{{ t('factory_erp.jobs.pick_vendor') }}</option>
                        <option v-for="vendor in vendors" :key="vendor.id" :value="vendor.id">{{ vendor.name }}<template v-if="vendor.code"> ({{ vendor.code }})</template></option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.jobs.rate')" :error="errors.rate_minor?.[0] ?? null">
                    <MoneyInput :id="id" v-model="form.rate_minor" v-model:invalid="form.rate_bad" :currency="setup.currency.value" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.jobs.rate_per')">
                    <select :id="id" v-model="form.rate_per" class="field-input">
                        <option value="piece">{{ t('factory_erp.jobs.per.piece') }}</option>
                        <option value="dozen">{{ t('factory_erp.jobs.per.dozen') }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.jobs.due_on')" :error="errors.due_on?.[0] ?? null">
                    <DateInput :id="id" v-model="form.due_on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.downtime.note')">
                    <input :id="id" v-model="form.note" class="field-input" maxlength="300" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="making = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="saving" :disabled="!ready" @click="save">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
