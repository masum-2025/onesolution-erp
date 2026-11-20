<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, ExternalLink, FileText, Landmark, Lock, Plus, Save, SearchX, Trash2, Upload } from 'lucide-vue-next';
import { DateInput, MoneyInput, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { appUrl } from '@/lib/basePath';
import EmptyState from '@/components/EmptyState.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { lcFormToApi, lcToForm, stagePercent } from '../lib';
import LcForm from '../components/LcForm.vue';
import AmendmentPanel from '../components/AmendmentPanel.vue';
import LcPosition from '../components/LcPosition.vue';

/**
 * One letter of credit: what it has paid for against its amount (with the
 * tolerance), its terms (changed with its version while open; by an
 * amendment once in use where the company asks for approval), the buyer's
 * orders it pays for (ticked), its BTB L/Cs against the limit, its
 * amendments, its permits (UD, UP …), its shipments, and closing it.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const route = useRoute();
const view = useResource(() => api.lc(route.params.id));
const lc = computed(() => view.data.value?.data ?? null);
const meta = computed(() => view.data.value?.meta ?? {});
const open = computed(() => lc.value?.status === 'open');
const canEdit = computed(() => open.value && (setup.can('merchandise') || setup.can('commercial')));
const can = computed(() => meta.value.can ?? {});
const lockedTerms = computed(() => meta.value.in_use && meta.value.amend_needs_approval);
const btbTones = { open: 'info', accepted: 'warn', paid: 'ok', closed: 'neutral', cancelled: 'neutral' };
const btbBar = computed(() => (meta.value.btb_position ? stagePercent(meta.value.btb_position.used_minor, meta.value.btb_position.limit_minor) : 0));

// Permits (UD, UP …) with their scans.
const adding = ref(false);
const permit = ref({ type: '', number: '', issued_on: '', value_minor: null, note: '' });
const permitFile = ref(null);
const permitErrors = ref({});
const permitBusy = ref(false);
function startPermit() {
    permit.value = { type: meta.value.permit_types?.[0] ?? '', number: '', issued_on: '', value_minor: null, note: '' };
    permitFile.value = null;
    permitErrors.value = {};
    adding.value = true;
}
async function addPermit() {
    permitBusy.value = true;
    permitErrors.value = {};
    try {
        await api.addPermit(lc.value.id, { ...permit.value, number: permit.value.number.trim(), note: permit.value.note.trim() }, permitFile.value);
        toast.success(t('factory_erp.permits.added'));
        adding.value = false;
        view.reload();
    } catch (error) {
        permitErrors.value = error.errors ?? {};
        if (!Object.keys(permitErrors.value).length) toast.error(error.message);
    } finally {
        permitBusy.value = false;
    }
}
async function openPermit(item) {
    try {
        const { data } = await api.permitLink(lc.value.id, item.id);
        window.open(appUrl(data.url), '_blank', 'noopener');
    } catch (error) {
        toast.error(error.message);
    }
}
async function removePermit(item) {
    const yes = await confirmAction({ title: t('factory_erp.permits.remove_title', { number: item.number }), message: t('factory_erp.permits.remove_text'), confirmLabel: t('factory_erp.permits.remove'), danger: true });
    if (!yes) return;
    try {
        await api.removePermit(lc.value.id, item.id);
        toast.success(t('factory_erp.permits.removed'));
        view.reload();
    } catch (error) {
        toast.error(error.message);
    }
}
const money = (minor) => formatMoney({ amount: minor, currency: lc.value?.currency });
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });

const form = ref(lcToForm());
const orderIds = ref([]);
watch(lc, (value) => {
    if (!value) return;
    form.value = lcToForm(value);
    orderIds.value = [...value.order_ids];
}, { immediate: true });
const body = computed(() => lcFormToApi(form.value));
const errors = ref({});
const busy = ref(false);
async function save(extra = {}) {
    busy.value = true;
    errors.value = {};
    try {
        await api.updateLc(lc.value.id, { ...body.value, order_ids: orderIds.value, ...extra, base_version: lc.value.version });
        toast.success(t('factory_erp.lcs.saved'));
        view.reload();
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('factory_erp.conflict'));
            view.reload();
            return;
        }
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
async function close() {
    const yes = await confirmAction({ title: t('factory_erp.lcs.close_title', { number: lc.value.number }), message: t('factory_erp.lcs.close_text'), confirmLabel: t('factory_erp.lcs.close') });
    if (yes) await save({ status: 'closed' });
}
const toggleOrder = (id) => {
    const index = orderIds.value.indexOf(id);
    if (index >= 0) orderIds.value.splice(index, 1);
    else orderIds.value.push(id);
};
</script>

<template>
    <PageFrame guide="factory_erp.guide.lc" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="lc ? lc.number : ''" :description="lc ? `${meta.buyer?.name ?? ''} · ${lc.issuing_bank}` : ''" :resource="view" :not-found="{ icon: SearchX, title: t('factory_erp.lcs.not_found') }" :skeleton-rows="8" width="full">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'fac-lcs' }" :icon="ArrowLeft" class="mb-3">{{ t('factory_erp.lcs.title') }}</AppButton>
        </template>
        <template #eyebrow>
            <AppBadge class="mb-2" :tone="open ? 'ok' : 'neutral'" dot>{{ t(`factory_erp.lcs.statuses.${lc.status}`) }}</AppBadge>
        </template>
        <template v-if="canEdit" #actions>
            <AppButton :icon="Lock" @click="close">{{ t('factory_erp.lcs.close') }}</AppButton>
            <AppButton variant="primary" :icon="Save" :loading="busy" :disabled="!body" @click="save()">{{ t('factory_erp.save') }}</AppButton>
        </template>
        <template v-if="lc">

            <section class="card mb-5 p-5">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <p class="text-[12px] text-muted">{{ t('factory_erp.lcs.used') }}</p>
                        <p class="tabular text-[20px] font-bold text-fg">{{ money(lc.usage.shipped) }} <span class="text-[13px] font-medium text-muted">/ {{ money(lc.amount_minor) }}</span></p>
                    </div>
                    <p class="text-[12.5px] text-muted">{{ t('factory_erp.lcs.usage_text', { left: money(lc.usage.left), ceiling: money(lc.ceiling_minor), drafts: money(lc.usage.drafts) }) }}</p>
                </div>
                <div class="mt-3 h-2 overflow-hidden rounded-full bg-subtle" role="progressbar" :aria-valuenow="stagePercent(lc.usage.shipped, lc.amount_minor)" aria-valuemin="0" aria-valuemax="100" :aria-label="t('factory_erp.lcs.used')">
                    <div class="h-full rounded-full bg-brand" :style="{ inlineSize: `${stagePercent(lc.usage.shipped, lc.amount_minor)}%` }" />
                </div>
            </section>

            <section class="card mb-5 p-5">
                <p v-if="lockedTerms && canEdit" class="mb-3 rounded-lg bg-warn-soft px-3 py-2 text-[12.5px] text-fg">{{ t('factory_erp.lcs.terms_by_amendment') }}</p>
                <LcForm v-model="form" :documents="meta.documents ?? []" :disabled="!canEdit" :errors="errors" />
            </section>

            <section class="card mb-5">
                <header class="border-b border-line px-5 py-3">
                    <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.lcs.orders') }}</h2>
                    <p class="text-[12.5px] text-muted">{{ t('factory_erp.lcs.orders_text') }}</p>
                </header>
                <EmptyState v-if="!(meta.orders ?? []).length" compact :icon="Landmark" :title="t('factory_erp.lcs.no_orders')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="order in meta.orders" :key="order.id">
                        <label class="flex items-center gap-3 px-5 py-2.5 text-[13.5px]">
                            <input type="checkbox" class="size-4 accent-brand" :checked="orderIds.includes(order.id)" :disabled="!canEdit" @change="toggleOrder(order.id)" />
                            <span class="font-mono font-medium" dir="ltr">{{ order.number }}</span>
                            <span class="text-muted">{{ order.po_number ?? '' }}</span>
                            <span class="ms-auto text-[12px] text-muted">{{ t(`factory_erp.statuses.${order.status}`) }} · {{ day(order.ship_on) }}</span>
                        </label>
                    </li>
                </ul>
            </section>

            <section class="card mb-5">
                <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-3">
                    <div>
                        <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.btb.title') }}</h2>
                        <p v-if="meta.btb_position" class="text-[12.5px] text-muted">
                            {{ t('factory_erp.btb.position_text', { used: money(meta.btb_position.used_minor), limit: money(meta.btb_position.limit_minor), percent: formatNumber(meta.btb_position.percent), left: money(meta.btb_position.left_minor) }) }}
                        </p>
                    </div>
                    <AppButton v-if="open && can.commercial" size="sm" :icon="Plus" :to="{ name: 'fac-btb-lcs', query: { lc: lc.id } }">{{ t('factory_erp.btb.new') }}</AppButton>
                </header>
                <div v-if="meta.btb_position" class="px-5 pt-3">
                    <div class="h-2 overflow-hidden rounded-full bg-subtle" role="progressbar" :aria-valuenow="btbBar" aria-valuemin="0" aria-valuemax="100" :aria-label="t('factory_erp.btb.title')">
                        <div class="h-full rounded-full" :class="meta.btb_position.left_minor < 0 ? 'bg-bad' : 'bg-brand'" :style="{ inlineSize: `${btbBar}%` }" />
                    </div>
                </div>
                <EmptyState v-if="!(meta.btb_lcs ?? []).length" compact :icon="Landmark" :title="t('factory_erp.btb.none_on_lc')" />
                <ul v-else class="mt-2 divide-y divide-line">
                    <li v-for="item in meta.btb_lcs" :key="item.id">
                        <RouterLink :to="{ name: 'fac-btb-lc', params: { id: item.id } }" class="flex flex-wrap items-center gap-3 px-5 py-3 hover:bg-subtle/60">
                            <span class="font-mono text-[13px] font-semibold" dir="ltr">{{ item.number }}</span>
                            <AppBadge :tone="btbTones[item.status]" dot>{{ t(`factory_erp.btb.statuses.${item.status}`) }}</AppBadge>
                            <span class="min-w-0 flex-1 text-[12.5px] text-muted">{{ meta.btb_suppliers?.[item.supplier_id] ?? '' }} · {{ t(`factory_erp.btb.purposes.${item.purpose}`) }}</span>
                            <span class="tabular font-semibold">{{ money(item.amount_minor) }}</span>
                        </RouterLink>
                    </li>
                </ul>
            </section>

            <AmendmentPanel class="mb-5" kind="master" :lc="lc" :amendments="meta.amendments ?? []" :people="meta.people ?? {}" :can-ask="open && can.commercial" :can-approve="can.approve" :needs-approval="meta.amend_needs_approval" @changed="view.reload()" />

            <section class="card mb-5">
                <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-3">
                    <div>
                        <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.permits.title') }}</h2>
                        <p class="text-[12.5px] text-muted">{{ t('factory_erp.permits.text') }}</p>
                    </div>
                    <AppButton v-if="open && can.commercial && (meta.permit_types ?? []).length" size="sm" :icon="Upload" @click="startPermit">{{ t('factory_erp.permits.add') }}</AppButton>
                </header>
                <EmptyState v-if="!(meta.permits ?? []).length" compact :icon="FileText" :title="t('factory_erp.permits.empty')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="item in meta.permits" :key="item.id" class="flex flex-wrap items-center gap-3 px-5 py-3">
                        <AppBadge tone="info">{{ t(`factory_erp.permits.types.${item.type}`) }}</AppBadge>
                        <span class="font-mono text-[13px] font-semibold" dir="ltr">{{ item.number }}</span>
                        <span class="min-w-0 flex-1 text-[12.5px] text-muted">{{ day(item.issued_on) }}<template v-if="item.value_minor !== null"> · {{ money(item.value_minor) }}</template></span>
                        <AppButton v-if="item.has_file" size="sm" variant="ghost" :icon="ExternalLink" @click="openPermit(item)">{{ t('factory_erp.permits.open') }}</AppButton>
                        <AppButton v-if="open && can.commercial" size="sm" variant="ghost" :icon="Trash2" :aria-label="t('factory_erp.permits.remove_title', { number: item.number })" @click="removePermit(item)" />
                    </li>
                </ul>
            </section>

            <LcPosition class="mb-5" :lc-id="lc.id" :version="lc.version" />

            <section class="card mb-5">
                <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-3">
                    <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.export_docs.title') }}</h2>
                    <AppButton v-if="can.commercial" size="sm" :icon="Plus" :to="{ name: 'fac-export-docs', query: { lc: lc.id } }">{{ t('factory_erp.export_docs.new') }}</AppButton>
                </header>
                <EmptyState v-if="!(meta.export_docs ?? []).length" compact :icon="FileText" :title="t('factory_erp.export_docs.none_on_lc')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="item in meta.export_docs" :key="item.id">
                        <RouterLink :to="{ name: 'fac-export-doc', params: { id: item.id } }" class="flex flex-wrap items-center gap-3 px-5 py-3 hover:bg-subtle/60">
                            <span class="font-mono text-[13px] font-semibold" dir="ltr">{{ item.number }}</span>
                            <AppBadge :tone="item.status === 'accepted' || item.status === 'realised' ? 'ok' : item.status === 'discrepant' ? 'bad' : 'neutral'" dot>{{ t(`factory_erp.export_docs.statuses.${item.status}`) }}</AppBadge>
                            <span class="min-w-0 flex-1 text-[12.5px] text-muted">{{ item.due_on ? t('factory_erp.export_docs.due', { date: day(item.due_on) }) : '' }}</span>
                            <span class="tabular font-semibold">{{ money(item.value_minor) }}</span>
                        </RouterLink>
                    </li>
                </ul>
            </section>

            <section class="card">
                <header class="border-b border-line px-5 py-3"><h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.shipments.title') }}</h2></header>
                <EmptyState v-if="!(meta.shipments ?? []).length" compact :icon="Landmark" :title="t('factory_erp.lcs.no_shipments')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="item in meta.shipments" :key="item.id">
                        <RouterLink :to="{ name: 'fac-shipment', params: { id: item.id } }" class="flex flex-wrap items-center gap-3 px-5 py-3 hover:bg-subtle/60">
                            <span class="font-mono text-[13px] font-semibold" dir="ltr">{{ item.number }}</span>
                            <AppBadge :tone="item.status === 'shipped' ? 'ok' : 'neutral'" dot>{{ t(`factory_erp.shipments.statuses.${item.status}`) }}</AppBadge>
                            <AppBadge v-if="item.discrepancies.length" tone="warn">{{ t('factory_erp.lcs.with_discrepancies', { count: formatNumber(item.discrepancies.length) }) }}</AppBadge>
                            <span class="min-w-0 flex-1 text-[12.5px] text-muted">{{ day(item.ship_on) }}</span>
                            <span class="tabular font-semibold">{{ money(item.value_minor) }}</span>
                        </RouterLink>
                    </li>
                </ul>
            </section>
        </template>

        <AppDialog :open="adding" :icon="Upload" :title="t('factory_erp.permits.add')" :description="t('factory_erp.permits.add_text', { max: formatNumber(meta.permit_max_kb ?? 0) })" @close="adding = false">
            <div class="grid gap-3 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('factory_erp.permits.type')" :error="permitErrors.type?.[0] ?? null">
                    <select :id="id" v-model="permit.type" class="field-input">
                        <option v-for="type in meta.permit_types ?? []" :key="type" :value="type">{{ t(`factory_erp.permits.types.${type}`) }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.permits.number')" :error="permitErrors.number?.[0] ?? null">
                    <input :id="id" v-model="permit.number" class="field-input font-mono" dir="ltr" maxlength="60" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.permits.issued_on')" :error="permitErrors.issued_on?.[0] ?? null">
                    <DateInput :id="id" v-model="permit.issued_on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.permits.value')">
                    <MoneyInput :id="id" v-model="permit.value_minor" :currency="lc?.currency" />
                </AppField>
                <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.permits.file')" :error="permitErrors.file?.[0] ?? null">
                    <input :id="id" type="file" accept=".pdf,.jpg,.jpeg,.png" class="field-input" @change="permitFile = $event.target.files?.[0] ?? null" />
                </AppField>
                <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.permits.note')">
                    <input :id="id" v-model="permit.note" class="field-input" maxlength="500" />
                </AppField>
            </div>
            <template #footer>
                <AppButton variant="ghost" @click="adding = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="permitBusy" :disabled="!permit.type || !permit.number.trim() || !permit.issued_on" @click="addPermit">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
