<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Ban, Check, ClipboardList, Lock, Scale, Send, X } from 'lucide-vue-next';
import { AppBadge, AppButton, AppField, DateInput, PageFrame, confirmAction, newOpId, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatMoney } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { procurementApi } from '../api';
import LinesEditor from '../components/LinesEditor.vue';
import { day, decimalsOf, formatQuantity, milliToText, statusTone, toMilli, unitNameOf } from '../lib';

/**
 * One requisition. A draft (or one sent back) is a form: needed by, what for,
 * and lines. Once saved, the steps this reader may take show (the server
 * checks each again): send for approval, approve or send back (someone
 * else), cancel, close, and ask suppliers for quotes.
 */
const procurement = procurementApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const isNew = computed(() => route.name === 'procurement-requisition-new');
const record = useResource(() => (isNew.value ? Promise.resolve({ data: null }) : procurement.get('requisitions', route.params.id)));
const requisition = computed(() => record.data.value?.data ?? null);
const editable = computed(() => isNew.value || requisition.value?.can?.edit);
const lookups = useResource(() => procurement.lookups());
const look = computed(() => lookups.data.value?.data ?? null);

const form = reactive({ needed_by: '', purpose: '', lines: [{ item_id: '', quantity: '', unit_price_minor: null, note: '' }] });
const errors = ref({});
const saving = ref(false);
const busy = ref(null);
const opId = newOpId();

watch(requisition, (value) => {
    if (value?.can?.edit) {
        Object.assign(form, {
            needed_by: value.needed_by ?? '', purpose: value.purpose ?? '',
            lines: value.lines.map((line) => ({ item_id: line.item_id, quantity: milliToText(line.quantity_milli), unit_price_minor: line.est_unit_cost_minor, note: line.note ?? '' })),
        });
    }
}, { immediate: true });

