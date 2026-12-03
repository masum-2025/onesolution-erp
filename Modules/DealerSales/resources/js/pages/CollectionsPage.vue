<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Ban, BadgeCheck, ChevronDown, FileText, HandCoins, Landmark, Plus, Undo2, Upload } from 'lucide-vue-next';
import { AppBadge, AppButton, ListPager, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { formatDate, formatDateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { dealerSalesApi } from '../api';
import CollectionDialog from '../components/CollectionDialog.vue';
import { COLLECTION_METHODS, COLLECTION_STATUSES, collectionTone, money } from '../lib';

/**
 * Money collected from dealers of the unit and below: by status and way of
 * paying (and one dealer, from its account). One opens in place with where
 * its money went and its history. A cheque moves received -> deposited ->
 * cleared (never by the person who collected it), or bounces (a reason, and
 * the fee the company charges) or is cancelled while still in hand. A
 * deposit slip or cheque photo is added by whoever may collect.
 */
const ds = dealerSalesApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const status = ref(route.query.status ?? '');
const method = ref(route.query.method ?? '');
const dealerId = ref(route.query.dealer ?? '');
const page = ref(Number(route.query.page) || 1);
const query = () => ({ ...(status.value ? { status: status.value } : {}), ...(method.value ? { method: method.value } : {}), ...(dealerId.value ? { dealer_id: dealerId.value } : {}) });
const list = useResource(() => ds.collections({ ...query(), page: page.value }));
const lookups = useResource(() => ds.lookups());
const look = computed(() => lookups.data.value?.data ?? null);
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
const filtered = computed(() => !!(status.value || method.value || dealerId.value));
const mayCollect = can('dealer_sales.collect');
watch([status, method], () => { page.value = 1; reload(); });
function reload() {
    const { status: s, method: m, dealer_id: d } = query();
    router.replace({ query: { ...(s ? { status: s } : {}), ...(m ? { method: m } : {}), ...(d ? { dealer: d } : {}), ...(page.value > 1 ? { page: page.value } : {}) } });
    list.reload();
}
function goPage(next) {
    page.value = next;
    reload();
}
function allDealers() {
    dealerId.value = '';
    page.value = 1;
    reload();
}

// One collection opened in place.
const opened = ref(null);
const detail = ref(null);
const busy = ref(null);
async function open(id) {
    if (opened.value === id) {
        opened.value = null;
        return;
    }
    opened.value = id;
    detail.value = null;
    try {
        detail.value = (await ds.collection(id)).data;
    } catch (error) {
        toast.error(error.message);
        opened.value = null;
    }
}
if (route.query.open) open(String(route.query.open));

const STEP_ICONS = { deposit: Landmark, clear: BadgeCheck, bounce: Undo2, cancel: Ban };
const steps = computed(() => (detail.value ? ['deposit', 'clear', 'bounce', 'cancel'].filter((name) => detail.value.can[name]) : []));
async function step(name) {
    const row = detail.value;
    const confirmed = await confirmAction({
        title: t(`dealer_sales.collection_steps.${name}_title`, { number: row.number }),
        message: t(`dealer_sales.collection_steps.${name}_text`, { amount: money(row.amount_minor, row.currency), cheque: row.cheque_no ?? '', name: row.dealer_name ?? '—' }),
        confirmLabel: t(`dealer_sales.collection_steps.${name}`),
        ...(['bounce', 'cancel'].includes(name) ? { reason: 'required', danger: true } : {}),
    });
    if (!confirmed) return;
    busy.value = name;
    try {
        detail.value = (await ds.collectionStep(row.id, name, { base_version: row.version, ...(confirmed.reason ? { note: confirmed.reason } : {}) })).data;
        toast.success(t(`dealer_sales.collection_steps.${name}_done`));
        list.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

// Deposit slip or cheque photo (PDF or picture; the server checks type and size again).
let fileInput = null;
async function upload(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    busy.value = 'slip';
    try {
        detail.value = (await ds.addSlip(detail.value.id, file)).data;
        toast.success(t('dealer_sales.collections.slip_added'));
        list.reload();
    } catch (error) {
        toast.error(error.errors?.file?.[0] ?? error.message);
    } finally {
        busy.value = null;
    }
}

const recording = ref(false);
function recorded(row) {
    recording.value = false;
    list.reload();
    open(row.id);
}
function paidBy(row) {
    if (row.method === 'cheque') return [row.bank_name, row.cheque_no && `#${row.cheque_no}`, row.cheque_date && formatDate(row.cheque_date)].filter(Boolean).join(' · ');
    if (row.method === 'mfs') return [row.mfs_provider, row.reference].filter(Boolean).join(' · ');
    return row.reference ?? '';
}

const exported = computed(() => ({
    module: 'dealer_sales',
    page: 'dealer_sales.collections',
    columns: [
        { key: 'number', label: t('dealer_sales.fields.number') },
        { key: 'collected_on', label: t('dealer_sales.fields.collected_on'), value: (row) => formatDate(row.collected_on) },
        { key: 'dealer_name', label: t('dealer_sales.fields.dealer') },
        { key: 'method', label: t('dealer_sales.fields.method'), value: (row) => t(`dealer_sales.collection_methods.${row.method}`) },
        { key: 'reference', label: t('dealer_sales.fields.reference'), value: (row) => paidBy(row) },
        { key: 'amount_minor', label: t('dealer_sales.fields.amount'), value: (row) => money(row.amount_minor, row.currency) },
        { key: 'status', label: t('dealer_sales.fields.status'), value: (row) => t(`dealer_sales.collection_status.${row.status}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="dealer_sales.guide.collections" :title="t('dealer_sales.collections.title')" :description="t('dealer_sales.collections.text')" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: HandCoins, title: t(filtered ? 'dealer_sales.collections.empty_filtered' : 'dealer_sales.collections.empty'), text: t('dealer_sales.collections.empty_text') }">
        <template #actions>
            <AppButton v-if="mayCollect" variant="primary" :icon="Plus" @click="recording = true">{{ t('dealer_sales.collections.new') }}</AppButton>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-3 print:hidden">
                <select v-model="status" class="field-input w-auto" :aria-label="t('dealer_sales.fields.status')">
                    <option value="">{{ t('dealer_sales.common.any_status') }}</option>
                    <option v-for="value in COLLECTION_STATUSES" :key="value" :value="value">{{ t(`dealer_sales.collection_status.${value}`) }}</option>
                </select>
                <select v-model="method" class="field-input w-auto" :aria-label="t('dealer_sales.fields.method')">
                    <option value="">{{ t('dealer_sales.collections.any_method') }}</option>
                    <option v-for="value in COLLECTION_METHODS" :key="value" :value="value">{{ t(`dealer_sales.collection_methods.${value}`) }}</option>
                </select>
                <AppButton v-if="dealerId" variant="ghost" size="sm" @click="allDealers">{{ t('dealer_sales.collections.one_dealer') }}</AppButton>
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <button type="button" class="flex w-full flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-start hover:bg-surface-2" :aria-expanded="opened === row.id" @click="open(row.id)">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.dealer_name ?? '—' }} · {{ t(`dealer_sales.collection_methods.${row.method}`) }}</span>
                            <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ formatDate(row.collected_on) }}<template v-if="paidBy(row)"> · <span dir="auto">{{ paidBy(row) }}</span></template></span>
                        </span>
                        <span class="text-[14px] font-medium tabular-nums">{{ money(row.amount_minor, row.currency) }}</span>
                        <AppBadge :tone="collectionTone(row.status)" dot>{{ t(`dealer_sales.collection_status.${row.status}`) }}</AppBadge>
                        <ChevronDown class="size-4 text-muted transition-transform" :class="opened === row.id ? 'rotate-180' : ''" aria-hidden="true" />
                    </button>
                    <div v-if="opened === row.id" class="border-t border-line bg-surface-2 px-5 py-4 text-[13.5px]">
                        <p v-if="!detail" class="text-muted">{{ t('dealer_sales.common.loading') }}</p>
                        <template v-else>
                            <dl class="mb-3 grid grid-cols-2 gap-x-4 gap-y-1 sm:grid-cols-4">
                                <div><dt class="text-[12px] text-muted">{{ t('dealer_sales.collections.applied') }}</dt><dd class="tabular-nums">{{ money(detail.applied_minor, detail.currency) }}</dd></div>
                                <div><dt class="text-[12px] text-muted">{{ t('dealer_sales.collections.on_account') }}</dt><dd class="tabular-nums">{{ money(detail.on_account_minor, detail.currency) }}</dd></div>
                                <div v-if="detail.collected_by_name"><dt class="text-[12px] text-muted">{{ t('dealer_sales.collections.collected_by') }}</dt><dd>{{ detail.collected_by_name }}</dd></div>
                                <div v-if="detail.deposited_on"><dt class="text-[12px] text-muted">{{ t('dealer_sales.collection_status.deposited') }}</dt><dd>{{ formatDate(detail.deposited_on) }}</dd></div>
                                <div v-if="detail.cleared_on"><dt class="text-[12px] text-muted">{{ t('dealer_sales.collection_status.cleared') }}</dt><dd>{{ formatDate(detail.cleared_on) }}</dd></div>
                                <div v-if="detail.bounced_on"><dt class="text-[12px] text-muted">{{ t('dealer_sales.collection_status.bounced') }}</dt><dd>{{ formatDate(detail.bounced_on) }}</dd></div>
                            </dl>
                            <p v-if="detail.on_account_minor > 0 && detail.status === 'cleared'" class="mb-2 text-[12.5px] text-muted">{{ t('dealer_sales.collections.on_account_hint') }}</p>
                            <p v-if="detail.bounce_fee_invoice_id" class="mb-2 rounded-md bg-bad-soft px-3 py-2">{{ t('dealer_sales.collections.bounce_fee') }}</p>
                            <p v-if="detail.note" class="mb-2">{{ detail.note }}</p>

                            <template v-if="detail.allocations.length">
                                <h3 class="mb-1 text-[12.5px] font-semibold text-muted">{{ t('dealer_sales.collections.allocations') }}</h3>
                                <ul class="mb-3 space-y-1">
                                    <li v-for="line in detail.allocations" :key="line.invoice_id" class="flex flex-wrap gap-x-3" :class="line.voided ? 'line-through opacity-60' : ''">
                                        <span class="flex-1 font-mono" dir="ltr">{{ line.invoice_number ?? '—' }}</span>
                                        <span class="w-28 text-end tabular-nums">{{ money(line.amount_minor, detail.currency) }}</span>
                                    </li>
                                </ul>
                            </template>

                            <h3 class="mb-1 text-[12.5px] font-semibold text-muted">{{ t('dealer_sales.collections.history') }}</h3>
                            <ol class="mb-3 space-y-1 text-[12.5px]">
                                <li v-for="(event, index) in detail.events" :key="index">
                                    <span class="font-medium">{{ t(`dealer_sales.collection_status.${event.to}`) }}</span>
                                    <span class="text-muted"> · {{ formatDateTime(event.at) }}<template v-if="event.by"> · {{ event.by }}</template></span>
                                    <span v-if="event.note" class="block text-muted">{{ event.note }}</span>
                                </li>
                            </ol>

                            <p v-if="detail.method === 'cheque' && detail.mine && ['received', 'deposited'].includes(detail.status)" class="mb-2 text-[12.5px] text-muted">{{ t('dealer_sales.collections.own_cheque') }}</p>
                            <div class="flex flex-wrap gap-2 print:hidden">
                                <AppButton v-for="name in steps" :key="name" :variant="name === 'clear' ? 'primary' : 'secondary'" :icon="STEP_ICONS[name]" :loading="busy === name" @click="step(name)">{{ t(`dealer_sales.collection_steps.${name}`) }}</AppButton>
                                <a v-if="detail.slip_url" :href="detail.slip_url" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 rounded-md px-3 py-2 text-[13.5px] font-medium text-brand hover:bg-surface"><FileText class="size-4" aria-hidden="true" />{{ t('dealer_sales.collections.open_slip') }}</a>
                                <template v-if="detail.can.slip">
                                    <input :ref="(el) => { fileInput = el; }" type="file" class="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp" capture="environment" @change="upload" />
                                    <AppButton variant="ghost" :icon="Upload" :loading="busy === 'slip'" @click="fileInput?.click()">{{ t(detail.has_slip ? 'dealer_sales.collections.replace_slip' : 'dealer_sales.collections.add_slip') }}</AppButton>
                                </template>
                            </div>
                        </template>
                    </div>
                </li>
            </ul>
        </section>
        <ListPager :page="meta.current_page ?? 1" :pages="meta.last_page ?? 1" @go="goPage" />

        <CollectionDialog :open="recording" :api="ds" :look="look" @close="recording = false" @saved="recorded" />
    </PageFrame>
</template>
