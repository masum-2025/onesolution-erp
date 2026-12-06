<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, BadgeCheck, Ban, ChevronDown, ExternalLink, FileWarning, Plus, Printer, SearchX, Send, Trash2, Upload } from 'lucide-vue-next';
import { DateInput, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppMenu from '@/components/AppMenu.vue';
import EmptyState from '@/components/EmptyState.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { appUrl } from '@/lib/basePath';
import PaperFooter from '@/components/PaperFooter.vue';
import PaperHead from '@/components/PaperHead.vue';
import { companyPaper } from '@/lib/paper';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { direction, i18n, languageName, loadNamespaces, t, tIn } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import RealisationPanel from '../components/RealisationPanel.vue';

/**
 * One export document set: its L/C and shipments (changed while a draft),
 * the checklist of documents the L/C asks for (reference, date, done, a
 * scan; more can be added), the discrepancies the system sees and the
 * bank's notes; sent to the bank, found discrepant or accepted (the due
 * date follows); and the bank's covering letter and bill of exchange,
 * printed in the paper's language.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const org = currentOrganization();
const route = useRoute();
const view = useResource(() => api.exportDoc(route.params.id));
const doc = computed(() => view.data.value?.data ?? null);
const meta = computed(() => view.data.value?.meta ?? {});
const lc = computed(() => meta.value.lc ?? null);
const can = computed(() => meta.value.can ?? {});
const draft = computed(() => doc.value?.status === 'draft');
const editable = computed(() => draft.value && can.value.commercial);
const money = (minor) => formatMoney({ amount: minor, currency: doc.value?.currency });
const day = (date) => (date ? formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' }) : '—');
const tones = { draft: 'neutral', submitted: 'info', discrepant: 'bad', accepted: 'warn', realised: 'ok', cancelled: 'neutral' };

const busy = ref(false);
async function run(call, done) {
    busy.value = true;
    try {
        await call();
        if (done) toast.success(done);
        view.reload();
        return true;
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('factory_erp.conflict'));
            view.reload();
            return false;
        }
        toast.error(Object.values(error.errors ?? {})[0]?.[0] ?? error.message);
        return false;
    } finally {
        busy.value = false;
    }
}

// Shipments (draft only).
const setShipments = (ids) => run(() => api.updateExportDoc(doc.value.id, { shipment_ids: ids, base_version: doc.value.version }), t('factory_erp.export_docs.saved'));
const addShipment = (id) => setShipments([...doc.value.shipment_ids, id]);
const dropShipment = (id) => setShipments(doc.value.shipment_ids.filter((other) => other !== id));

// Checklist: each row saves on its own.
const rows = ref({});
watch(() => meta.value.items, (items) => {
    rows.value = Object.fromEntries((items ?? []).map((item) => [item.id, { ref_no: item.ref_no ?? '', issued_on: item.issued_on ?? '', done: item.done }]));
}, { immediate: true });
const saveRow = (item) => {
    const row = rows.value[item.id];
    if ((row.ref_no ?? '') === (item.ref_no ?? '') && (row.issued_on || null) === item.issued_on && row.done === item.done) return;
    run(() => api.updateExportItem(doc.value.id, item.id, { ref_no: row.ref_no.trim() || null, issued_on: row.issued_on || null, done: row.done }), null);
};
const toggleDone = (item) => {
    rows.value[item.id].done = !rows.value[item.id].done;
    saveRow(item);
};
const notOnList = computed(() => (meta.value.documents ?? []).filter((key) => !(meta.value.items ?? []).some((item) => item.document === key)));
const adding = ref('');
async function addItem() {
    if (!adding.value) return;
    if (await run(() => api.addExportItem(doc.value.id, adding.value), t('factory_erp.export_docs.item_added'))) adding.value = '';
}
async function removeItem(item) {
    const yes = await confirmAction({ title: t('factory_erp.export_docs.remove_item', { name: t(`factory_erp.lcs.docs.${item.document}`) }), message: t('factory_erp.export_docs.remove_item_text'), confirmLabel: t('factory_erp.permits.remove'), danger: true });
    if (yes) run(() => api.removeExportItem(doc.value.id, item.id), null);
}
const attach = (item, event) => {
    const file = event.target.files?.[0];
    if (file) run(() => api.attachExportItem(doc.value.id, item.id, file), t('factory_erp.export_docs.file_added'));
};
async function openFile(item) {
    try {
        const { data } = await api.exportItemLink(doc.value.id, item.id);
        window.open(appUrl(data.url), '_blank', 'noopener');
    } catch (error) {
        toast.error(error.message);
    }
}
const missing = computed(() => (meta.value.items ?? []).filter((item) => item.required && !item.done).length);

// Bank steps.
const stepping = ref(null); // submit | discrepant | accept
const step = ref({ on: '', bank_ref: '', notes: '' });
function open(kind) {
    step.value = { on: meta.value.today ?? '', bank_ref: doc.value.bank_ref ?? '', notes: '' };
    stepping.value = kind;
}
async function finish() {
    const kind = stepping.value;
    const ref = step.value.bank_ref.trim() || null;
    const body = kind === 'submit' ? { submitted_on: step.value.on, bank_ref: ref }
        : kind === 'accept' ? { accepted_on: step.value.on, bank_ref: ref }
            : { notes: step.value.notes.split('\n').map((line) => line.trim()).filter(Boolean), bank_ref: ref };
    if (await run(() => api.exportDocStep(doc.value.id, kind, { ...body, base_version: doc.value.version }), t(`factory_erp.export_docs.done_${kind}`))) stepping.value = null;
}
const stepReady = computed(() => (stepping.value === 'discrepant' ? step.value.notes.trim().length >= 2 : !!step.value.on));
async function cancel() {
    const yes = await confirmAction({ title: t('factory_erp.export_docs.cancel_title', { number: doc.value.number }), message: t('factory_erp.export_docs.cancel_text'), confirmLabel: t('factory_erp.export_docs.cancel'), danger: true });
    if (yes) run(() => api.exportDocStep(doc.value.id, 'cancel', { base_version: doc.value.version }), t('factory_erp.export_docs.done_cancel'));
}
const canCancel = computed(() => doc.value && (draft.value ? can.value.commercial : ['submitted', 'discrepant'].includes(doc.value.status) && can.value.manage));

// Printing in the paper's language (the company's rule, else English).
const paper = ref('letter');
const paperLocale = ref('');
watch(() => setup.rules.value.paper_language, (value) => {
    if (!paperLocale.value) paperLocale.value = i18n.locales.includes(value) ? value : (i18n.locales.includes('en') ? 'en' : i18n.locale);
}, { immediate: true });
const pt = (key, params = {}) => tIn(paperLocale.value, key, params);
const pn = (value) => formatNumber(value, { locale: paperLocale.value });
const pm = (minor) => formatMoney({ amount: minor, currency: doc.value?.currency }, paperLocale.value);
const pday = (date) => (date ? formatDate(`${date}T00:00:00Z`, { dateStyle: 'long', timeZone: 'UTC', locale: paperLocale.value }) : '');
// The name on the paper's head, and over the signature.
const seller = computed(() => companyPaper(undefined, paperLocale.value || undefined)?.name || (meta.value.seller?.name ?? org.name));
const printItems = computed(() => ['letter', 'bill'].map((key) => ({ label: t(`factory_erp.export_docs.print_${key}`), icon: Printer, onSelect: () => print(key) })));
async function print(which) {
    paper.value = which;
    await loadNamespaces(['factory_erp'], paperLocale.value);
    await nextTick();
    globalThis.print?.();
}
</script>

<template>
    <PageFrame guide="factory_erp.guide.export_doc" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="doc ? doc.number : ''" :description="doc && lc ? `${lc.number} · ${meta.buyer?.name ?? ''}` : ''" :resource="view" :not-found="{ icon: SearchX, title: t('factory_erp.export_docs.not_found') }" :skeleton-rows="8" width="full" own-paper>
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'fac-export-docs' }" :icon="ArrowLeft" class="mb-3 print:hidden">{{ t('factory_erp.export_docs.title') }}</AppButton>
        </template>
        <template #eyebrow>
            <AppBadge class="mb-2" :tone="tones[doc.status]" dot>{{ t(`factory_erp.export_docs.statuses.${doc.status}`) }}</AppBadge>
        </template>
        <template v-if="doc" #actions>
            <select v-model="paperLocale" class="field-input w-36" :aria-label="t('factory_erp.shipments.paper_language')" :title="t('factory_erp.shipments.paper_language')">
                <option v-for="code in i18n.locales" :key="code" :value="code">{{ languageName(code) }}</option>
            </select>
            <AppMenu :items="printItems" :label="t('factory_erp.shipments.print')">
                <template #trigger="{ toggle, attrs }">
                    <AppButton :icon="Printer" :icon-end="ChevronDown" v-bind="attrs" @click="toggle(false)">{{ t('factory_erp.shipments.print') }}</AppButton>
                </template>
            </AppMenu>
            <AppButton v-if="canCancel" :icon="Ban" @click="cancel">{{ t('factory_erp.export_docs.cancel') }}</AppButton>
            <template v-if="can.commercial">
                <AppButton v-if="doc.status === 'submitted'" :icon="FileWarning" @click="open('discrepant')">{{ t('factory_erp.export_docs.discrepant') }}</AppButton>
                <AppButton v-if="['submitted', 'discrepant'].includes(doc.status)" variant="primary" :icon="BadgeCheck" @click="open('accept')">{{ t('factory_erp.export_docs.accept') }}</AppButton>
                <AppButton v-if="draft" variant="primary" :icon="Send" :disabled="!doc.shipment_ids.length" @click="open('submit')">{{ t('factory_erp.export_docs.submit') }}</AppButton>
            </template>
        </template>
        <template v-if="doc && lc">
            <section class="card mb-5 grid gap-4 p-5 sm:grid-cols-4 print:hidden">
                <div>
                    <p class="text-[12px] text-muted">{{ t('factory_erp.btb.master') }}</p>
                    <RouterLink :to="{ name: 'fac-lc', params: { id: lc.id } }" class="font-mono text-[15px] font-semibold text-brand hover:underline" dir="ltr">{{ lc.number }}</RouterLink>
                    <p class="text-[12px] text-muted">{{ t('factory_erp.export_docs.presented', { value: money(meta.presented_minor), ceiling: money(lc.ceiling_minor) }) }}</p>
                </div>
                <div>
                    <p class="text-[12px] text-muted">{{ t('factory_erp.export_docs.value') }}</p>
                    <p class="tabular text-[15px] font-semibold text-fg">{{ money(doc.value_minor) }}</p>
                </div>
                <div>
                    <p class="text-[12px] text-muted">{{ t('factory_erp.export_docs.submitted_on') }}</p>
                    <p class="text-[15px] font-semibold text-fg">{{ day(doc.submitted_on) }}</p>
                    <p v-if="doc.bank_ref" class="font-mono text-[12px] text-muted" dir="ltr">{{ doc.bank_ref }}</p>
                </div>
                <div>
                    <p class="text-[12px] text-muted">{{ t('factory_erp.export_docs.due_on') }}</p>
                    <p class="text-[15px] font-semibold text-fg">{{ day(doc.due_on) }}</p>
                    <p v-if="doc.accepted_on" class="text-[12px] text-muted">{{ t('factory_erp.export_docs.accepted_text', { date: day(doc.accepted_on), days: formatNumber(lc.payment_days) }) }}</p>
                </div>
            </section>

            <section v-if="doc.discrepancies.length || doc.bank_notes.length" class="mb-5 rounded-xl bg-warn-soft px-5 py-3 text-[13px] print:hidden" role="status">
                <p class="font-semibold text-fg">{{ t('factory_erp.export_docs.discrepancies') }}</p>
                <ul class="mt-1 list-disc ps-5">
                    <li v-for="code in doc.discrepancies" :key="code">{{ t(`factory_erp.export_docs.codes.${code}`) }}</li>
                    <li v-for="(note, index) in doc.bank_notes" :key="`n${index}`">{{ t('factory_erp.export_docs.bank_says', { note }) }}</li>
                </ul>
                <p v-if="doc.buyer_waived" class="mt-1 text-muted">{{ t('factory_erp.export_docs.buyer_waived') }}</p>
            </section>

            <RealisationPanel v-if="['accepted', 'realised'].includes(doc.status)" :doc="doc" :can-record="!!can.commercial" :can-reverse="!!can.manage" @changed="view.reload()" />

            <section class="card mb-5 print:hidden">
                <header class="border-b border-line px-5 py-3"><h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.export_docs.shipments') }}</h2></header>
                <EmptyState v-if="!(meta.shipments ?? []).length" compact :icon="FileWarning" :title="t('factory_erp.export_docs.no_shipments')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="item in meta.shipments" :key="item.id" class="flex flex-wrap items-center gap-3 px-5 py-2.5">
                        <RouterLink :to="{ name: 'fac-shipment', params: { id: item.id } }" class="font-mono text-[13px] font-semibold text-brand hover:underline" dir="ltr">{{ item.number }}</RouterLink>
                        <span class="min-w-0 flex-1 text-[12.5px] text-muted">{{ day(item.ship_on) }}</span>
                        <span class="tabular font-semibold">{{ money(item.value_minor) }}</span>
                        <AppButton v-if="editable && meta.shipments.length > 1" size="sm" variant="ghost" :icon="Trash2" :aria-label="t('factory_erp.export_docs.drop_shipment', { number: item.number })" @click="dropShipment(item.id)" />
                    </li>
                </ul>
                <div v-if="editable && (meta.free_shipments ?? []).length" class="border-t border-line px-5 py-3">
                    <p class="mb-2 text-[12.5px] text-muted">{{ t('factory_erp.export_docs.free_text') }}</p>
                    <div class="flex flex-wrap gap-2">
                        <AppButton v-for="item in meta.free_shipments" :key="item.id" size="sm" :icon="Plus" @click="addShipment(item.id)">{{ item.number }} · {{ money(item.value_minor) }}</AppButton>
                    </div>
                </div>
            </section>

            <section class="card print:hidden">
                <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-3">
                    <div>
                        <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.export_docs.checklist') }}</h2>
                        <p class="text-[12.5px] text-muted">{{ missing ? t('factory_erp.export_docs.missing', { count: formatNumber(missing) }) : t('factory_erp.export_docs.all_done') }}<template v-if="draft && !meta.complete_to_submit"> · {{ t('factory_erp.export_docs.may_submit') }}</template></p>
                    </div>
                    <div v-if="editable && notOnList.length" class="flex gap-2">
                        <select v-model="adding" class="field-input h-9 w-48" :aria-label="t('factory_erp.export_docs.add_item')">
                            <option value="" disabled>{{ t('factory_erp.export_docs.add_item') }}</option>
                            <option v-for="key in notOnList" :key="key" :value="key">{{ t(`factory_erp.lcs.docs.${key}`) }}</option>
                        </select>
                        <AppButton size="sm" :icon="Plus" :disabled="!adding" @click="addItem">{{ t('factory_erp.btb.add_po') }}</AppButton>
                    </div>
                </header>
                <EmptyState v-if="!(meta.items ?? []).length" compact :icon="FileWarning" :title="t('factory_erp.export_docs.no_items')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="item in meta.items" :key="item.id" class="grid gap-2 px-5 py-3 sm:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_10rem_auto] sm:items-center">
                        <label class="flex items-center gap-3 text-[13.5px]">
                            <input type="checkbox" class="size-4 accent-brand" :checked="rows[item.id]?.done" :disabled="!editable || busy" @change="toggleDone(item)" />
                            <span class="font-medium text-fg">{{ t(`factory_erp.lcs.docs.${item.document}`) }}</span>
                            <AppBadge v-if="!item.required" tone="neutral">{{ t('factory_erp.export_docs.extra') }}</AppBadge>
                        </label>
                        <input v-if="rows[item.id]" v-model="rows[item.id].ref_no" class="field-input h-9 font-mono" dir="ltr" maxlength="60" :disabled="!editable" :placeholder="t('factory_erp.export_docs.ref_no')" :aria-label="t('factory_erp.export_docs.ref_no')" @change="saveRow(item)" />
                        <DateInput v-if="rows[item.id]" v-model="rows[item.id].issued_on" :disabled="!editable" :aria-label="t('factory_erp.permits.issued_on')" @update:model-value="saveRow(item)" />
                        <div class="flex items-center justify-end gap-1">
                            <AppButton v-if="item.has_file" size="sm" variant="ghost" :icon="ExternalLink" @click="openFile(item)">{{ t('factory_erp.permits.open') }}</AppButton>
                            <label v-if="editable" class="inline-flex h-8 cursor-pointer items-center gap-1 rounded-lg px-2 text-[12.5px] text-muted hover:bg-subtle" :title="t('factory_erp.export_docs.attach', { max: formatNumber(meta.permit_max_kb ?? 0) })">
                                <Upload class="size-4" aria-hidden="true" /><span>{{ t('factory_erp.permits.file') }}</span>
                                <input type="file" accept=".pdf,.jpg,.jpeg,.png" class="sr-only" @change="attach(item, $event)" />
                            </label>
                            <AppButton v-if="editable && !item.required" size="sm" variant="ghost" :icon="Trash2" :aria-label="t('factory_erp.export_docs.remove_item', { name: t(`factory_erp.lcs.docs.${item.document}`) })" @click="removeItem(item)" />
                        </div>
                    </li>
                </ul>
            </section>

            <!-- Printed: the covering letter to the bank, or the bill of exchange for the set. -->
            <article class="hidden text-[12px] text-black print:block" :lang="paperLocale" :dir="direction(paperLocale)">
                <header class="flex items-start justify-between border-b border-black pb-3">
                    <PaperHead :name="seller" :locale="paperLocale" />
                    <div class="text-end">
                        <div class="text-[18px] font-bold uppercase">{{ pt(`factory_erp.export_docs.paper.${paper}_title`) }}</div>
                        <div class="font-mono" dir="ltr">{{ doc.number }}</div>
                        <div>{{ pday(doc.submitted_on ?? meta.today) }}</div>
                    </div>
                </header>
                <section v-if="paper === 'letter'" class="space-y-3 py-4 text-[13px] leading-relaxed">
                    <p>{{ pt('factory_erp.lcs.paper.to', { bank: lc.advising_bank ?? lc.issuing_bank }) }}</p>
                    <p>{{ pt('factory_erp.export_docs.paper.letter_body', { lc: lc.number, date: pday(lc.issued_on), issuer: lc.issuing_bank, value: pm(doc.value_minor), buyer: meta.buyer?.name ?? '' }) }}</p>
                    <table class="w-full border-collapse">
                        <thead><tr class="border-b border-black text-start"><th class="py-1 text-start">{{ pt('factory_erp.export_docs.paper.document') }}</th><th class="py-1 text-start">{{ pt('factory_erp.export_docs.ref_no') }}</th><th class="py-1 text-start">{{ pt('factory_erp.permits.issued_on') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="item in meta.items" :key="item.id" class="border-b border-gray-300">
                                <td class="py-1">{{ pt(`factory_erp.lcs.docs.${item.document}`) }}</td><td class="py-1 font-mono" dir="ltr">{{ item.ref_no ?? '—' }}</td><td class="py-1">{{ pday(item.issued_on) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p>{{ pt('factory_erp.export_docs.paper.shipments', { list: (meta.shipments ?? []).map((item) => item.number).join(', ') }) }}</p>
                    <p>{{ pt('factory_erp.export_docs.paper.letter_close', { days: pn(lc.payment_days) }) }}</p>
                    <p class="pt-12">{{ pt('factory_erp.lcs.paper.for', { seller }) }}<br />____________________________</p>
                </section>
                <section v-else class="space-y-4 py-4 text-[13px] leading-relaxed">
                    <p class="text-[15px] font-semibold">{{ pt('factory_erp.lcs.paper.exchange_for', { amount: pm(doc.value_minor) }) }}</p>
                    <p>
                        {{ lc.payment_days > 0 ? pt('factory_erp.lcs.paper.at_days', { days: pn(lc.payment_days) }) : pt('factory_erp.lcs.paper.at_sight') }}
                        {{ pt('factory_erp.lcs.paper.bill_body', { bank: lc.advising_bank ?? lc.issuing_bank, amount: pm(doc.value_minor), lc: lc.number, date: pday(lc.issued_on), issuer: lc.issuing_bank }) }}
                    </p>
                    <p>{{ pt('factory_erp.lcs.paper.to', { bank: lc.issuing_bank }) }}</p>
                    <p class="pt-12">{{ pt('factory_erp.lcs.paper.for', { seller }) }}<br />____________________________</p>
                </section>
                <PaperFooter :locale="paperLocale" />
            </article>
        </template>

        <AppDialog :open="stepping !== null" :icon="stepping === 'discrepant' ? FileWarning : stepping === 'accept' ? BadgeCheck : Send" :title="stepping ? t(`factory_erp.export_docs.${stepping}_title`) : ''" :description="stepping ? t(`factory_erp.export_docs.${stepping}_text`, { count: formatNumber(missing), days: formatNumber(lc?.payment_days ?? 0) }) : ''" @close="stepping = null">
            <div class="grid gap-3 sm:grid-cols-2">
                <AppField v-if="stepping !== 'discrepant'" v-slot="{ id }" :label="t(stepping === 'accept' ? 'factory_erp.btb.accepted_on' : 'factory_erp.export_docs.submitted_on')">
                    <DateInput :id="id" v-model="step.on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.export_docs.bank_ref')" :hint="t('factory_erp.export_docs.bank_ref_hint')">
                    <input :id="id" v-model="step.bank_ref" class="field-input font-mono" dir="ltr" maxlength="60" />
                </AppField>
                <AppField v-if="stepping === 'discrepant'" v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.export_docs.bank_notes')" :hint="t('factory_erp.export_docs.bank_notes_hint')">
                    <textarea :id="id" v-model="step.notes" rows="4" class="field-input" />
                </AppField>
            </div>
            <template #footer>
                <AppButton variant="ghost" @click="stepping = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!stepReady" @click="finish">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
