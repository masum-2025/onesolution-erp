<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { PackageCheck, Plus, Search, Trash2, Undo2 } from 'lucide-vue-next';
import { DateInput, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import AppTabs from '@/components/AppTabs.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { enqueueOffline, offline } from '@/lib/offline';
import { newOpId } from '@/lib/billing';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { piecesOf, quantityToMilli } from '../lib';
import { per100, pointsPer100Bp, rollPoints, rollsDue } from '../incoming';

/**
 * A new incoming inspection, made for a tablet or phone in the store:
 * the item and lot (picked from a goods receipt when Procurement is on, or
 * with the supplier), then by method — 4-point: one card per roll, tap a
 * defect's size (1–4 points) and see points per 100 and pass / fail at
 * once; AQL: the sample and the most defects allowed for the lot, tap to
 * count; by eye: the sample and pass or fail. Kept on the device when the
 * network is gone (sent once when back). The server works the numbers out
 * again and keeps its own.
 */
const api = factoryApi(currentOrganization().id);
const router = useRouter();
const setupData = useResource(() => api.incomingList({ decision: 'pending' }));
const meta = computed(() => setupData.data.value?.meta ?? null);
const settings = computed(() => meta.value?.settings ?? { basis: 'sq_yd', points_max: 40, lot_fail: 'any_roll', sample_percent: 10 });
const types = computed(() => meta.value?.defect_types ?? []);
const units = computed(() => settings.value.basis === 'sq_m' ? { width: t('factory_erp.incoming.cm'), length: t('factory_erp.incoming.metres') } : { width: t('factory_erp.incoming.inches'), length: t('factory_erp.incoming.yards') });

const methods = computed(() => ['four_point', 'aql', 'visual'].map((key) => ({ key, label: t(`factory_erp.incoming.methods.${key}`) })));
const form = reactive({ method: 'four_point', item: null, receipt_id: '', supplier_party_id: '', lot_no: '', lot_size: '', inspected_on: '', note: '', sample: '', result: 'pass' });
const errors = ref({});

// The item: searched as typed.
const itemQuery = ref('');
const itemResults = ref([]);
let searchTimer = null;
watch(itemQuery, (text) => {
    clearTimeout(searchTimer);
    if (form.item && text === form.item.name) return;
    searchTimer = setTimeout(async () => {
        try {
            itemResults.value = (await api.incomingItems(text.trim())).data;
        } catch (error) {
            toast.error(error.message);
        }
    }, 250);
});
function pickItem(item) {
    form.item = item;
    itemQuery.value = item.name;
    itemResults.value = [];
    form.receipt_id = '';
    loadReceipts();
}

// Goods receipts with the item (Procurement on), else the supplier.
const receipts = ref([]);
const suppliers = ref([]);
async function loadReceipts() {
    if (!meta.value?.receipts_available || !form.item) {
        receipts.value = [];
        return;
    }
    try {
        receipts.value = (await api.incomingReceipts({ item_id: form.item.id })).data;
    } catch (error) {
        toast.error(error.message);
    }
}
watch(meta, async (value) => {
    if (!value) return;
    try {
        suppliers.value = (await api.incomingSuppliers()).data;
    } catch (error) {
        toast.error(error.message);
    }
}, { immediate: true });
const receipt = computed(() => receipts.value.find((row) => row.id === form.receipt_id) ?? null);
watch(receipt, (row) => {
    const line = row?.lines.find((one) => one.item_id === form.item?.id);
    if (line?.batch_number && !form.lot_no) form.lot_no = line.batch_number;
});

// 4-point rolls: one open card at a time; taps kept to undo the last one.
let rollKey = 0;
const emptyCounts = () => Object.fromEntries(types.value.map((type) => [type.id, { p1: 0, p2: 0, p3: 0, p4: 0 }]));
const newRoll = () => ({ key: ++rollKey, roll_no: '', shade: '', width: '', length: '', counts: emptyCounts(), taps: [] });
const rolls = ref([]);
const open = ref(null);
watch(types, (list) => {
    if (list.length && !rolls.value.length) {
        rolls.value = [newRoll()];
        open.value = rolls.value[0].key;
    }
}, { immediate: true });
function addRoll() {
    const last = rolls.value[rolls.value.length - 1];
    const roll = newRoll();
    // Same width as the roll before: the usual case.
    roll.width = last?.width ?? '';
    rolls.value.push(roll);
    open.value = roll.key;
}
function removeRoll(roll) {
    rolls.value = rolls.value.filter((one) => one.key !== roll.key);
}
function tap(roll, typeId, size) {
    roll.counts[typeId] ??= { p1: 0, p2: 0, p3: 0, p4: 0 };
    roll.counts[typeId][`p${size}`]++;
    roll.taps.push([typeId, size]);
}
function undo(roll) {
    const [typeId, size] = roll.taps.pop() ?? [];
    if (typeId) roll.counts[typeId][`p${size}`]--;
}
function rollState(roll) {
    const width = quantityToMilli(roll.width);
    const length = quantityToMilli(roll.length);
    const points = rollPoints(roll.counts);
    const bp = width && length ? pointsPer100Bp(points, width, length, settings.value.basis) : null;
    return { width, length, points, bp, fails: bp !== null && bp > settings.value.points_max * 100 };
}
const lotSize = computed(() => piecesOf(form.lot_size));
const lotPreview = computed(() => {
    const states = rolls.value.map(rollState);
    if (!states.length || states.some((state) => state.bp === null)) return null;
    const points = states.reduce((sum, state) => sum + state.points, 0);
    const area = states.reduce((sum, state) => sum + BigInt(state.width) * BigInt(state.length), 0n);
    const average = area > 0n ? Number((BigInt(points) * (settings.value.basis === 'sq_m' ? 1_000_000_000_000n : 360_000_000_000n) + area / 2n) / area) : 0;
    const fails = settings.value.lot_fail === 'average' ? average > settings.value.points_max * 100 : states.some((state) => state.fails);
    return { points, average, fails };
});
const due = computed(() => lotSize.value > 0 ? rollsDue(lotSize.value, settings.value.sample_percent) : null);

// AQL and by eye: defects counted on the sample.
const counts = reactive({});
watch(types, (list) => list.forEach((type) => { counts[type.id] ??= 0; }), { immediate: true });
const aql = computed(() => {
    if (!lotSize.value || !meta.value) return null;
    const level = meta.value.aql_levels.find((row) => row.up_to === null || lotSize.value <= row.up_to);
    return level ? { sample: Math.min(level.sample, lotSize.value), accept: level.accept } : null;
});
const counted = computed(() => Object.values(counts).reduce((sum, count) => sum + count, 0));

const ready = computed(() => {
    if (!form.item || lotSize.value <= 0) return false;
    if (form.method === 'four_point') return rolls.value.length > 0 && rolls.value.every((roll) => roll.roll_no.trim() && rollState(roll).bp !== null);
    if (form.method === 'visual') return piecesOf(form.sample) > 0;
    return true;
});
function body() {
    const shared = {
        method: form.method, item_id: form.item.id, lot_size: lotSize.value,
        ...(form.receipt_id ? { receipt_id: form.receipt_id } : form.supplier_party_id ? { supplier_party_id: form.supplier_party_id } : {}),
        ...(form.lot_no.trim() ? { lot_no: form.lot_no.trim() } : {}),
        ...(form.inspected_on ? { inspected_on: form.inspected_on } : {}),
        ...(form.note.trim() ? { note: form.note.trim() } : {}),
    };
    const defects = Object.entries(counts).filter(([, count]) => count > 0).map(([id, count]) => ({ defect_type_id: id, count }));
    if (form.method === 'four_point') {
        return { ...shared, rolls: rolls.value.map((roll) => {
            const state = rollState(roll);
            return {
                roll_no: roll.roll_no.trim(), ...(roll.shade.trim() ? { shade: roll.shade.trim() } : {}), width_milli: state.width, length_milli: state.length,
                defects: Object.entries(roll.counts).filter(([, row]) => row.p1 + row.p2 + row.p3 + row.p4 > 0).map(([id, row]) => ({ defect_type_id: id, ...row })),
            };
        }) };
    }
    if (form.method === 'visual') return { ...shared, sample: piecesOf(form.sample), result: form.result, defects };

    return { ...shared, defects };
}
const saving = ref(false);
async function save() {
    saving.value = true;
    errors.value = {};
    const data = body();
    try {
        if (globalThis.navigator?.onLine === false) {
            await keepOffline(data);
            return;
        }
        const made = (await api.createIncoming({ ...data, op_id: newOpId() })).data;
        toast.success(t(made.result === 'pass' ? 'factory_erp.incoming.saved_pass' : 'factory_erp.incoming.saved_fail', { number: made.number }));
        router.push({ name: 'fac-incoming-one', params: { id: made.id } });
    } catch (error) {
        if (error.code === 'network') {
            await keepOffline(data);
            return;
        }
        errors.value = error.errors ?? {};
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
async function keepOffline(data) {
    if (!offline.enabled) {
        toast.error(t('factory_erp.output.offline_off'));
        return;
    }
    await enqueueOffline('factory_erp.incoming', 'create', data);
    toast.success(t('factory_erp.output.kept_offline'));
    router.push({ name: 'fac-incoming' });
}
const typeName = (id) => types.value.find((type) => type.id === id)?.name ?? '';
</script>

<template>
    <PageFrame guide="factory_erp.guide.incoming" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.incoming.new')" :description="t('factory_erp.incoming.form_text')"
        :resource="setupData">
        <form class="space-y-4" @submit.prevent="ready && save()">
            <section class="card space-y-4 p-4 sm:p-5">
                <AppTabs v-model="form.method" :tabs="methods" :label="t('factory_erp.incoming.method')" />
                <p class="text-[12.5px] text-muted">{{ t(`factory_erp.incoming.method_hint.${form.method}`) }}</p>
                <AppField v-slot="{ id }" :label="t('factory_erp.incoming.item')" :error="errors.item_id?.[0] ?? null">
                    <div class="relative">
                        <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                        <input :id="id" v-model="itemQuery" class="field-input ps-9" :placeholder="t('factory_erp.incoming.item_search')" autocomplete="off" @focus="!itemResults.length && (itemQuery = itemQuery + '')" />
                    </div>
                    <ul v-if="itemResults.length" class="mt-1 max-h-56 overflow-auto rounded-lg border border-line bg-surface">
                        <li v-for="item in itemResults" :key="item.id">
                            <button type="button" class="flex w-full gap-2 px-3 py-2 text-start text-[13px] hover:bg-subtle" @click="pickItem(item)">
                                <span class="font-mono text-muted" dir="ltr">{{ item.sku }}</span><span>{{ item.name }}</span>
                            </button>
                        </li>
                    </ul>
                </AppField>
                <div class="grid gap-4 sm:grid-cols-2">
                    <AppField v-if="meta?.receipts_available" v-slot="{ id }" :label="t('factory_erp.incoming.receipt')" :hint="form.item && !receipts.length ? t('factory_erp.incoming.no_receipts') : ''" :error="errors.receipt_id?.[0] ?? null">
                        <select :id="id" v-model="form.receipt_id" class="field-input" :disabled="!form.item">
                            <option value="">{{ t('factory_erp.incoming.no_receipt') }}</option>
                            <option v-for="row in receipts" :key="row.id" :value="row.id">{{ row.grn_number }} · {{ row.order_number }} · {{ row.supplier?.name ?? '' }}</option>
                        </select>
                    </AppField>
                    <AppField v-if="!form.receipt_id" v-slot="{ id }" :label="t('factory_erp.incoming.supplier')" :hint="suppliers.length ? '' : t('factory_erp.incoming.no_suppliers')" :error="errors.supplier_party_id?.[0] ?? null">
                        <select :id="id" v-model="form.supplier_party_id" class="field-input">
                            <option value="">{{ t('factory_erp.incoming.no_supplier') }}</option>
                            <option v-for="row in suppliers" :key="row.id" :value="row.id">{{ row.name }}</option>
                        </select>
                    </AppField>
                    <p v-else class="self-end text-[13px] text-muted">{{ t('factory_erp.incoming.supplier_from_receipt', { name: receipt?.supplier?.name ?? '—' }) }}</p>
                    <AppField v-slot="{ id }" :label="t('factory_erp.incoming.lot_no')" :error="errors.lot_no?.[0] ?? null">
                        <input :id="id" v-model="form.lot_no" class="field-input" maxlength="60" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t(form.method === 'four_point' ? 'factory_erp.incoming.lot_rolls' : 'factory_erp.incoming.lot_pieces')" :error="errors.lot_size?.[0] ?? null"
                        :hint="form.method === 'four_point' && due ? t('factory_erp.incoming.rolls_due', { due: formatNumber(due), percent: settings.sample_percent }) : ''">
                        <input :id="id" v-model="form.lot_size" class="field-input tabular" inputmode="numeric" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.incoming.inspected_on')" :hint="t('factory_erp.incoming.today_hint')" :error="errors.inspected_on?.[0] ?? null">
                        <DateInput :id="id" v-model="form.inspected_on" />
                    </AppField>
                </div>
            </section>

            <!-- 4-point: a card per roll. -->
            <template v-if="form.method === 'four_point'">
                <p class="text-[12.5px] text-muted">{{ t('factory_erp.incoming.rule_line', { max: settings.points_max, unit: t(`factory_erp.incoming.basis.${settings.basis}`) }) }}
                    <span v-if="due && rolls.length < due" class="text-warn-fg"> · {{ t('factory_erp.incoming.under_sampled', { count: formatNumber(rolls.length), due: formatNumber(due) }) }}</span></p>
                <section v-for="(roll, index) in rolls" :key="roll.key" class="card">
                    <button type="button" class="flex w-full flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 text-start" :aria-expanded="open === roll.key" @click="open = open === roll.key ? null : roll.key">
                        <span class="font-semibold text-fg">{{ t('factory_erp.incoming.roll_n', { n: index + 1 }) }}<template v-if="roll.roll_no"> · <span dir="ltr">{{ roll.roll_no }}</span></template></span>
                        <span class="flex-1" />
                        <span class="tabular text-[12.5px] text-muted">{{ t('factory_erp.incoming.points_n', { n: formatNumber(rollState(roll).points) }) }}</span>
                        <AppBadge v-if="rollState(roll).bp !== null" :tone="rollState(roll).fails ? 'bad' : 'ok'" dot>{{ per100(rollState(roll).bp) }}</AppBadge>
                    </button>
                    <div v-if="open === roll.key" class="space-y-4 border-t border-line p-4">
                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                            <AppField v-slot="{ id }" :label="t('factory_erp.incoming.roll_no')" :error="errors[`rolls.${index}.roll_no`]?.[0] ?? null">
                                <input :id="id" v-model="roll.roll_no" class="field-input" maxlength="40" />
                            </AppField>
                            <AppField v-slot="{ id }" :label="t('factory_erp.incoming.shade')">
                                <input :id="id" v-model="roll.shade" class="field-input" maxlength="20" />
                            </AppField>
                            <AppField v-slot="{ id }" :label="t('factory_erp.incoming.width_in', { unit: units.width })" :error="errors[`rolls.${index}.width_milli`]?.[0] ?? null">
                                <input :id="id" v-model="roll.width" class="field-input tabular" inputmode="decimal" />
                            </AppField>
                            <AppField v-slot="{ id }" :label="t('factory_erp.incoming.length_in', { unit: units.length })" :error="errors[`rolls.${index}.length_milli`]?.[0] ?? null">
                                <input :id="id" v-model="roll.length" class="field-input tabular" inputmode="decimal" />
                            </AppField>
                        </div>
                        <p class="text-[12.5px] text-muted">{{ t('factory_erp.incoming.tap_hint') }}</p>
                        <ul class="space-y-2">
                            <li v-for="type in types" :key="type.id" class="flex flex-wrap items-center gap-2">
                                <span class="min-w-32 flex-1 text-[13px] text-fg">{{ type.name }}</span>
                                <button v-for="size in [1, 2, 3, 4]" :key="size" type="button" class="min-h-11 min-w-14 rounded-lg border border-line px-2 text-[13px] tabular hover:bg-subtle"
                                    :aria-label="t('factory_erp.incoming.tap_label', { type: type.name, size })" @click="tap(roll, type.id, size)">
                                    <span class="font-semibold">{{ size }}</span><span class="text-muted"> × {{ formatNumber(roll.counts[type.id]?.[`p${size}`] ?? 0) }}</span>
                                </button>
                            </li>
                        </ul>
                        <div class="flex flex-wrap gap-2">
                            <AppButton variant="ghost" :icon="Undo2" :disabled="!roll.taps.length" @click="undo(roll)">{{ t('factory_erp.incoming.undo_tap', { type: roll.taps.length ? typeName(roll.taps[roll.taps.length - 1][0]) : '' }) }}</AppButton>
                            <AppButton v-if="rolls.length > 1" variant="ghost" :icon="Trash2" @click="removeRoll(roll)">{{ t('factory_erp.incoming.remove_roll') }}</AppButton>
                        </div>
                    </div>
                </section>
                <AppButton variant="secondary" :icon="Plus" @click="addRoll">{{ t('factory_erp.incoming.add_roll') }}</AppButton>
                <section v-if="lotPreview" class="card flex flex-wrap items-center gap-3 p-4">
                    <span class="text-[13px] text-muted">{{ t('factory_erp.incoming.lot_average', { value: per100(lotPreview.average) }) }}</span>
                    <AppBadge :tone="lotPreview.fails ? 'bad' : 'ok'" dot>{{ t(lotPreview.fails ? 'factory_erp.incoming.would_fail' : 'factory_erp.incoming.would_pass') }}</AppBadge>
                </section>
            </template>

            <!-- AQL and by eye: tap to count defects on the sample. -->
            <section v-else class="card space-y-4 p-4 sm:p-5">
                <p v-if="form.method === 'aql' && aql" class="text-[13px] text-fg">{{ t('factory_erp.incoming.aql_line', { sample: formatNumber(aql.sample), accept: formatNumber(aql.accept ?? 0), aql: settings.aql }) }}</p>
                <div v-if="form.method === 'visual'" class="grid gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('factory_erp.incoming.sample_checked')" :error="errors.sample?.[0] ?? null">
                        <input :id="id" v-model="form.sample" class="field-input tabular" inputmode="numeric" />
                    </AppField>
                    <AppField :label="t('factory_erp.incoming.result')">
                        <div class="flex gap-2">
                            <AppButton :variant="form.result === 'pass' ? 'primary' : 'secondary'" @click="form.result = 'pass'">{{ t('factory_erp.incoming.results.pass') }}</AppButton>
                            <AppButton :variant="form.result === 'fail' ? 'danger' : 'secondary'" @click="form.result = 'fail'">{{ t('factory_erp.incoming.results.fail') }}</AppButton>
                        </div>
                    </AppField>
                </div>
                <ul class="space-y-2">
                    <li v-for="type in types" :key="type.id" class="flex items-center gap-2">
                        <span class="flex-1 text-[13px] text-fg">{{ type.name }}</span>
                        <button type="button" class="min-h-11 min-w-11 rounded-lg border border-line text-lg hover:bg-subtle" :aria-label="t('factory_erp.incoming.less', { type: type.name })" :disabled="!counts[type.id]" @click="counts[type.id]--">−</button>
                        <span class="w-10 text-center tabular font-semibold">{{ formatNumber(counts[type.id] ?? 0) }}</span>
                        <button type="button" class="min-h-11 min-w-11 rounded-lg border border-line text-lg hover:bg-subtle" :aria-label="t('factory_erp.incoming.more', { type: type.name })" @click="counts[type.id]++">+</button>
                    </li>
                </ul>
                <p v-if="form.method === 'aql' && aql" class="flex items-center gap-2 text-[13px]">
                    {{ t('factory_erp.incoming.counted', { count: formatNumber(counted) }) }}
                    <AppBadge :tone="counted > (aql.accept ?? 0) ? 'bad' : 'ok'" dot>{{ t(counted > (aql.accept ?? 0) ? 'factory_erp.incoming.would_fail' : 'factory_erp.incoming.would_pass') }}</AppBadge>
                </p>
            </section>

            <section class="card space-y-4 p-4 sm:p-5">
                <AppField v-slot="{ id }" :label="t('factory_erp.downtime.note')" :error="errors.note?.[0] ?? null">
                    <input :id="id" v-model="form.note" class="field-input" maxlength="300" />
                </AppField>
                <div class="flex flex-wrap justify-end gap-2">
                    <AppButton variant="ghost" :to="{ name: 'fac-incoming' }">{{ t('factory_erp.cancel') }}</AppButton>
                    <AppButton type="submit" variant="primary" :icon="PackageCheck" :loading="saving" :disabled="!ready">{{ t('factory_erp.save') }}</AppButton>
                </div>
            </section>
        </form>
    </PageFrame>
</template>
