<script setup>
import { computed, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Ban, Hammer, Pencil, Repeat, Send, Shirt, ThumbsDown, ThumbsUp } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, CountInput, DateInput, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { productDevApi } from '../api';
import { day, firstError, statusTone } from '../lib';

/**
 * One sample round: what was asked (style, kind, variant, pieces, tech pack,
 * due date, who makes it) and its steps for this reader (the server checks
 * each again): start, send (date, courier), the buyer's yes or no with
 * their comment, cancel, the next round after a no. Below, every round of
 * the same number, newest first.
 */
const dev = productDevApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const record = useResource(() => dev.sample(route.params.id));
const sample = computed(() => record.data.value?.data ?? null);
const lookups = useResource(() => dev.lookups());
const look = computed(() => lookups.data.value?.data ?? null);
const busy = ref(null);

async function start() {
    busy.value = 'start';
    try {
        await dev.sampleStep(sample.value.id, 'start', { base_version: sample.value.version });
        toast.success(t('product_dev.sample.done.start'));
        record.reload();
    } catch (error) {
        if (error.code === 'version_conflict') record.reload();
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

async function cancel() {
    const confirmed = await confirmAction({
        title: t('product_dev.sample.confirm.cancel_title'), message: t('product_dev.sample.confirm.cancel_text'),
        confirmLabel: t('product_dev.steps.cancel'), reason: 'required', danger: true,
    });
    if (!confirmed) return;
    busy.value = 'cancel';
    try {
        await dev.sampleStep(sample.value.id, 'cancel', { base_version: sample.value.version, reason: confirmed.reason });
        toast.success(t('product_dev.sample.done.cancel'));
        record.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

// One dialog for the steps that take details, and for changing an open sample.
const step = ref(null);
const form = reactive({ sent_on: '', courier_ref: '', comment: '', decided_on: '', due_on: '', quantity: null, owner_id: '', note: '' });
const errors = ref({});

function openStep(name) {
    const value = sample.value;
    Object.assign(form, {
        sent_on: '', courier_ref: value.courier_ref ?? '', comment: '', decided_on: '',
        due_on: name === 'edit' ? value.due_on : '', quantity: value.quantity, owner_id: value.owner_id ?? '', note: name === 'edit' ? (value.note ?? '') : '',
    });
    errors.value = {};
    step.value = name;
}

function bodyFor(name) {
    const text = (value) => value.trim() || null;
    return {
        edit: { quantity: form.quantity, due_on: form.due_on, owner_id: form.owner_id || null, courier_ref: text(form.courier_ref), note: text(form.note) },
        send: { ...(form.sent_on ? { sent_on: form.sent_on } : {}), courier_ref: text(form.courier_ref) },
        approve: { comment: text(form.comment), ...(form.decided_on ? { decided_on: form.decided_on } : {}) },
        reject: { comment: text(form.comment), ...(form.decided_on ? { decided_on: form.decided_on } : {}) },
        'next-round': { quantity: form.quantity, ...(form.due_on ? { due_on: form.due_on } : {}), note: text(form.note) },
    }[name];
}

async function saveStep() {
    const name = step.value;
    busy.value = name;
    errors.value = {};
    try {
        const body = { ...bodyFor(name), base_version: sample.value.version };
        const { data } = name === 'edit' ? await dev.updateSample(sample.value.id, body) : await dev.sampleStep(sample.value.id, name, body);
        toast.success(t(`product_dev.sample.done.${name}`));
        step.value = null;
        if (name === 'next-round') router.push({ name: 'product-dev-sample', params: { id: data.id } });
        else record.reload();
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
        if (error.code === 'version_conflict') record.reload();
    } finally {
        busy.value = null;
    }
}

const fields = computed(() => ({
    edit: ['quantity', 'due_on', 'owner_id', 'courier_ref', 'note'],
    send: ['sent_on', 'courier_ref'],
    approve: ['comment', 'decided_on'],
    reject: ['comment', 'decided_on'],
    'next-round': ['quantity', 'due_on', 'note'],
}[step.value] ?? []));
const show = (field) => fields.value.includes(field);
</script>

<template>
    <PageFrame guide="product_dev.guide.sample" :guide-settings="{ name: 'module-settings', params: { module: 'product_dev' } }"
               :title="sample ? `${sample.style_code ?? ''} · ${sample.sample_type ?? ''}` : ''" :description="sample ? `${sample.number} · ${t('product_dev.samples.round', { n: sample.round })}` : ''"
               :resource="record" width="lg" :not-found="{ icon: Shirt, title: t('product_dev.sample.not_found') }">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'product-dev-samples' }" :icon="ArrowLeft" class="mb-3 print:hidden">{{ t('product_dev.samples.title') }}</AppButton>
        </template>
        <template v-if="sample" #eyebrow>
            <span class="mb-2 flex gap-2">
                <AppBadge :tone="statusTone(sample.status)" dot>{{ t(`product_dev.status.${sample.status}`) }}</AppBadge>
                <AppBadge v-if="sample.state === 'late' || sample.state === 'due'" :tone="statusTone(sample.state)">{{ t(`product_dev.state.${sample.state}`) }}</AppBadge>
            </span>
        </template>
        <template v-if="sample" #actions>
            <div class="flex flex-wrap gap-2 print:hidden">
                <AppButton v-if="sample.can.start" variant="primary" :icon="Hammer" :loading="busy === 'start'" @click="start">{{ t('product_dev.steps.start') }}</AppButton>
                <AppButton v-if="sample.can.send" variant="primary" :icon="Send" @click="openStep('send')">{{ t('product_dev.steps.send') }}</AppButton>
                <AppButton v-if="sample.can.decide" variant="primary" :icon="ThumbsUp" @click="openStep('approve')">{{ t('product_dev.steps.approve') }}</AppButton>
                <AppButton v-if="sample.can.decide" variant="ghost" :icon="ThumbsDown" @click="openStep('reject')">{{ t('product_dev.steps.reject') }}</AppButton>
                <AppButton v-if="sample.can.next_round" variant="primary" :icon="Repeat" @click="openStep('next-round')">{{ t('product_dev.steps.next_round') }}</AppButton>
                <AppButton v-if="sample.can.edit" variant="secondary" :icon="Pencil" @click="openStep('edit')">{{ t('product_dev.common.edit') }}</AppButton>
                <AppButton v-if="sample.can.cancel" variant="ghost" :icon="Ban" :loading="busy === 'cancel'" @click="cancel">{{ t('product_dev.steps.cancel') }}</AppButton>
            </div>
        </template>

        <template v-if="sample">
            <p v-if="sample.status === 'rejected' && sample.buyer_comment" class="mb-4 rounded-xl bg-bad-soft px-4 py-3 text-[13px] text-bad" role="status">{{ t('product_dev.sample.buyer_said', { comment: sample.buyer_comment }) }}</p>
            <p v-if="sample.status === 'approved' && sample.buyer_comment" class="mb-4 rounded-xl bg-ok-soft px-4 py-3 text-[13px] text-ok" role="status">{{ t('product_dev.sample.buyer_said', { comment: sample.buyer_comment }) }}</p>
            <p v-if="sample.status === 'cancelled' && sample.cancel_reason" class="mb-4 rounded-xl bg-subtle px-4 py-3 text-[13px] text-muted" role="status">{{ t('product_dev.sample.cancelled_because', { reason: sample.cancel_reason }) }}</p>

            <section class="card mb-5 grid grid-cols-2 gap-4 p-5 sm:grid-cols-4">
                <div class="col-span-2"><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.style') }}</p>
                    <RouterLink :to="{ name: 'product-dev-style', params: { id: sample.style_id } }" class="text-[14px] font-medium text-brand-text hover:underline">{{ sample.style_code }} · {{ sample.style_name }}</RouterLink>
                </div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.buyer') }}</p><p class="text-[14px]">{{ sample.buyer ?? '—' }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.variant') }}</p><p class="text-[14px]">{{ sample.variant || t('product_dev.samples.any_value') }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.quantity') }}</p><p class="tabular text-[14px] font-medium">{{ sample.quantity }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.requested_on') }}</p><p class="text-[14px]">{{ day(sample.requested_on) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.due_on') }}</p><p class="text-[14px] font-medium" :class="sample.state === 'late' ? 'text-bad' : ''">{{ day(sample.due_on) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.owner') }}</p><p class="text-[14px]">{{ sample.owner ?? '—' }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.sent_on') }}</p><p class="text-[14px]">{{ day(sample.sent_on) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.courier_ref') }}</p><p class="text-[14px]" dir="auto">{{ sample.courier_ref ?? '—' }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.decided_on') }}</p><p class="text-[14px]">{{ day(sample.decided_on) }}</p></div>
                <div><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.tech_pack') }}</p><p class="text-[14px]">{{ sample.tech_pack_id ? t('product_dev.sample.has_tech_pack') : '—' }}</p></div>
                <div v-if="sample.note" class="col-span-2 sm:col-span-4"><p class="text-[12.5px] text-muted">{{ t('product_dev.fields.note') }}</p><p class="whitespace-pre-line text-[14px]">{{ sample.note }}</p></div>
            </section>

            <section v-if="sample.rounds?.length > 1" class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('product_dev.sample.rounds') }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="row in sample.rounds" :key="row.id">
                        <RouterLink :to="{ name: 'product-dev-sample', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 hover:bg-surface-2" :class="row.id === sample.id ? 'bg-surface-2' : ''">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium">{{ t('product_dev.samples.round', { n: row.round }) }}</span>
                                <span class="block text-[12.5px] text-muted">{{ t('product_dev.samples.due', { date: day(row.due_on) }) }}<template v-if="row.buyer_comment"> · {{ row.buyer_comment }}</template></span>
                            </span>
                            <AppBadge :tone="statusTone(row.status)" dot>{{ t(`product_dev.status.${row.status}`) }}</AppBadge>
                        </RouterLink>
                    </li>
                </ul>
            </section>
        </template>

        <AppDialog :open="!!step" :title="step ? t(`product_dev.sample.dialog.${step}`) : ''" :description="step ? t(`product_dev.sample.dialog.${step}_text`) : ''" :icon="Shirt" @close="step = null">
            <form id="product-dev-sample-step" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="saveStep">
                <AppField v-if="show('quantity')" v-slot="{ id }" :label="t('product_dev.fields.quantity')" :error="firstError(errors, 'quantity')">
                    <CountInput :id="id" v-model="form.quantity" :min="1" class="field-input tabular" />
                </AppField>
                <AppField v-if="show('due_on')" v-slot="{ id }" :label="t('product_dev.fields.due_on')" :error="firstError(errors, 'due_on')" :optional="step !== 'edit'">
                    <DateInput :id="id" v-model="form.due_on" />
                </AppField>
                <AppField v-if="show('sent_on')" v-slot="{ id }" :label="t('product_dev.fields.sent_on')" :error="firstError(errors, 'sent_on')" optional :hint="t('product_dev.sample.today_hint')">
                    <DateInput :id="id" v-model="form.sent_on" />
                </AppField>
                <AppField v-if="show('courier_ref')" v-slot="{ id }" :label="t('product_dev.fields.courier_ref')" :error="firstError(errors, 'courier_ref')" optional>
                    <input :id="id" v-model="form.courier_ref" class="field-input" maxlength="100" dir="auto" :placeholder="t('product_dev.sample.courier_hint')" />
                </AppField>
                <AppField v-if="show('decided_on')" v-slot="{ id }" :label="t('product_dev.fields.decided_on')" :error="firstError(errors, 'decided_on')" optional :hint="t('product_dev.sample.today_hint')">
                    <DateInput :id="id" v-model="form.decided_on" />
                </AppField>
                <AppField v-if="show('owner_id')" v-slot="{ id }" :label="t('product_dev.fields.owner')" :error="firstError(errors, 'owner_id')" optional>
                    <select :id="id" v-model="form.owner_id" class="field-input">
                        <option value="">—</option>
                        <option v-for="person in look?.people ?? []" :key="person.id" :value="person.id">{{ person.name }}</option>
                    </select>
                </AppField>
                <AppField v-if="show('comment')" v-slot="{ id }" :label="t('product_dev.fields.buyer_comment')" :error="firstError(errors, 'comment')" :optional="step !== 'reject'" class="sm:col-span-2">
                    <textarea :id="id" v-model="form.comment" class="field-input" rows="3" maxlength="2000" :placeholder="t('product_dev.sample.comment_hint')" />
                </AppField>
                <AppField v-if="show('note')" v-slot="{ id }" :label="t('product_dev.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                    <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="2000" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="step = null">{{ t('product_dev.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="product-dev-sample-step" :loading="busy === step">{{ step ? t(`product_dev.sample.dialog.${step}_save`) : '' }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