async function save() {
    const lines = [];
    const bad = {};
    form.lines.forEach((line, index) => {
        if (!line.item_id && !String(line.quantity).trim()) return;
        if (!line.item_id) {
            bad[`lines.${index}`] = [t('procurement.lines.errors.item')];
            return;
        }
        const quantity = toMilli(line.quantity, decimalsOf(look.value, line.item_id));
        if (quantity === null) {
            bad[`lines.${index}`] = [t('procurement.lines.errors.quantity', { decimals: decimalsOf(look.value, line.item_id) })];
            return;
        }
        lines.push({ item_id: line.item_id, quantity_milli: quantity, est_unit_cost_minor: line.unit_price_minor ?? null, note: line.note || null });
    });
    if (!lines.length) bad.lines = [t('procurement.lines.errors.none')];
    if (Object.keys(bad).length) {
        errors.value = bad;
        return;
    }
    const body = { needed_by: form.needed_by || null, purpose: form.purpose.trim() || null, lines };
    saving.value = true;
    errors.value = {};
    try {
        if (isNew.value) {
            const { data } = await procurement.create('requisitions', { ...body, op_id: opId });
            toast.success(t('procurement.common.saved'));
            router.replace({ name: 'procurement-requisition', params: { id: data.id } });
        } else {
            await procurement.update('requisitions', requisition.value.id, { ...body, base_version: requisition.value.version });
            toast.success(t('procurement.common.saved'));
            record.reload();
        }
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}

async function step(name) {
    const confirmed = await confirmAction({
        title: t(`procurement.requisition.confirm.${name}_title`),
        message: t(`procurement.requisition.confirm.${name}_text`),
        confirmLabel: t(`procurement.steps.${name}`),
        reason: name === 'reject' ? 'required' : 'none',
        danger: ['reject', 'cancel'].includes(name),
    });
    if (!confirmed) return;
    busy.value = name;
    try {
        await procurement.step('requisitions', requisition.value.id, name, { base_version: requisition.value.version, ...(name === 'reject' ? { reason: confirmed.reason } : {}) });
        toast.success(t(`procurement.requisition.done.${name}`));
        record.reload();
    } catch (error) {
        if (error.code === 'version_conflict') record.reload();
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

const money = (amount) => formatMoney({ amount, currency: look.value?.currency });
</script>

<template>
    <PageFrame guide="procurement.guide.requisition" :guide-settings="{ name: 'module-settings', params: { module: 'procurement' } }"
               :title="isNew ? t('procurement.requisitions.new') : `${t('procurement.requisition.title')} ${requisition?.number ?? ''}`" :description="t('procurement.requisition.text')" :resource="record" :skeleton-rows="6" width="xl"
               :not-found="{ icon: ClipboardList, title: t('procurement.requisition.not_found') }">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'procurement-requisitions' }" :icon="ArrowLeft" class="mb-3">{{ t('procurement.requisitions.title') }}</AppButton>
        </template>
        <template v-if="requisition" #eyebrow>
            <span class="mb-2 flex"><AppBadge :tone="statusTone(requisition.status)" dot>{{ t(`procurement.status.${requisition.status}`) }}</AppBadge></span>
        </template>
        <template v-if="requisition" #actions>
            <div class="flex flex-wrap gap-2">
                <AppButton v-if="requisition.can.submit" variant="primary" :icon="Send" :loading="busy === 'submit'" @click="step('submit')">{{ t('procurement.steps.submit') }}</AppButton>
                <AppButton v-if="requisition.can.approve" variant="primary" :icon="Check" :loading="busy === 'approve'" @click="step('approve')">{{ t('procurement.steps.approve') }}</AppButton>
                <AppButton v-if="requisition.can.reject" variant="ghost" :icon="X" @click="step('reject')">{{ t('procurement.steps.reject') }}</AppButton>
                <AppButton v-if="requisition.can.quote" variant="secondary" :icon="Scale" :to="{ name: 'procurement-rfq-new', query: { requisition: requisition.id } }">{{ t('procurement.requisition.ask_quotes') }}</AppButton>
                <AppButton v-if="requisition.can.close" variant="ghost" :icon="Lock" @click="step('close')">{{ t('procurement.steps.close') }}</AppButton>
                <AppButton v-if="requisition.can.cancel" variant="ghost" :icon="Ban" @click="step('cancel')">{{ t('procurement.steps.cancel') }}</AppButton>
            </div>
        </template>

        <p v-if="requisition?.reject_reason && requisition.status === 'rejected'" class="mb-4 rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn" role="status">{{ t('procurement.common.sent_back', { reason: requisition.reject_reason }) }}</p>
        <p v-if="requisition?.status === 'submitted'" class="mb-4 rounded-xl bg-subtle px-4 py-3 text-[13px] text-muted" role="status">{{ t('procurement.requisition.waiting') }}</p>

        <form v-if="editable" id="procurement-requisition" novalidate @submit.prevent="save">
            <section class="card mb-5 grid grid-cols-1 gap-4 p-5 sm:grid-cols-3">
                <AppField v-slot="{ id }" :label="t('procurement.fields.needed_by')" :error="errors.needed_by?.[0]" optional>
                    <DateInput :id="id" v-model="form.needed_by" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('procurement.fields.purpose')" :error="errors.purpose?.[0]" optional class="sm:col-span-2">
                    <input :id="id" v-model="form.purpose" class="field-input" maxlength="300" :placeholder="t('procurement.requisition.purpose_hint')" />
                </AppField>
            </section>
            <LinesEditor :lines="form.lines" :lookups="look" price="estimate" :currency="look?.currency" :errors="errors">
                <template #footer>
                    <AppButton type="submit" form="procurement-requisition" variant="primary" :icon="Send" :loading="saving">{{ isNew ? t('procurement.common.save_draft') : t('procurement.common.save') }}</AppButton>
                </template>
            </LinesEditor>
        </form>

        <template v-else-if="requisition">
            <section class="card mb-5 grid grid-cols-2 gap-4 p-5 sm:grid-cols-4">
                <div><p class="text-[12.5px] text-muted">{{ t('procurement.fields.needed_by') }}</p><p class="text-[14px] font-medium">{{ day(requisition.needed_by) }}</p></div>
                <div class="col-span-2"><p class="text-[12.5px] text-muted">{{ t('procurement.fields.purpose') }}</p><p class="text-[14px]">{{ requisition.purpose ?? '—' }}</p></div>
                <div v-if="requisition.source"><p class="text-[12.5px] text-muted">{{ t('procurement.requisition.raised_by') }}</p><p class="text-[14px]">{{ requisition.source.module }}</p></div>
            </section>
            <section class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('procurement.lines.title') }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="line in requisition.lines" :key="line.id" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-[13.5px]">
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ line.item ?? '—' }} <span class="font-mono text-[11.5px] text-muted" dir="ltr">{{ line.sku }}</span></span>
                            <span v-if="line.est_unit_cost_minor !== null" class="block text-[12px] text-muted">{{ t('procurement.lines.estimate') }}: {{ money(line.est_unit_cost_minor) }}</span>
                        </span>
                        <span class="tabular">{{ formatQuantity(line.quantity_milli) }} {{ unitNameOf(look, line.item_id) }}</span>
                        <span class="tabular w-36 text-end text-[12.5px] text-muted">{{ t('procurement.requisition.ordered', { quantity: formatQuantity(line.ordered_milli) }) }}</span>
                    </li>
                </ul>
            </section>
        </template>
    </PageFrame>
</template>
