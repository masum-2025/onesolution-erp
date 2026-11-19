<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Ban, Check, CircleX, Factory, FilePen, FilePlus2, Inbox, Pencil, Send, ThumbsDown, ThumbsUp, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, CountInput, DateInput, MoneyInput, PageFrame, confirmAction, newOpId, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { merchandisingApi } from '../api';
import VariantGrid from '../components/VariantGrid.vue';
import { day, firstError, linesFrom, money, statusTone, variantsOf } from '../lib';

/**
 * One buyer's inquiry. New (or while open or quoted, changed): buyer, style,
 * pieces, target price and ship date, who handles it. Below, its quotations
 * revision by revision, newest first, with the steps this reader may take
 * (the server checks each again): send for approval, approve or give back
 * (someone else), send to the buyer, the buyer's yes or no, revise, and
 * make the factory order from the accepted one.
 */
const merchandising = merchandisingApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const isNew = computed(() => route.name === 'merchandising-inquiry-new');
const record = useResource(() => (isNew.value ? Promise.resolve({ data: null }) : merchandising.inquiry(route.params.id)));
const inquiry = computed(() => record.data.value?.data ?? null);
const editing = ref(false);
const showForm = computed(() => isNew.value || editing.value);

// Buyers, people and terms; the buyer's styles once a buyer is known.
const buyerId = ref('');
const lookups = useResource(() => merchandising.lookups(buyerId.value ? { buyer_id: buyerId.value } : {}));
const look = computed(() => lookups.data.value?.data ?? null);
watch(buyerId, () => lookups.reload());

const form = reactive({ buyer_id: '', style_id: '', title: '', season: '', quantity: null, currency_code: '', target_price_minor: null, target_ship_on: '', merchandiser_id: '', note: '' });
const errors = ref({});
const saving = ref(false);
const busy = ref(null);
const opId = newOpId();

watch([inquiry, look], ([value, options]) => {
    if (value) buyerId.value = value.buyer_id;
    if (isNew.value && options && !form.currency_code) form.currency_code = options.currency_code;
}, { immediate: true });
watch(() => form.buyer_id, (value) => {
    if (isNew.value) {
        buyerId.value = value;
        form.style_id = '';
    }
});

function startEdit() {
    const value = inquiry.value;
    Object.assign(form, {
        buyer_id: value.buyer_id, style_id: value.style_id ?? '', title: value.title, season: value.season ?? '', quantity: value.quantity,
        currency_code: value.currency_code, target_price_minor: value.target_price_minor, target_ship_on: value.target_ship_on ?? '',
        merchandiser_id: value.merchandiser_id ?? '', note: value.note ?? '',
    });
    errors.value = {};
    editing.value = true;
}

