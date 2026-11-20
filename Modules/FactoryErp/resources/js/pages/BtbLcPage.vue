<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, BadgeCheck, Ban, Banknote, Lock, Save, SearchX } from 'lucide-vue-next';
import { DateInput, MoneyInput, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { stagePercent } from '../lib';
import AmendmentPanel from '../components/AmendmentPanel.vue';
import BtbForm from '../components/BtbForm.vue';

/**
 * One back-to-back L/C: its use of the buyer's L/C limit, its terms (amount,
 * expiry and usance by amendment where the company asks for approval), the
 * purchase orders it pays for, and its steps: the bank accepts the
 * supplier's documents (payment date = acceptance + usance), pays, closed;
 * or cancelled while never accepted.
 */
const api = factoryApi(currentOrganization().id);
const route = useRoute();
const view = useResource(() => api.btbLc(route.params.id));
const btb = computed(() => view.data.value?.data ?? null);
const meta = computed(() => view.data.value?.meta ?? {});
const can = computed(() => meta.value.can ?? {});
const editable = computed(() => can.value.commercial && ['open', 'accepted'].includes(btb.value?.status));
const money = (minor) => formatMoney({ amount: minor, currency: btb.value?.currency });
const day = (date) => (date ? formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' }) : '—');
const tones = { open: 'info', accepted: 'warn', paid: 'ok', closed: 'neutral', cancelled: 'neutral' };

const options = ref({ purposes: [], procurement_on: false });
api.btbOptions().then((result) => { options.value = result.data; }).catch(() => {});
const form = ref(null);
watch(btb, (value) => {
    if (!value) return;
    form.value = { ...value, note: value.note ?? '', purchase_orders: (value.purchase_orders ?? []).map((row) => ({ ...row })) };
}, { immediate: true });
const errors = ref({});
const busy = ref(false);
async function run(call, done) {
    busy.value = true;
    errors.value = {};
    try {
        await call();
        toast.success(done);
        view.reload();
        return true;
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('factory_erp.conflict'));
            view.reload();
            return false;
        }
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
        return false;
    } finally {
        busy.value = false;
    }
}
function save() {
    const value = form.value;
    const body = { number: value.number.trim(), bank: value.bank.trim(), purpose: value.purpose, note: value.note.trim() || null, purchase_orders: value.purchase_orders, base_version: btb.value.version };
    if (!meta.value.amend_needs_approval) Object.assign(body, { amount_minor: value.amount_minor, usance_days: Number(value.usance_days) || 0, expires_on: value.expires_on });
    run(() => api.updateBtbLc(btb.value.id, body), t('factory_erp.btb.saved'));
}

// Steps.
const stepping = ref(null); // accept | pay
const step = ref({ on: '', minor: null });
function open(kind) {
    errors.value = {};
    step.value = { on: '', minor: kind === 'accept' ? btb.value.amount_minor : btb.value.accepted_minor };
    stepping.value = kind;
}
async function finish() {
    const kind = stepping.value;
    const body = kind === 'accept' ? { accepted_on: step.value.on, accepted_minor: step.value.minor } : { paid_on: step.value.on, paid_minor: step.value.minor };
    if (await run(() => api.btbStep(btb.value.id, kind, { ...body, base_version: btb.value.version }), t(`factory_erp.btb.done_${kind}`))) stepping.value = null;
}
async function close() {
    const yes = await confirmAction({ title: t('factory_erp.btb.close_title', { number: btb.value.number }), message: t('factory_erp.btb.close_text'), confirmLabel: t('factory_erp.btb.close') });
    if (yes) run(() => api.btbStep(btb.value.id, 'close', { base_version: btb.value.version }), t('factory_erp.btb.done_close'));
}
async function cancel() {
    const yes = await confirmAction({ title: t('factory_erp.btb.cancel_title', { number: btb.value.number }), message: t('factory_erp.btb.cancel_text'), confirmLabel: t('factory_erp.btb.cancel'), danger: true });
    if (yes) run(() => api.btbStep(btb.value.id, 'cancel', { base_version: btb.value.version }), t('factory_erp.btb.done_cancel'));
}
const position = computed(() => meta.value.position);
</script>

