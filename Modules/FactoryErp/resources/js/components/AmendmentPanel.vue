<script setup>
import { computed, ref } from 'vue';
import { Check, FilePenLine, Undo2, X } from 'lucide-vue-next';
import { DateInput, MoneyInput } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { currentOrganization, session } from '@/lib/session';

/**
 * Amendments of a master or BTB L/C: each with what it changes (old → new),
 * who asked and who decided; asking for one (only the terms that change);
 * approving or rejecting by another person (maker-checker), or taking one
 * back. Where the company asks for no approval it is applied at once.
 */
const props = defineProps({
    kind: { type: String, required: true }, // master | btb
    lc: { type: Object, required: true }, // the L/C with its current terms
    amendments: { type: Array, default: () => [] },
    people: { type: Object, default: () => ({}) },
    canAsk: { type: Boolean, default: false },
    canApprove: { type: Boolean, default: false },
    needsApproval: { type: Boolean, default: true },
});
const emit = defineEmits(['changed']);
const api = factoryApi(currentOrganization().id);

const FIELDS = {
    master: [
        { key: 'amount_minor', type: 'money' }, { key: 'tolerance_bp', type: 'percent' }, { key: 'latest_ship_on', type: 'date' }, { key: 'expires_on', type: 'date' },
        { key: 'partial_allowed', type: 'bool' }, { key: 'transshipment_allowed', type: 'bool' }, { key: 'port_loading', type: 'text' }, { key: 'port_discharge', type: 'text' },
        { key: 'payment_days', type: 'days' },
    ],
    btb: [{ key: 'amount_minor', type: 'money' }, { key: 'expires_on', type: 'date' }, { key: 'usance_days', type: 'days' }],
};
const fields = computed(() => FIELDS[props.kind]);
const typeOf = (key) => fields.value.find((field) => field.key === key)?.type ?? 'text';
const me = computed(() => session.me?.user?.id ?? null);
const pending = computed(() => props.amendments.some((item) => item.status === 'pending'));
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });
const when = (iso) => (iso ? formatDate(iso, { dateStyle: 'medium', timeStyle: 'short' }) : '');
function shown(key, value) {
    if (value === null || value === undefined || value === '') return '—';
    switch (typeOf(key)) {
        case 'money': return formatMoney({ amount: value, currency: props.lc.currency });
        case 'percent': return `${formatNumber(value / 100, { maximumFractionDigits: 2 })}%`;
        case 'date': return day(value);
        case 'bool': return value ? t('factory_erp.amendments.yes') : t('factory_erp.amendments.no');
        case 'days': return t('factory_erp.amendments.days', { count: formatNumber(value) });
        default: return value;
    }
}
const tones = { pending: 'warn', approved: 'ok', rejected: 'bad', cancelled: 'neutral' };

