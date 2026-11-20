<script setup>
import { computed, ref, watch } from 'vue';
import { Banknote, Plus, Undo2 } from 'lucide-vue-next';
import { DateInput, MoneyInput } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import { currentOrganization } from '@/lib/session';
import { newOpId } from '@/lib/billing';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';

/**
 * The money the bank paid for one accepted document set, in parts: each
 * part with short (and why), bank charges, BTB L/Cs paid out of it, the
 * retention (ERQ) and net worked out by the server; what is still to come;
 * recording a part (op_id against a double click) and, for a manager,
 * taking a mistake back with a reversal row.
 */
const props = defineProps({
    doc: { type: Object, required: true },
    canRecord: { type: Boolean, default: false },
    canReverse: { type: Boolean, default: false },
});
const emit = defineEmits(['changed']);

const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const list = ref([]);
const meta = ref({});
const loading = ref(true);
async function load() {
    loading.value = true;
    try {
        const answer = await api.realisations({ export_doc_id: props.doc.id });
        list.value = answer.data;
        meta.value = answer.meta ?? {};
    } catch (error) {
        toast.error(error.message);
    } finally {
        loading.value = false;
    }
}
watch(() => [props.doc.id, props.doc.version], load, { immediate: true });

const money = (minor) => formatMoney({ amount: minor, currency: props.doc.currency });
const own = (minor, currency) => formatMoney({ amount: minor, currency });
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });
const settled = computed(() => list.value.reduce((sum, row) => sum + row.amount_minor + row.short_minor, 0));
const left = computed(() => Math.max(0, props.doc.value_minor - settled.value));
const foreign = computed(() => !!setup.currency.value && setup.currency.value !== props.doc.currency);
const erqPercent = computed(() => Number(meta.value.erq_percent ?? 0));

// Recording a part.
const open = ref(false);
const busy = ref(false);
const form = ref({});
const btbChoices = ref([]);
const opId = ref('');
async function start() {
    form.value = { received_on: meta.value.today ?? '', amount_minor: left.value || null, short_minor: null, short_reason: '', bank_charges_minor: null, exchange_rate: '', bank_ref: '', note: '', btbs: [] };
    opId.value = newOpId();
    open.value = true;
    try {
        btbChoices.value = (await api.btbLcs({ lc_id: props.doc.lc_id, status: 'accepted' })).data;
    } catch (error) {
        btbChoices.value = [];
        toast.error(error.message);
    }
}
const freeBtbs = computed(() => btbChoices.value.filter((btb) => !form.value.btbs.some((line) => line.btb_lc_id === btb.id)));
const addBtb = (btb) => form.value.btbs.push({ btb_lc_id: btb.id, number: btb.number, amount_minor: btb.amount_minor });
const dropBtb = (index) => form.value.btbs.splice(index, 1);
const btbTotal = computed(() => form.value.btbs?.reduce((sum, line) => sum + (line.amount_minor ?? 0), 0) ?? 0);
// The same sum as the server (percent to basis points, rounded half up); the server's figure is the one kept.
const erq = computed(() => Math.round(((form.value.amount_minor ?? 0) * Math.round(erqPercent.value * 100)) / 10000));
const net = computed(() => (form.value.amount_minor ?? 0) - (form.value.bank_charges_minor ?? 0) - btbTotal.value - erq.value);
const over = computed(() => (form.value.amount_minor ?? 0) + (form.value.short_minor ?? 0) > left.value);
const ready = computed(() => form.value.received_on && form.value.amount_minor > 0 && !over.value && net.value >= 0
    && (!(form.value.short_minor > 0) || form.value.short_reason.trim().length >= 3)
    && (!foreign.value || form.value.exchange_rate.trim()) && form.value.btbs.every((line) => line.amount_minor > 0));
async function save() {
    busy.value = true;
    const value = form.value;
    try {
        await api.recordRealisation(props.doc.id, {
            received_on: value.received_on, amount_minor: value.amount_minor, short_minor: value.short_minor ?? 0, short_reason: value.short_reason.trim() || null,
            bank_charges_minor: value.bank_charges_minor ?? 0, ...(foreign.value ? { exchange_rate: value.exchange_rate.trim() } : {}),
            btbs: value.btbs.map((line) => ({ btb_lc_id: line.btb_lc_id, amount_minor: line.amount_minor })),
            bank_ref: value.bank_ref.trim() || null, note: value.note.trim() || null, op_id: opId.value,
        });
        toast.success(t('factory_erp.realisations.recorded'));
        open.value = false;
        emit('changed');
    } catch (error) {
        toast.error(Object.values(error.errors ?? {})[0]?.[0] ?? error.message);
    } finally {
        busy.value = false;
    }
}