async function save() {
    const body = {
        style_id: form.style_id || null, title: form.title.trim(), season: form.season.trim() || null, quantity: form.quantity,
        currency_code: form.currency_code.trim().toUpperCase(), target_price_minor: form.target_price_minor, target_ship_on: form.target_ship_on || null,
        merchandiser_id: form.merchandiser_id || null, note: form.note.trim() || null,
    };
    saving.value = true;
    errors.value = {};
    try {
        if (isNew.value) {
            const { data } = await merchandising.createInquiry({ ...body, buyer_id: form.buyer_id, op_id: opId });
            toast.success(t('merchandising.common.saved'));
            router.replace({ name: 'merchandising-inquiry', params: { id: data.id } });
        } else {
            await merchandising.updateInquiry(inquiry.value.id, { ...body, base_version: inquiry.value.version });
            toast.success(t('merchandising.common.saved'));
            editing.value = false;
            record.reload();
        }
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}

async function closeInquiry(name) {
    const confirmed = await confirmAction({
        title: t(`merchandising.inquiry.confirm.${name}_title`), message: t(`merchandising.inquiry.confirm.${name}_text`),
        confirmLabel: t(`merchandising.steps.${name}`), reason: name === 'lose' ? 'required' : 'none', danger: true,
    });
    if (!confirmed) return;
    busy.value = name;
    try {
        await merchandising.inquiryStep(inquiry.value.id, name, { base_version: inquiry.value.version, ...(name === 'lose' ? { reason: confirmed.reason } : {}) });
        toast.success(t(`merchandising.inquiry.done.${name}`));
        record.reload();
    } catch (error) {
        if (error.code === 'version_conflict') record.reload();
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

// Quotations: a dialog to write the first one, change a draft, or revise a sent or rejected one.
const quotations = computed(() => inquiry.value?.quotations ?? []);
const quoting = ref(null);
const quote = reactive({ unit_price_minor: null, quantity: null, currency_code: '', incoterm: '', payment_terms: '', valid_until: '', note: '' });
const quoteErrors = ref({});

function openQuote(mode, from = null) {
    const base = from ?? {};
    Object.assign(quote, {
        unit_price_minor: base.unit_price_minor ?? inquiry.value.target_price_minor ?? null, quantity: base.quantity ?? inquiry.value.quantity,
        currency_code: base.currency_code ?? inquiry.value.currency_code, incoterm: base.incoterm ?? look.value?.incoterms?.[0] ?? '',
        payment_terms: base.payment_terms ?? '', valid_until: mode === 'edit' ? base.valid_until : '', note: mode === 'edit' ? (base.note ?? '') : '',
    });
    quoteErrors.value = {};
    quoting.value = { mode, quotation: from };
}

async function saveQuote() {
    const body = {
        unit_price_minor: quote.unit_price_minor, quantity: quote.quantity, currency_code: quote.currency_code.trim().toUpperCase(), incoterm: quote.incoterm,
        payment_terms: quote.payment_terms.trim() || null, note: quote.note.trim() || null, ...(quote.valid_until ? { valid_until: quote.valid_until } : {}),
    };
    const { mode, quotation } = quoting.value;
    busy.value = 'quote';
    quoteErrors.value = {};
    try {
        if (mode === 'new') await merchandising.quote(inquiry.value.id, body);
        if (mode === 'edit') await merchandising.updateQuotation(quotation.id, { ...body, base_version: quotation.version });
        if (mode === 'revise') await merchandising.quotationStep(quotation.id, 'revise', { ...body, base_version: quotation.version });
        toast.success(t('merchandising.common.saved'));
        quoting.value = null;
        record.reload();
    } catch (error) {
        quoteErrors.value = error.errors ?? {};
        if (!Object.keys(quoteErrors.value).length) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

async function quoteStep(quotation, name) {
    const reason = ['return', 'reject'].includes(name);
    const confirmed = await confirmAction({
        title: t(`merchandising.quotation.confirm.${name}_title`), message: t(`merchandising.quotation.confirm.${name}_text`),
        confirmLabel: t(`merchandising.steps.${name}`), reason: reason ? 'required' : 'none', danger: reason,
    });
    if (!confirmed) return;
    busy.value = `${quotation.id}-${name}`;
    try {
        await merchandising.quotationStep(quotation.id, name, { base_version: quotation.version, ...(reason ? { reason: confirmed.reason } : {}) });
        toast.success(t(`merchandising.quotation.done.${name}`));
        record.reload();
    } catch (error) {
        if (error.code === 'version_conflict') record.reload();
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

// Making the order: style, ship date, pieces per variant, PO number, TNA template.
const converting = ref(null);
const convert = reactive({ style_id: '', ship_on: '', po_number: '', tna_template_id: '', quantities: {} });
const convertErrors = ref({});
const convertOpId = ref(newOpId());
const styleOf = computed(() => (look.value?.styles ?? []).find((style) => style.id === (convert.style_id || inquiry.value?.style_id)) ?? inquiry.value?.style ?? null);

function openConvert(quotation) {
    const preset = (look.value?.tna_templates ?? []).find((template) => template.code === String(look.value?.default_tna_template ?? '').toUpperCase());
    Object.assign(convert, { style_id: inquiry.value.style_id ?? '', ship_on: inquiry.value.target_ship_on ?? '', po_number: '', tna_template_id: preset?.id ?? '', quantities: {} });
    convertErrors.value = {};
    converting.value = quotation;
}

async function saveConvert() {
    const lines = linesFrom(variantsFor(), convert.quantities);
    if (!lines.length) {
        convertErrors.value = { lines: [t('merchandising.grid.none')] };
        return;
    }
    busy.value = 'convert';
    convertErrors.value = {};
    try {
        const { data } = await merchandising.convert(converting.value.id, {
            style_id: convert.style_id || null, ship_on: convert.ship_on || null, po_number: convert.po_number.trim() || null,
            tna_template_id: convert.tna_template_id || null, op_id: convertOpId.value, lines,
        });
        toast.success(t('merchandising.quotation.done.convert'));
        router.push({ name: 'merchandising-order', params: { id: data.id } });
    } catch (error) {
        convertErrors.value = error.errors ?? {};
        if (!Object.keys(convertErrors.value).length) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

const variantsFor = () => variantsOf(styleOf.value);

// Print and export: the quotations, revision by revision.
const exported = computed(() => (inquiry.value ? {
    module: 'merchandising',
    page: 'merchandising.inquiry',
    subtitle: [inquiry.value.number, inquiry.value.buyer, inquiry.value.title].filter(Boolean).join(' · '),
    columns: [
        { key: 'revision', label: t('merchandising.fields.revision'), value: (row) => `${row.number} / ${row.revision}` },
        { key: 'unit_price_minor', label: t('merchandising.fields.unit_price'), value: (row) => money(row.unit_price_minor, row.currency_code) },
        { key: 'quantity', label: t('merchandising.fields.quantity') },
        { key: 'total_minor', label: t('merchandising.fields.total'), value: (row) => money(row.total_minor, row.currency_code) },
        { key: 'incoterm', label: t('merchandising.fields.incoterm') },
        { key: 'valid_until', label: t('merchandising.fields.valid_until'), type: 'date' },
        { key: 'status', label: t('merchandising.fields.status'), value: (row) => t(`merchandising.status.${row.status}`) },
    ],
    rows: quotations.value,
} : null));
</script>

<template>
    <PageFrame guide="merchandising.guide.inquiry" :guide-settings="{ name: 'module-settings', params: { module: 'merchandising' } }"
               :title="isNew ? t('merchandising.inquiries.new') : `${inquiry?.buyer ?? ''} · ${inquiry?.title ?? ''}`" :description="isNew ? t('merchandising.inquiry.text') : (inquiry?.number ?? '')"
               :resource="record" :skeleton-rows="6" width="xl" :export="showForm ? null : exported" :not-found="{ icon: Inbox, title: t('merchandising.inquiry.not_found') }">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'merchandising-inquiries' }" :icon="ArrowLeft" class="mb-3 print:hidden">{{ t('merchandising.inquiries.title') }}</AppButton>
        </template>
        <template v-if="inquiry" #eyebrow>
            <span class="mb-2 flex"><AppBadge :tone="statusTone(inquiry.status)" dot>{{ t(`merchandising.status.${inquiry.status}`) }}</AppBadge></span>
        </template>
        <template v-if="inquiry && !editing" #actions>
            <div class="flex flex-wrap gap-2 print:hidden">
                <AppButton v-if="inquiry.can.quote" variant="primary" :icon="FilePlus2" @click="openQuote('new')">{{ t('merchandising.inquiry.new_quotation') }}</AppButton>
                <AppButton v-if="inquiry.factory_order_id" variant="primary" :icon="Factory" :to="{ name: 'merchandising-order', params: { id: inquiry.factory_order_id } }">{{ t('merchandising.inquiry.open_order') }}</AppButton>
                <AppButton v-if="inquiry.can.edit" variant="secondary" :icon="Pencil" @click="startEdit">{{ t('merchandising.common.edit') }}</AppButton>
                <AppButton v-if="inquiry.can.lose" variant="ghost" :icon="CircleX" :loading="busy === 'lose'" @click="closeInquiry('lose')">{{ t('merchandising.steps.lose') }}</AppButton>
                <AppButton v-if="inquiry.can.cancel" variant="ghost" :icon="Ban" :loading="busy === 'cancel'" @click="closeInquiry('cancel')">{{ t('merchandising.steps.cancel') }}</AppButton>
            </div>
        </template>

        <p v-if="inquiry?.status === 'lost' && inquiry.lost_reason" class="mb-4 rounded-xl bg-bad-soft px-4 py-3 text-[13px] text-bad" role="status">{{ t('merchandising.inquiry.lost_because', { reason: inquiry.lost_reason }) }}</p>

        <form v-if="showForm" id="merchandising-inquiry" class="card mb-5 grid grid-cols-1 gap-4 p-5 sm:grid-cols-2" novalidate @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('merchandising.fields.buyer')" :error="firstError(errors, 'buyer_id')">
                <select :id="id" v-model="form.buyer_id" class="field-input" :disabled="!isNew">
                    <option value="" disabled>{{ t('merchandising.inquiry.choose_buyer') }}</option>
                    <option v-for="buyer in look?.buyers ?? []" :key="buyer.id" :value="buyer.id">{{ buyer.name }}</option>
                </select>
                <p v-if="look && !look.buyers.length" class="mt-1 text-[12.5px] text-muted">{{ t('merchandising.inquiry.no_buyers') }}</p>
            </AppField>
            <AppField v-slot="{ id }" :label="t('merchandising.fields.style')" :error="firstError(errors, 'style_id')" optional>
                <select :id="id" v-model="form.style_id" class="field-input" :disabled="!form.buyer_id">
                    <option value="">{{ t('merchandising.inquiry.no_style_yet') }}</option>
                    <option v-for="style in look?.styles ?? []" :key="style.id" :value="style.id">{{ style.code }} · {{ style.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('merchandising.fields.title')" :error="firstError(errors, 'title')" class="sm:col-span-2">
                <input :id="id" v-model="form.title" class="field-input" maxlength="150" :placeholder="t('merchandising.inquiry.title_hint')" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('merchandising.fields.quantity')" :error="firstError(errors, 'quantity')">
                <CountInput :id="id" v-model="form.quantity" :min="1" class="field-input tabular" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('merchandising.fields.season')" :error="firstError(errors, 'season')" optional>
                <input :id="id" v-model="form.season" class="field-input" maxlength="40" :placeholder="t('merchandising.inquiry.season_hint')" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('merchandising.fields.currency')" :error="firstError(errors, 'currency_code')">
                <input :id="id" v-model="form.currency_code" class="field-input font-mono uppercase" maxlength="3" dir="ltr" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('merchandising.fields.target_price')" :error="firstError(errors, 'target_price_minor')" optional>
                <MoneyInput :id="id" v-model="form.target_price_minor" :currency="form.currency_code || null" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('merchandising.fields.target_ship_on')" :error="firstError(errors, 'target_ship_on')" optional>
                <DateInput :id="id" v-model="form.target_ship_on" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('merchandising.fields.merchandiser')" :error="firstError(errors, 'merchandiser_id')" optional>
                <select :id="id" v-model="form.merchandiser_id" class="field-input">
                    <option value="">{{ t('merchandising.inquiry.me') }}</option>
                    <option v-for="person in look?.people ?? []" :key="person.id" :value="person.id">{{ person.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('merchandising.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="2000" />
            </AppField>
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <AppButton type="submit" variant="primary" :icon="Check" :loading="saving">{{ t('merchandising.common.save') }}</AppButton>
                <AppButton v-if="!isNew" variant="ghost" @click="editing = false">{{ t('merchandising.common.cancel') }}</AppButton>
            </div>
        </form>

        <template v-if="inquiry && !editing">
            <section class="card mb-5 grid grid-cols-2 gap-4 p-5 sm:grid-cols-4">
                <div><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.style') }}</p><p class="text-[14px] font-medium">{{ inquiry.style ? `${inquiry.style.code} · ${inquiry.style.name}` : '—' }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.quantity') }}</p><p class="tabular text-[14px] font-medium">{{ inquiry.quantity }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.target_price') }}</p><p class="text-[14px] font-medium">{{ inquiry.target_price_minor === null ? '—' : money(inquiry.target_price_minor, inquiry.currency_code) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.target_ship_on') }}</p><p class="text-[14px] font-medium">{{ day(inquiry.target_ship_on) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.received_on') }}</p><p class="text-[14px]">{{ day(inquiry.received_on) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.season') }}</p><p class="text-[14px]">{{ inquiry.season ?? '—' }}</p></div>
                <div class="col-span-2"><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.merchandiser') }}</p><p class="text-[14px]">{{ inquiry.merchandiser ?? '—' }}</p></div>
                <div v-if="inquiry.note" class="col-span-2 sm:col-span-4"><p class="text-[12.5px] text-muted">{{ t('merchandising.fields.note') }}</p><p class="whitespace-pre-line text-[14px]">{{ inquiry.note }}</p></div>
            </section>

            <section class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('merchandising.quotation.title') }}</h2>
                <p v-if="!quotations.length" class="px-5 py-4 text-[13px] text-muted">{{ t('merchandising.quotation.none') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="row in quotations" :key="row.id" class="px-5 py-4" :class="row.status === 'superseded' ? 'opacity-70' : ''">
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t('merchandising.quotation.revision', { n: row.revision }) }}</span>
                                <span class="block text-[12.5px] text-muted">
                                    {{ t('merchandising.quotation.price_line', { price: money(row.unit_price_minor, row.currency_code), count: row.quantity, total: money(row.total_minor, row.currency_code) }) }}
                                    · {{ row.incoterm }} · {{ t('merchandising.quotation.valid', { date: day(row.valid_until) }) }}<template v-if="row.payment_terms"> · {{ row.payment_terms }}</template>
                                </span>
                            </span>
                            <AppBadge :tone="statusTone(row.status)" dot>{{ t(`merchandising.status.${row.status}`) }}</AppBadge>
                        </div>
                        <p v-if="row.status === 'draft' && row.return_reason" class="mt-2 rounded-xl bg-warn-soft px-3 py-2 text-[12.5px] text-warn">{{ t('merchandising.quotation.given_back', { reason: row.return_reason }) }}</p>
                        <p v-if="row.status === 'rejected' && row.reject_reason" class="mt-2 rounded-xl bg-bad-soft px-3 py-2 text-[12.5px] text-bad">{{ t('merchandising.quotation.buyer_said', { reason: row.reject_reason }) }}</p>
                        <p v-if="row.status === 'submitted'" class="mt-2 text-[12.5px] text-muted">{{ t('merchandising.quotation.waiting') }}</p>
                        <div class="mt-3 flex flex-wrap gap-2 print:hidden">
                            <AppButton v-if="row.can.edit" size="sm" variant="secondary" :icon="Pencil" @click="openQuote('edit', row)">{{ t('merchandising.common.edit') }}</AppButton>
                            <AppButton v-if="row.can.submit" size="sm" variant="primary" :icon="Send" :loading="busy === `${row.id}-submit`" @click="quoteStep(row, 'submit')">{{ t('merchandising.steps.submit') }}</AppButton>
                            <AppButton v-if="row.can.approve" size="sm" variant="primary" :icon="Check" :loading="busy === `${row.id}-approve`" @click="quoteStep(row, 'approve')">{{ t('merchandising.steps.approve') }}</AppButton>
                            <AppButton v-if="row.can.return" size="sm" variant="ghost" :icon="Undo2" @click="quoteStep(row, 'return')">{{ t('merchandising.steps.return') }}</AppButton>
                            <AppButton v-if="row.can.send" size="sm" variant="primary" :icon="Send" :loading="busy === `${row.id}-send`" @click="quoteStep(row, 'send')">{{ t('merchandising.steps.send') }}</AppButton>
                            <AppButton v-if="row.can.accept" size="sm" variant="primary" :icon="ThumbsUp" :loading="busy === `${row.id}-accept`" @click="quoteStep(row, 'accept')">{{ t('merchandising.steps.accept') }}</AppButton>
                            <AppButton v-if="row.can.reject" size="sm" variant="ghost" :icon="ThumbsDown" @click="quoteStep(row, 'reject')">{{ t('merchandising.steps.reject') }}</AppButton>
                            <AppButton v-if="row.can.revise" size="sm" variant="secondary" :icon="FilePen" @click="openQuote('revise', row)">{{ t('merchandising.steps.revise') }}</AppButton>
                            <AppButton v-if="row.can.convert" size="sm" variant="primary" :icon="Factory" @click="openConvert(row)">{{ t('merchandising.steps.convert') }}</AppButton>
                        </div>
                    </li>
                </ul>
            </section>
        </template>

        <AppDialog :open="!!quoting" :title="quoting ? t(`merchandising.quotation.dialog_${quoting.mode}`) : ''" :description="t('merchandising.quotation.dialog_text')" :icon="FilePlus2" @close="quoting = null">
            <form id="merchandising-quote" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="saveQuote">
                <AppField v-slot="{ id }" :label="t('merchandising.fields.unit_price')" :error="firstError(quoteErrors, 'unit_price_minor')">
                    <MoneyInput :id="id" v-model="quote.unit_price_minor" :currency="quote.currency_code || null" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('merchandising.fields.quantity')" :error="firstError(quoteErrors, 'quantity')">
                    <CountInput :id="id" v-model="quote.quantity" :min="1" class="field-input tabular" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('merchandising.fields.currency')" :error="firstError(quoteErrors, 'currency_code')">
                    <input :id="id" v-model="quote.currency_code" class="field-input font-mono uppercase" maxlength="3" dir="ltr" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('merchandising.fields.incoterm')" :error="firstError(quoteErrors, 'incoterm')">
                    <select :id="id" v-model="quote.incoterm" class="field-input">
                        <option v-for="term in look?.incoterms ?? []" :key="term" :value="term">{{ term }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('merchandising.fields.payment_terms')" :error="firstError(quoteErrors, 'payment_terms')" optional>
                    <input :id="id" v-model="quote.payment_terms" class="field-input" maxlength="200" :placeholder="t('merchandising.quotation.payment_hint')" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('merchandising.fields.valid_until')" :error="firstError(quoteErrors, 'valid_until')" optional :hint="t('merchandising.quotation.valid_hint', { days: look?.quote_validity_days ?? 30 })">
                    <DateInput :id="id" v-model="quote.valid_until" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('merchandising.fields.note')" :error="firstError(quoteErrors, 'note')" optional class="sm:col-span-2">
                    <textarea :id="id" v-model="quote.note" class="field-input" rows="2" maxlength="2000" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="quoting = null">{{ t('merchandising.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="merchandising-quote" :loading="busy === 'quote'">{{ t('merchandising.common.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="!!converting" :title="t('merchandising.convert.title')" :description="t('merchandising.convert.text')" :icon="Factory" @close="converting = null">
            <form id="merchandising-convert" class="grid gap-4" novalidate @submit.prevent="saveConvert">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <AppField v-if="!inquiry?.style_id" v-slot="{ id }" :label="t('merchandising.fields.style')" :error="firstError(convertErrors, 'style_id')" class="sm:col-span-2">
                        <select :id="id" v-model="convert.style_id" class="field-input">
                            <option value="" disabled>{{ t('merchandising.convert.choose_style') }}</option>
                            <option v-for="style in look?.styles ?? []" :key="style.id" :value="style.id">{{ style.code }} · {{ style.name }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('merchandising.fields.ship_on')" :error="firstError(convertErrors, 'ship_on')">
                        <DateInput :id="id" v-model="convert.ship_on" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('merchandising.fields.po_number')" :error="firstError(convertErrors, 'po_number')" optional>
                        <input :id="id" v-model="convert.po_number" class="field-input" maxlength="60" dir="auto" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('merchandising.fields.tna_template')" :error="firstError(convertErrors, 'tna_template_id')" optional class="sm:col-span-2">
                        <select :id="id" v-model="convert.tna_template_id" class="field-input">
                            <option value="">{{ t('merchandising.convert.no_tna') }}</option>
                            <option v-for="template in look?.tna_templates ?? []" :key="template.id" :value="template.id">{{ template.name }}</option>
                        </select>
                    </AppField>
                </div>
                <VariantGrid v-model="convert.quantities" :style="styleOf" :error="firstError(convertErrors, 'lines')" />
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="converting = null">{{ t('merchandising.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="merchandising-convert" :icon="Factory" :loading="busy === 'convert'">{{ t('merchandising.steps.convert') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
