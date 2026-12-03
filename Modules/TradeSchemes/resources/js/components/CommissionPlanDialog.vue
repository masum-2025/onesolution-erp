<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Percent, Plus, Trash2 } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, DateInput, TranslatedFields, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { bpToText, firstError, percent, percentToBp } from '../lib';

/**
 * A dealer commission plan made or changed (draft or sent back only): its
 * name, whether it pays on invoiced sales or on collections (each turned on
 * or off by rule; an off basis is shown with why), and either a target (its
 * days and dealers; slabs by how much of the target was reached) or days
 * with an optional dealer kind and territory (one flat rate from 0 %).
 * A new plan carries an op_id, so sending twice makes it once.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    plan: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);
const look = ref(null);
const targets = ref([]);
const errors = ref({});
const saving = ref(false);
let opId = newOpId();

const blank = () => ({ name: {}, basis: 'invoice', by: 'target', target_id: '', tier_id: '', territory_id: '', starts_on: '', ends_on: '', note: '', slabs: [{ pct: '100', rate_text: '' }], flat_text: '' });
const form = reactive(blank());

watch(() => props.open, async (open) => {
    if (!open) return;
    const row = props.plan;
    Object.assign(form, row ? {
        name: { ...(row.names ?? {}) }, basis: row.basis, by: row.target_id ? 'target' : 'dates', target_id: row.target_id ?? '',
        tier_id: row.tier_id ?? '', territory_id: row.territory_id ?? '', starts_on: row.target_id ? '' : row.starts_on, ends_on: row.target_id ? '' : row.ends_on,
        note: row.note ?? '',
        slabs: row.target_id ? (row.slabs ?? []).map((slab) => ({ pct: String(slab.min_achievement_pct), rate_text: bpToText(slab.rate_bp) })) : [{ pct: '100', rate_text: '' }],
        flat_text: row.target_id ? '' : bpToText(row.slabs?.[0]?.rate_bp),
    } : blank());
    if (!form.slabs.length) addSlab();
    errors.value = {};
    opId = newOpId();
    try {
        const [lookups, found] = await Promise.all([look.value ? { data: look.value } : props.api.lookups(), props.api.targets({ status: 'active', per_page: 100 })]);
        look.value = lookups.data;
        targets.value = found.data;
        if (row?.target_id && !targets.value.some((target) => target.id === row.target_id)) {
            targets.value.push({ id: row.target_id, number: row.target_number, name: row.target_number });
        }
    } catch (error) {
        toast.error(error.message);
    }
});
const basisOff = (basis) => look.value && look.value[`commission_on_${basis}`] === 'inactive';

function addSlab() {
    form.slabs.push({ pct: '', rate_text: '' });
}
const removeSlab = (index) => form.slabs.splice(index, 1);
const pctOf = (slab) => (/^\d{1,4}$/.test(String(slab.pct).trim()) && Number(slab.pct) <= 1000 ? Number(slab.pct) : null);
// A rate may be 0 % (no commission below a slab); percentToBp refuses 0, so it is read here.
const rateOf = (text) => (String(text).trim() === '0' ? 0 : percentToBp(text));
function slabProblem(slab) {
    if (pctOf(slab) === null) return t('trade_schemes.plan_form.need_pct');
    if (rateOf(slab.rate_text) === null) return t('trade_schemes.plan_form.need_rate');
    return '';
}
const pctTwice = computed(() => {
    const seen = form.slabs.map(pctOf).filter((value) => value !== null);
    return new Set(seen).size !== seen.length;
});
const datesWrong = computed(() => form.by === 'dates' && form.ends_on && form.starts_on && form.ends_on < form.starts_on);
const ready = computed(() => {
    if (!form.name.en?.trim() || basisOff(form.basis)) return false;
    if (form.by === 'target') return !!form.target_id && form.slabs.length && form.slabs.every((slab) => !slabProblem(slab)) && !pctTwice.value;
    return form.starts_on && form.ends_on && !datesWrong.value && rateOf(form.flat_text) !== null;
});

async function save() {
    saving.value = true;
    errors.value = {};
    const byTarget = form.by === 'target';
    const body = {
        name: form.name, basis: form.basis, note: form.note.trim() || null,
        target_id: byTarget ? form.target_id : null,
        ...(byTarget ? {} : { tier_id: form.tier_id || null, territory_id: form.territory_id || null, starts_on: form.starts_on, ends_on: form.ends_on }),
        slabs: byTarget
            ? form.slabs.map((slab) => ({ min_achievement_pct: pctOf(slab), rate_bp: rateOf(slab.rate_text) }))
            : [{ min_achievement_pct: 0, rate_bp: rateOf(form.flat_text) }],
    };
    try {
        const { data } = props.plan
            ? await props.api.updatePlan(props.plan.id, { ...body, base_version: props.plan.version })
            : await props.api.createPlan({ ...body, op_id: opId });
        toast.success(t('trade_schemes.common.saved'));
        emit('saved', data);
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
const basisOptions = computed(() => ['invoice', 'collection'].map((value) => ({ value, label: t(`trade_schemes.commission_bases.${value}`) })));
const byOptions = computed(() => ['target', 'dates'].map((value) => ({ value, label: t(`trade_schemes.plan_form.by_${value}`) })));
const serverErrors = computed(() => Object.entries(errors.value).filter(([key]) => key.startsWith('slabs')).map(([, list]) => list[0]));
</script>

<template>
    <AppDialog :open="open" :title="t(plan ? 'trade_schemes.plan_form.edit_title' : 'trade_schemes.plan_form.new_title')" :description="t('trade_schemes.plan_form.text')" :icon="Percent" size="lg" @close="emit('close')">
        <form id="trade-schemes-plan" class="space-y-5" novalidate @submit.prevent="save">
            <TranslatedFields v-model="form.name" :label="t('trade_schemes.fields.name')" required :maxlength="120" :errors="errors" />
            <AppField :label="t('trade_schemes.fields.commission_basis')" :error="firstError(errors, 'basis') || (basisOff(form.basis) ? t('trade_schemes.plan_form.basis_off') : '')"
                      :hint="t(`trade_schemes.plan_form.basis_hint_${form.basis}`)">
                <AppSegmented v-model="form.basis" :options="basisOptions" :label="t('trade_schemes.fields.commission_basis')" />
            </AppField>
            <AppField :label="t('trade_schemes.plan_form.by')">
                <AppSegmented v-model="form.by" :options="byOptions" :label="t('trade_schemes.plan_form.by')" />
            </AppField>

            <template v-if="form.by === 'target'">
                <AppField v-slot="{ id }" :label="t('trade_schemes.fields.target')" :error="firstError(errors, 'target_id')" :hint="t('trade_schemes.plan_form.target_hint')">
                    <select :id="id" v-model="form.target_id" class="field-input">
                        <option value="" disabled>{{ targets.length ? t('trade_schemes.plan_form.choose_target') : t('trade_schemes.plan_form.no_targets') }}</option>
                        <option v-for="row in targets" :key="row.id" :value="row.id">{{ row.name }} ({{ row.number }})</option>
                    </select>
                </AppField>
                <fieldset>
                    <legend class="mb-1 text-[13px] font-medium">{{ t('trade_schemes.scheme_form.slabs') }}</legend>
                    <p class="mb-2 text-[12.5px] text-muted">{{ t('trade_schemes.plan_form.slabs_hint') }}</p>
                    <ul class="space-y-2">
                        <li v-for="(slab, index) in form.slabs" :key="index" class="flex flex-wrap items-end gap-2 rounded-md border border-line p-2">
                            <AppField v-slot="{ id }" :label="t('trade_schemes.plan_form.from_pct')" class="w-36">
                                <input :id="id" v-model="slab.pct" class="field-input" inputmode="numeric" placeholder="%" />
                            </AppField>
                            <AppField v-slot="{ id }" :label="t('trade_schemes.fields.rate')" class="w-32">
                                <input :id="id" v-model="slab.rate_text" class="field-input" inputmode="decimal" placeholder="%" />
                            </AppField>
                            <AppButton v-if="form.slabs.length > 1" variant="ghost" :icon="Trash2" :aria-label="t('trade_schemes.common.remove')" @click="removeSlab(index)" />
                            <p v-if="slabProblem(slab)" class="basis-full text-[12.5px] text-muted">{{ slabProblem(slab) }}</p>
                        </li>
                    </ul>
                    <AppButton class="mt-2" variant="ghost" size="sm" :icon="Plus" @click="addSlab">{{ t('trade_schemes.scheme_form.add_slab') }}</AppButton>
                    <p v-if="pctTwice" class="mt-1 text-[12.5px] text-bad">{{ t('trade_schemes.plan_form.pct_twice') }}</p>
                </fieldset>
            </template>
            <template v-else>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('trade_schemes.fields.tier')" :error="firstError(errors, 'tier_id')" optional>
                        <select :id="id" v-model="form.tier_id" class="field-input">
                            <option value="">{{ t('trade_schemes.scheme_form.any_tier') }}</option>
                            <option v-for="row in look?.tiers ?? []" :key="row.id" :value="row.id">{{ row.name }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('trade_schemes.fields.territory')" :error="firstError(errors, 'territory_id')" optional>
                        <select :id="id" v-model="form.territory_id" class="field-input">
                            <option value="">{{ t('trade_schemes.scheme_form.any_territory') }}</option>
                            <option v-for="row in look?.territories ?? []" :key="row.id" :value="row.id">{{ row.name }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('trade_schemes.fields.starts_on')" :error="firstError(errors, 'starts_on')">
                        <DateInput :id="id" v-model="form.starts_on" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('trade_schemes.fields.ends_on')" :error="firstError(errors, 'ends_on') || (datesWrong ? t('trade_schemes.scheme_form.dates_wrong') : '')">
                        <DateInput :id="id" v-model="form.ends_on" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('trade_schemes.plan_form.flat_rate')" :error="firstError(errors, 'slabs')" :hint="t('trade_schemes.plan_form.flat_hint')" class="sm:col-span-2">
                        <input :id="id" v-model="form.flat_text" class="field-input w-32" inputmode="decimal" placeholder="%" />
                    </AppField>
                </div>
            </template>

            <AppField v-slot="{ id }" :label="t('trade_schemes.fields.note')" :error="firstError(errors, 'note')" optional>
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="500" />
            </AppField>
            <p v-if="form.by === 'target' && form.slabs.length && !slabProblem(form.slabs[0])" class="text-[12.5px] text-muted">
                {{ t('trade_schemes.plan_form.example', { pct: form.slabs[0].pct, rate: percent(rateOf(form.slabs[0].rate_text)) }) }}
            </p>
            <ul v-if="serverErrors.length" class="rounded-md bg-bad-soft px-3 py-2 text-[13px] text-bad">
                <li v-for="(message, index) in serverErrors" :key="index">{{ message }}</li>
            </ul>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('trade_schemes.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="trade-schemes-plan" :loading="saving" :disabled="!ready">{{ t('trade_schemes.common.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