// Taking a part back (a manager, with the reason).
const reversing = ref(null);
const reason = ref('');
const reverseOp = ref('');
function startReverse(row) {
    reversing.value = row;
    reason.value = '';
    reverseOp.value = newOpId();
}
async function reverse() {
    busy.value = true;
    try {
        await api.reverseRealisation(reversing.value.id, { reason: reason.value.trim(), op_id: reverseOp.value });
        toast.success(t('factory_erp.realisations.reversed'));
        reversing.value = null;
        emit('changed');
    } catch (error) {
        toast.error(Object.values(error.errors ?? {})[0]?.[0] ?? error.message);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <section class="card mb-5 print:hidden">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-5 py-3">
            <div>
                <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.realisations.on_set') }}</h2>
                <p class="text-[12.5px] text-muted">{{ t('factory_erp.realisations.left_text', { settled: money(settled), value: money(doc.value_minor), left: money(left) }) }}</p>
            </div>
            <AppButton v-if="canRecord && doc.status === 'accepted' && left > 0" size="sm" variant="primary" :icon="Banknote" @click="start">{{ t('factory_erp.realisations.record') }}</AppButton>
        </header>
        <p v-if="loading" class="px-5 py-4 text-[13px] text-muted">{{ t('factory_erp.realisations.loading') }}</p>
        <EmptyState v-else-if="!list.length" compact :icon="Banknote" :title="t('factory_erp.realisations.none_on_set')" />
        <ul v-else class="divide-y divide-line">
            <li v-for="row in list" :key="row.id" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-[13px]" :class="row.reverses_id || row.reversed ? 'opacity-70' : ''">
                <div class="min-w-0 flex-1">
                    <p class="font-medium text-fg">{{ day(row.received_on) }}<template v-if="row.bank_ref"> · <span class="font-mono" dir="ltr">{{ row.bank_ref }}</span></template></p>
                    <p class="text-[12px] text-muted">
                        {{ t('factory_erp.realisations.breakdown', { charges: money(row.bank_charges_minor), btb: money(row.btb_minor), erq: money(row.erq_minor), net: money(row.net_minor) }) }}
                        <template v-if="row.short_minor"> · {{ t('factory_erp.realisations.short_line', { short: money(row.short_minor), reason: row.short_reason ?? '' }) }}</template>
                        <template v-if="row.own_currency !== row.currency"> · {{ own(row.own_amount_minor, row.own_currency) }}</template>
                    </p>
                    <p v-if="row.note" class="text-[12px] text-muted">{{ row.note }}</p>
                </div>
                <AppBadge v-if="row.reverses_id" tone="neutral">{{ t('factory_erp.realisations.reversal') }}</AppBadge>
                <AppBadge v-else-if="row.reversed" tone="neutral">{{ t('factory_erp.realisations.taken_back') }}</AppBadge>
                <span class="tabular font-semibold">{{ money(row.amount_minor) }}</span>
                <AppButton v-if="canReverse && !row.reverses_id && !row.reversed" size="sm" variant="ghost" :icon="Undo2" @click="startReverse(row)">{{ t('factory_erp.realisations.reverse') }}</AppButton>
            </li>
        </ul>

        <AppDialog :open="open" size="lg" :icon="Banknote" :title="t('factory_erp.realisations.record_title', { number: doc.number })" :description="t('factory_erp.realisations.record_text', { left: money(left) })" @close="open = false">
            <div class="grid gap-3 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('factory_erp.realisations.received_on')">
                    <DateInput :id="id" v-model="form.received_on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.realisations.amount')" :hint="t('factory_erp.realisations.amount_hint')" :error="over ? t('factory_erp.realisations.over', { left: money(left) }) : null">
                    <MoneyInput :id="id" v-model="form.amount_minor" :currency="doc.currency" :invalid="over" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.realisations.short')" :hint="t('factory_erp.realisations.short_hint')">
                    <MoneyInput :id="id" v-model="form.short_minor" :currency="doc.currency" />
                </AppField>
                <AppField v-if="form.short_minor > 0" v-slot="{ id }" :label="t('factory_erp.realisations.short_reason')">
                    <input :id="id" v-model="form.short_reason" class="field-input" maxlength="300" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.realisations.charges')">
                    <MoneyInput :id="id" v-model="form.bank_charges_minor" :currency="doc.currency" />
                </AppField>
                <AppField v-if="foreign" v-slot="{ id }" :label="t('factory_erp.shipments.rate', { from: doc.currency, to: setup.currency.value })" :hint="t('factory_erp.realisations.rate_hint')">
                    <input :id="id" v-model="form.exchange_rate" class="field-input tabular" dir="ltr" inputmode="decimal" maxlength="20" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.export_docs.bank_ref')">
                    <input :id="id" v-model="form.bank_ref" class="field-input font-mono" dir="ltr" maxlength="60" />
                </AppField>
                <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.realisations.note')">
                    <input :id="id" v-model="form.note" class="field-input" maxlength="500" />
                </AppField>
            </div>

            <fieldset class="mt-4">
                <legend class="mb-1 text-[13px] font-medium text-fg">{{ t('factory_erp.realisations.btbs') }}</legend>
                <p class="mb-2 text-[12px] text-muted">{{ t('factory_erp.realisations.btbs_hint') }}</p>
                <ul v-if="form.btbs?.length" class="mb-2 divide-y divide-line rounded-lg border border-line">
                    <li v-for="(line, index) in form.btbs" :key="line.btb_lc_id" class="flex items-center gap-3 px-3 py-2">
                        <span class="min-w-0 flex-1 font-mono text-[13px] font-medium" dir="ltr">{{ line.number }}</span>
                        <MoneyInput v-model="line.amount_minor" class="w-40" :currency="doc.currency" :aria-label="t('factory_erp.realisations.btb_amount', { number: line.number })" />
                        <AppButton size="sm" variant="ghost" :aria-label="t('factory_erp.realisations.btb_drop', { number: line.number })" @click="dropBtb(index)">×</AppButton>
                    </li>
                </ul>
                <div v-if="freeBtbs.length" class="flex flex-wrap gap-2">
                    <AppButton v-for="btb in freeBtbs" :key="btb.id" size="sm" :icon="Plus" @click="addBtb(btb)">{{ btb.number }} · {{ money(btb.amount_minor) }}</AppButton>
                </div>
                <p v-else-if="!form.btbs?.length" class="text-[12px] text-muted">{{ t('factory_erp.realisations.no_btbs') }}</p>
            </fieldset>

            <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-1 rounded-lg bg-subtle px-4 py-3 text-[13px] sm:grid-cols-4">
                <div><dt class="text-muted">{{ t('factory_erp.realisations.erq', { percent: formatNumber(erqPercent) }) }}</dt><dd class="tabular font-semibold">{{ money(erq) }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.realisations.charges') }}</dt><dd class="tabular font-semibold">{{ money(form.bank_charges_minor ?? 0) }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.realisations.btbs') }}</dt><dd class="tabular font-semibold">{{ money(btbTotal) }}</dd></div>
                <div><dt class="text-muted">{{ t('factory_erp.realisations.net') }}</dt><dd class="tabular font-semibold" :class="net < 0 ? 'text-bad' : 'text-fg'">{{ money(net) }}</dd></div>
            </dl>
            <p class="mt-2 text-[12px] text-muted">{{ t('factory_erp.realisations.erq_source') }}</p>
            <p v-if="net < 0" class="mt-1 text-[12.5px] text-bad" role="alert">{{ t('factory_erp.realisations.net_below_zero') }}</p>

            <template #footer>
                <AppButton variant="ghost" @click="open = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="reversing !== null" :icon="Undo2" :title="t('factory_erp.realisations.reverse_title')" :description="t('factory_erp.realisations.reverse_text')" @close="reversing = null">
            <AppField v-slot="{ id }" :label="t('factory_erp.realisations.reason')">
                <textarea :id="id" v-model="reason" rows="3" class="field-input" maxlength="500" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="reversing = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="danger" :loading="busy" :disabled="reason.trim().length < 3" @click="reverse">{{ t('factory_erp.realisations.reverse') }}</AppButton>
            </template>
        </AppDialog>
    </section>
</template>