// Asking: the form starts from the current terms; only the ones that differ are sent.
const asking = ref(false);
const form = ref({});
const reason = ref('');
const acceptOver = ref(false);
const overLimit = ref(false);
const errors = ref({});
const busy = ref(false);
function start() {
    form.value = Object.fromEntries(fields.value.map(({ key, type }) => [key, type === 'percent' ? String((props.lc[key] ?? 0) / 100) : props.lc[key] ?? (type === 'text' ? '' : null)]));
    reason.value = '';
    acceptOver.value = false;
    overLimit.value = false;
    errors.value = {};
    asking.value = true;
}
const changes = computed(() => {
    const out = {};
    for (const { key, type } of fields.value) {
        let value = form.value[key];
        if (type === 'percent') value = Math.round(Number(String(value ?? '').replace(',', '.')) * 100);
        if (type === 'days') value = value === '' || value === null ? null : Number(value);
        if (type === 'text') value = String(value ?? '').trim() || null;
        const current = props.lc[key] ?? null;
        if (value !== null && Number.isNaN(value)) continue;
        if (value !== current) out[key] = value;
    }
    return out;
});
async function ask() {
    busy.value = true;
    errors.value = {};
    try {
        const { data } = await api.amendLc(props.kind, props.lc.id, { changes: changes.value, reason: reason.value.trim(), ...(acceptOver.value ? { accept_over_limit: true } : {}) });
        toast.success(t(data.status === 'approved' ? 'factory_erp.amendments.applied' : 'factory_erp.amendments.asked'));
        asking.value = false;
        emit('changed');
    } catch (error) {
        if (error.code === 'btb_over_limit') overLimit.value = true;
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

const deciding = ref(null);
const note = ref('');
async function decide(item, step) {
    if (step === 'cancel') {
        const yes = await confirmAction({ title: t('factory_erp.amendments.cancel_title', { number: item.number }), message: t('factory_erp.amendments.cancel_text'), confirmLabel: t('factory_erp.amendments.take_back') });
        if (!yes) return;
    }
    busy.value = true;
    try {
        await api.decideAmendment(item.id, step, { base_version: item.version, ...(step !== 'cancel' && note.value.trim() ? { note: note.value.trim() } : {}) });
        toast.success(t(`factory_erp.amendments.done_${step}`));
        deciding.value = null;
        note.value = '';
        emit('changed');
    } catch (error) {
        toast.error(error.errors?.note?.[0] ?? error.message);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <section class="card">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-3">
            <div>
                <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.amendments.title') }}</h2>
                <p class="text-[12.5px] text-muted">{{ needsApproval ? t('factory_erp.amendments.text_approval') : t('factory_erp.amendments.text_direct') }}</p>
            </div>
            <AppButton v-if="canAsk" size="sm" :icon="FilePenLine" :disabled="pending" @click="start">{{ t('factory_erp.amendments.ask') }}</AppButton>
        </header>
        <EmptyState v-if="!amendments.length" compact :icon="FilePenLine" :title="t('factory_erp.amendments.empty')" />
        <ul v-else class="divide-y divide-line">
            <li v-for="item in amendments" :key="item.id" class="px-5 py-3">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-semibold text-fg">{{ t('factory_erp.amendments.number', { number: formatNumber(item.number) }) }}</span>
                    <AppBadge :tone="tones[item.status]" dot>{{ t(`factory_erp.amendments.statuses.${item.status}`) }}</AppBadge>
                    <span class="text-[12px] text-muted">{{ people[item.requested_by] ?? '' }} · {{ when(item.asked_at) }}</span>
                </div>
                <ul class="mt-2 grid gap-1 text-[13px]">
                    <li v-for="(change, key) in item.changes" :key="key" class="flex flex-wrap gap-x-2">
                        <span class="text-muted">{{ t(`factory_erp.amendments.fields.${key}`) }}:</span>
                        <span class="tabular line-through decoration-muted">{{ shown(key, change.old) }}</span>
                        <span aria-hidden="true">→</span>
                        <span class="tabular font-semibold text-fg">{{ shown(key, change.new) }}</span>
                    </li>
                </ul>
                <p class="mt-1 text-[12.5px] text-muted">{{ t('factory_erp.amendments.reason') }}: {{ item.reason }}</p>
                <p v-if="item.decided_by && item.status !== 'pending'" class="text-[12px] text-muted">
                    {{ t('factory_erp.amendments.decided', { name: people[item.decided_by] ?? '', when: when(item.decided_at) }) }}<template v-if="item.decision_note"> — {{ item.decision_note }}</template>
                </p>
                <div v-if="item.status === 'pending'" class="mt-2 flex flex-wrap items-center gap-2">
                    <template v-if="canApprove && item.requested_by !== me">
                        <template v-if="deciding === item.id">
                            <input v-model="note" class="field-input h-9 min-w-0 flex-1" maxlength="500" :placeholder="t('factory_erp.amendments.note')" :aria-label="t('factory_erp.amendments.note')" />
                            <AppButton size="sm" variant="primary" :icon="Check" :loading="busy" @click="decide(item, 'approve')">{{ t('factory_erp.amendments.approve') }}</AppButton>
                            <AppButton size="sm" :icon="X" :loading="busy" :disabled="note.trim().length < 3" @click="decide(item, 'reject')">{{ t('factory_erp.amendments.reject') }}</AppButton>
                        </template>
                        <AppButton v-else size="sm" variant="primary" @click="deciding = item.id; note = ''">{{ t('factory_erp.amendments.decide') }}</AppButton>
                    </template>
                    <p v-else-if="item.requested_by === me" class="text-[12px] text-muted">{{ t('factory_erp.amendments.waiting_other') }}</p>
                    <AppButton v-if="item.requested_by === me || canApprove" size="sm" variant="ghost" :icon="Undo2" @click="decide(item, 'cancel')">{{ t('factory_erp.amendments.take_back') }}</AppButton>
                </div>
            </li>
        </ul>

        <AppDialog :open="asking" size="lg" :icon="FilePenLine" :title="t('factory_erp.amendments.ask_title', { number: lc.number })" :description="t('factory_erp.amendments.ask_text')" @close="asking = false">
            <div class="grid gap-3 sm:grid-cols-2">
                <template v-for="field in fields" :key="field.key">
                    <AppField v-if="field.type === 'bool'" v-slot="{ id }" :label="t(`factory_erp.amendments.fields.${field.key}`)">
                        <label class="flex h-10 items-center gap-2 text-[13.5px]"><input :id="id" v-model="form[field.key]" type="checkbox" class="size-4 accent-brand" /> {{ t('factory_erp.amendments.yes') }}</label>
                    </AppField>
                    <AppField v-else v-slot="{ id }" :label="t(`factory_erp.amendments.fields.${field.key}`)" :error="errors[`changes.${field.key}`]?.[0] ?? null">
                        <MoneyInput v-if="field.type === 'money'" :id="id" v-model="form[field.key]" :currency="lc.currency" />
                        <DateInput v-else-if="field.type === 'date'" :id="id" v-model="form[field.key]" />
                        <input v-else-if="field.type === 'text'" :id="id" v-model="form[field.key]" class="field-input" maxlength="100" />
                        <input v-else :id="id" v-model="form[field.key]" inputmode="decimal" class="field-input tabular" dir="ltr" />
                    </AppField>
                </template>
                <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.amendments.reason')" :error="errors.reason?.[0] ?? errors.changes?.[0] ?? null">
                    <textarea :id="id" v-model="reason" rows="2" class="field-input" maxlength="500" />
                </AppField>
                <label v-if="overLimit" class="flex items-start gap-2 rounded-lg bg-warn-soft px-3 py-2 text-[13px] sm:col-span-2">
                    <input v-model="acceptOver" type="checkbox" class="mt-0.5 size-4 accent-brand" /> {{ t('factory_erp.btb.accept_over') }}
                </label>
            </div>
            <p class="mt-3 text-[12.5px] text-muted">{{ t('factory_erp.amendments.changing', { count: formatNumber(Object.keys(changes).length) }) }}</p>
            <template #footer>
                <AppButton variant="ghost" @click="asking = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!Object.keys(changes).length || reason.trim().length < 3" @click="ask">
                    {{ needsApproval ? t('factory_erp.amendments.send') : t('factory_erp.amendments.apply') }}
                </AppButton>
            </template>
        </AppDialog>
    </section>
</template>