<template>
    <PageFrame guide="factory_erp.guide.btb_lc" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="btb ? btb.number : ''" :description="btb ? `${meta.supplier?.name ?? ''} · ${btb.bank}` : ''" :resource="view" :not-found="{ icon: SearchX, title: t('factory_erp.btb.not_found') }" :skeleton-rows="8" width="full">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'fac-btb-lcs' }" :icon="ArrowLeft" class="mb-3">{{ t('factory_erp.btb.title') }}</AppButton>
        </template>
        <template #eyebrow>
            <AppBadge class="mb-2" :tone="tones[btb.status]" dot>{{ t(`factory_erp.btb.statuses.${btb.status}`) }}</AppBadge>
        </template>
        <template v-if="can.commercial && btb && ['open', 'accepted', 'paid'].includes(btb.status)" #actions>
            <AppButton v-if="btb.status === 'open'" :icon="Ban" @click="cancel">{{ t('factory_erp.btb.cancel') }}</AppButton>
            <AppButton v-if="btb.status === 'open'" :icon="BadgeCheck" @click="open('accept')">{{ t('factory_erp.btb.accept') }}</AppButton>
            <AppButton v-if="btb.status === 'accepted'" :icon="Banknote" @click="open('pay')">{{ t('factory_erp.btb.pay') }}</AppButton>
            <AppButton v-if="btb.status === 'paid'" :icon="Lock" @click="close">{{ t('factory_erp.btb.close') }}</AppButton>
            <AppButton v-if="editable" variant="primary" :icon="Save" :loading="busy" @click="save">{{ t('factory_erp.save') }}</AppButton>
        </template>
        <template v-if="btb">
            <section class="card mb-5 grid gap-4 p-5 sm:grid-cols-3">
                <div>
                    <p class="text-[12px] text-muted">{{ t('factory_erp.btb.master') }}</p>
                    <RouterLink v-if="meta.lc" :to="{ name: 'fac-lc', params: { id: meta.lc.id } }" class="font-mono text-[15px] font-semibold text-brand hover:underline" dir="ltr">{{ meta.lc.number }}</RouterLink>
                </div>
                <div>
                    <p class="text-[12px] text-muted">{{ btb.status === 'open' ? t('factory_erp.btb.expires_on') : t('factory_erp.btb.maturity_on') }}</p>
                    <p class="text-[15px] font-semibold text-fg">{{ day(btb.status === 'open' ? btb.expires_on : btb.maturity_on) }}</p>
                    <p v-if="btb.accepted_minor !== null" class="text-[12px] text-muted">{{ t('factory_erp.btb.accepted_value', { value: money(btb.accepted_minor), date: day(btb.accepted_on) }) }}</p>
                    <p v-if="btb.paid_minor !== null" class="text-[12px] text-muted">{{ t('factory_erp.btb.paid_value', { value: money(btb.paid_minor), date: day(btb.paid_on) }) }}</p>
                </div>
                <div v-if="position">
                    <p class="text-[12px] text-muted">{{ t('factory_erp.btb.limit_used', { percent: formatNumber(position.percent) }) }}</p>
                    <p class="tabular text-[15px] font-semibold text-fg">{{ money(position.used_minor) }} <span class="text-[12.5px] font-medium text-muted">/ {{ money(position.limit_minor) }}</span></p>
                    <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-subtle" role="progressbar" :aria-valuenow="stagePercent(position.used_minor, position.limit_minor)" aria-valuemin="0" aria-valuemax="100" :aria-label="t('factory_erp.btb.limit_used', { percent: formatNumber(position.percent) })">
                        <div class="h-full rounded-full" :class="position.left_minor < 0 ? 'bg-bad' : 'bg-brand'" :style="{ inlineSize: `${stagePercent(position.used_minor, position.limit_minor)}%` }" />
                    </div>
                </div>
            </section>

            <section v-if="form" class="card mb-5 p-5">
                <BtbForm v-model="form" :options="options" :terms-locked="meta.amend_needs_approval" :disabled="!editable" :errors="errors" />
            </section>

            <AmendmentPanel kind="btb" :lc="btb" :amendments="meta.amendments ?? []" :people="meta.people ?? {}" :can-ask="editable" :can-approve="can.approve" :needs-approval="meta.amend_needs_approval" @changed="view.reload()" />
        </template>

        <AppDialog :open="stepping !== null" :icon="stepping === 'pay' ? Banknote : BadgeCheck" :title="stepping ? t(`factory_erp.btb.${stepping}_title`) : ''" :description="stepping ? t(`factory_erp.btb.${stepping}_text`, { days: formatNumber(btb?.usance_days ?? 0) }) : ''" @close="stepping = null">
            <div class="grid gap-3 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t(stepping === 'pay' ? 'factory_erp.btb.paid_on' : 'factory_erp.btb.accepted_on')" :error="errors.accepted_on?.[0] ?? errors.paid_on?.[0] ?? null">
                    <DateInput :id="id" v-model="step.on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t(stepping === 'pay' ? 'factory_erp.btb.paid_amount' : 'factory_erp.btb.accepted_amount')" :error="errors.accepted_minor?.[0] ?? errors.paid_minor?.[0] ?? null">
                    <MoneyInput :id="id" v-model="step.minor" :currency="btb?.currency" />
                </AppField>
            </div>
            <template #footer>
                <AppButton variant="ghost" @click="stepping = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!step.on || !(step.minor > 0)" @click="finish">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
