<script setup>
import { computed, reactive, ref } from 'vue';
import { CalendarOff, Gauge, PackagePlus, Pencil, Plus, Settings2, Trash2, TrendingUp } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, AppSwitch, CountInput, DateInput, PageFrame, TranslatedFields, confirmAction, latinDigits, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { i18n, t } from '@/lib/i18n';
import { planningApi } from '../api';
import { bpToPercent, day, DAY_KINDS, firstError, percentToBp, statusTone } from '../lib';

/**
 * Planning setup: each line's capacity from a day on (people, minutes a
 * day, efficiency; a line without one works by the factory's shift and
 * target), calendar days (closed, short, overtime; for the whole unit or
 * one line), and learning curves (from a ready-made list, changed here,
 * switched off, never removed). Weekly days off and the other numbers are
 * rules in the settings.
 */
const pp = planningApi(currentOrganization().id);
const manages = can('production_planning.manage');
const setup = useResource(() => pp.setup());
const presets = useResource(() => pp.presets());
const calendar = useResource(() => pp.calendar());
const lookups = useResource(() => pp.lookups());
const lines = computed(() => setup.data.value?.data?.lines ?? []);
const curves = computed(() => setup.data.value?.data?.curves ?? []);
const days = computed(() => calendar.data.value?.data ?? []);
const rules = computed(() => lookups.data.value?.data?.rules ?? null);
const lineCode = (id) => lines.value.find((line) => line.id === id)?.code ?? '';
const busy = ref(null);
const errors = ref({});

const presetName = (preset) => preset.name[i18n.locale] ?? preset.name.en;
const presetText = (preset) => preset.description[i18n.locale] ?? preset.description.en;
async function apply(preset) {
    const confirmed = await confirmAction({ title: t('production_planning.setup.confirm_title', { name: presetName(preset) }), message: t('production_planning.setup.confirm_text'), confirmLabel: t('production_planning.setup.apply') });
    if (!confirmed) return;
    busy.value = preset.key;
    try {
        const { data } = await pp.applyPreset(preset.key);
        toast.success(t('production_planning.setup.applied', { count: data.curves }));
        setup.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

async function run(key, call, done) {
    busy.value = key;
    errors.value = {};
    try {
        await call();
        toast.success(t('production_planning.common.saved'));
        done?.();
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

// A learning curve, new or changed: steps typed as "50, 70, 85, 100".
const curveDialog = ref(null);
const curveForm = reactive({ code: '', name: {}, steps: '', sort_order: 0, is_active: true });
function openCurve(curve = null) {
    Object.assign(curveForm, { code: curve?.code ?? '', name: { ...(curve?.names ?? {}) }, steps: (curve?.steps ?? [50, 75, 100]).join(', '), sort_order: curve?.sort_order ?? 0, is_active: curve?.is_active ?? true });
    errors.value = {};
    curveDialog.value = { curve };
}
const parsedSteps = computed(() => latinDigits(curveForm.steps).split(/[^0-9]+/).filter(Boolean).map(Number));
function saveCurve() {
    const curve = curveDialog.value.curve;
    const body = { code: curveForm.code.trim(), name: curveForm.name, steps: parsedSteps.value, sort_order: curveForm.sort_order ?? 0, is_active: curveForm.is_active };
    run('curve', () => (curve ? pp.updateCurve(curve.id, { ...body, base_version: curve.version }) : pp.createCurve(body)), () => {
        curveDialog.value = null;
        setup.reload();
    });
}

// A capacity row of a line, new or changed; efficiency typed in percent.
const capacityDialog = ref(null);
const capacityForm = reactive({ line_id: '', effective_from: '', operators: 1, minutes_per_day: 480, efficiency: '60', note: '' });
function openCapacity(line, row = null) {
    Object.assign(capacityForm, {
        line_id: line.id, effective_from: row?.effective_from ?? lookups.data.value?.data?.today ?? '', operators: row?.operators ?? (line.machines || 1),
        minutes_per_day: row?.minutes_per_day ?? rules.value?.shift_minutes ?? 480, efficiency: bpToPercent(row?.efficiency_bp ?? rules.value?.target_efficiency_bp ?? 6000), note: row?.note ?? '',
    });
    errors.value = {};
    capacityDialog.value = { line, row };
}
function saveCapacity() {
    const { row } = capacityDialog.value;
    const efficiency = percentToBp(capacityForm.efficiency, { max: 15000 });
    if (efficiency === null) {
        errors.value = { efficiency_bp: [t('production_planning.setup.efficiency_invalid')] };
        return;
    }
    const body = { effective_from: capacityForm.effective_from, operators: capacityForm.operators, minutes_per_day: capacityForm.minutes_per_day, efficiency_bp: efficiency, note: capacityForm.note.trim() || null };
    run('capacity', () => (row ? pp.updateCapacity(row.id, { ...body, base_version: row.version }) : pp.createCapacity({ ...body, line_id: capacityForm.line_id })), () => {
        capacityDialog.value = null;
        setup.reload();
    });
}
async function removeCapacity(line, row) {
    const confirmed = await confirmAction({ title: t('production_planning.setup.remove_capacity_title'), message: t('production_planning.setup.remove_capacity_text', { line: line.code, date: day(row.effective_from) }), confirmLabel: t('production_planning.setup.remove'), danger: true });
    if (!confirmed) return;
    run(`remove-${row.id}`, () => pp.removeCapacity(row.id, { base_version: row.version }), () => setup.reload());
}

// A calendar day, for the whole unit or one line.
const dayDialog = ref(null);
const dayForm = reactive({ line_id: '', day: '', kind: 'closed', minutes: 240, note: '' });
function openDay(entry = null) {
    Object.assign(dayForm, { line_id: entry?.line_id ?? '', day: entry?.day ?? lookups.data.value?.data?.today ?? '', kind: entry?.kind ?? 'closed', minutes: entry?.minutes ?? 240, note: entry?.note ?? '' });
    errors.value = {};
    dayDialog.value = { entry };
}
function saveDay() {
    const { entry } = dayDialog.value;
    const body = { day: dayForm.day, kind: dayForm.kind, minutes: dayForm.kind === 'closed' ? null : dayForm.minutes, note: dayForm.note.trim() || null };
    run('day', () => (entry ? pp.updateDay(entry.id, { ...body, base_version: entry.version }) : pp.createDay({ ...body, line_id: dayForm.line_id || null })), () => {
        dayDialog.value = null;
        calendar.reload();
    });
}
async function removeDay(entry) {
    const confirmed = await confirmAction({ title: t('production_planning.setup.remove_day_title'), message: t('production_planning.setup.remove_day_text', { date: day(entry.day) }), confirmLabel: t('production_planning.setup.remove'), danger: true });
    if (!confirmed) return;
    run(`remove-${entry.id}`, () => pp.removeDay(entry.id, { base_version: entry.version }), () => calendar.reload());
}
</script>

<template>
    <PageFrame guide="production_planning.guide.setup" :guide-settings="{ name: 'module-settings', params: { module: 'production_planning' } }" :title="t('production_planning.setup.title')" :description="t('production_planning.setup.text')" width="lg" :resource="setup">
        <template #actions>
            <AppButton variant="secondary" :icon="Settings2" :to="{ name: 'module-settings', params: { module: 'production_planning' } }">{{ t('production_planning.setup.rules') }}</AppButton>
        </template>

        <!-- Lines and their capacity. -->
        <section class="card mb-5">
            <h2 class="flex items-center gap-2 border-b border-line px-5 py-3 text-[14.5px] font-semibold"><Gauge class="size-4" aria-hidden="true" />{{ t('production_planning.setup.lines') }}</h2>
            <p v-if="rules" class="border-b border-line px-5 py-2 text-[12.5px] text-muted">
                {{ t('production_planning.setup.default_capacity', { minutes: rules.shift_minutes, efficiency: bpToPercent(rules.target_efficiency_bp) }) }}
            </p>
            <p v-if="!lines.length" class="px-5 py-4 text-[13px] text-muted">{{ t('production_planning.setup.no_lines') }}</p>
            <ul v-else class="divide-y divide-line">
                <li v-for="line in lines" :key="line.id" class="px-5 py-3" :class="line.is_active ? '' : 'opacity-60'">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ line.code }} · {{ line.name }}</span>
                            <span class="block text-[12.5px] text-muted">{{ t('production_planning.setup.machines', { count: line.machines }) }}</span>
                        </span>
                        <AppBadge v-if="!line.is_active" tone="neutral">{{ t('production_planning.setup.off') }}</AppBadge>
                        <AppButton v-if="manages" size="sm" variant="secondary" :icon="Plus" @click="openCapacity(line)">{{ t('production_planning.setup.add_capacity') }}</AppButton>
                    </div>
                    <p v-if="!line.capacities.length" class="mt-1 text-[12.5px] text-muted">{{ t('production_planning.setup.uses_default') }}</p>
                    <ul v-else class="mt-2 space-y-1">
                        <li v-for="row in line.capacities" :key="row.id" class="flex flex-wrap items-center gap-2 rounded-md bg-surface-2 px-3 py-2 text-[13px]">
                            <span class="flex-1">
                                {{ t('production_planning.setup.capacity_row', { date: day(row.effective_from), operators: row.operators, minutes: row.minutes_per_day, efficiency: bpToPercent(row.efficiency_bp) }) }}
                                <template v-if="row.note"> · <span class="text-muted">{{ row.note }}</span></template>
                            </span>
                            <AppButton v-if="manages" size="icon-sm" variant="ghost" :icon="Pencil" :aria-label="t('production_planning.common.edit')" @click="openCapacity(line, row)" />
                            <AppButton v-if="manages" size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('production_planning.setup.remove')" :loading="busy === `remove-${row.id}`" @click="removeCapacity(line, row)" />
                        </li>
                    </ul>
                </li>
            </ul>
        </section>

        <!-- Calendar days. -->
        <section class="card mb-5">
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <h2 class="flex flex-1 items-center gap-2 text-[14.5px] font-semibold"><CalendarOff class="size-4" aria-hidden="true" />{{ t('production_planning.setup.calendar') }}</h2>
                <AppButton v-if="manages" size="sm" variant="secondary" :icon="Plus" @click="openDay()">{{ t('production_planning.setup.add_day') }}</AppButton>
            </div>
            <p v-if="rules" class="border-b border-line px-5 py-2 text-[12.5px] text-muted">
                {{ t('production_planning.setup.week_off', { days: rules.week_off_days.map((n) => t(`production_planning.weekdays.${n}`)).join(', ') || t('production_planning.setup.none') }) }}
            </p>
            <p v-if="!days.length" class="px-5 py-4 text-[13px] text-muted">{{ t('production_planning.setup.no_days') }}</p>
            <ul v-else class="divide-y divide-line">
                <li v-for="entry in days" :key="entry.id" class="flex flex-wrap items-center gap-3 px-5 py-3">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[14px] font-medium">{{ day(entry.day, 'full') }}</span>
                        <span class="block text-[12.5px] text-muted">
                            {{ entry.line_id ? t('production_planning.setup.for_line', { line: lineCode(entry.line_id) }) : t('production_planning.setup.for_unit') }}
                            <template v-if="entry.minutes"> · {{ t('production_planning.setup.minutes', { count: entry.minutes }) }}</template>
                            <template v-if="entry.note"> · {{ entry.note }}</template>
                        </span>
                    </span>
                    <AppBadge :tone="statusTone(entry.kind)" dot>{{ t(`production_planning.day_kinds.${entry.kind}`) }}</AppBadge>
                    <AppButton v-if="manages" size="icon-sm" variant="ghost" :icon="Pencil" :aria-label="t('production_planning.common.edit')" @click="openDay(entry)" />
                    <AppButton v-if="manages" size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('production_planning.setup.remove')" :loading="busy === `remove-${entry.id}`" @click="removeDay(entry)" />
                </li>
            </ul>
        </section>

        <!-- Learning curves and the ready-made lists. -->
        <section class="card mb-5">
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <h2 class="flex flex-1 items-center gap-2 text-[14.5px] font-semibold"><TrendingUp class="size-4" aria-hidden="true" />{{ t('production_planning.setup.curves') }}</h2>
                <AppButton v-if="manages" size="sm" variant="secondary" :icon="Plus" @click="openCurve()">{{ t('production_planning.setup.add_curve') }}</AppButton>
            </div>
            <p v-if="!curves.length" class="px-5 py-4 text-[13px] text-muted">{{ t('production_planning.setup.no_curves') }}</p>
            <ul v-else class="divide-y divide-line">
                <li v-for="curve in curves" :key="curve.id" class="flex flex-wrap items-center gap-3 px-5 py-3" :class="curve.is_active ? '' : 'opacity-60'">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[14px] font-medium">{{ curve.name }}</span>
                        <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ curve.code }}</span> · <span dir="ltr">{{ curve.steps.join(' → ') }}%</span></span>
                    </span>
                    <AppBadge v-if="!curve.is_active" tone="neutral">{{ t('production_planning.setup.off') }}</AppBadge>
                    <AppButton v-if="manages" size="sm" variant="ghost" :icon="Pencil" @click="openCurve(curve)">{{ t('production_planning.common.edit') }}</AppButton>
                </li>
            </ul>
        </section>
        <section v-if="manages" class="card mb-5">
            <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('production_planning.setup.presets') }}</h2>
            <ul class="divide-y divide-line">
                <li v-for="preset in presets.data.value?.data ?? []" :key="preset.key" class="flex flex-wrap items-center gap-3 px-5 py-3">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[14px] font-medium">{{ presetName(preset) }}</span>
                        <span class="block text-[12.5px] text-muted">{{ presetText(preset) }}</span>
                    </span>
                    <AppButton size="sm" variant="secondary" :icon="PackagePlus" :loading="busy === preset.key" @click="apply(preset)">{{ t('production_planning.setup.apply') }}</AppButton>
                </li>
            </ul>
        </section>

        <AppDialog :open="!!curveDialog" :title="t('production_planning.setup.curve_dialog')" :icon="TrendingUp" @close="curveDialog = null">
            <form id="production-planning-curve" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="saveCurve">
                <AppField v-slot="{ id }" :label="t('production_planning.fields.code')" :error="firstError(errors, 'code')" :hint="t('production_planning.setup.code_hint')">
                    <input :id="id" v-model="curveForm.code" class="field-input font-mono" maxlength="30" dir="ltr" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('production_planning.fields.steps')" :error="firstError(errors, 'steps', 'steps.0')" :hint="t('production_planning.setup.steps_hint')">
                    <input :id="id" v-model="curveForm.steps" class="field-input tabular" dir="ltr" maxlength="150" />
                </AppField>
                <div class="sm:col-span-2">
                    <TranslatedFields v-model="curveForm.name" :label="t('production_planning.fields.name')" required :maxlength="80" :errors="errors" />
                </div>
                <AppField v-slot="{ id }" :label="t('production_planning.setup.order')" :error="firstError(errors, 'sort_order')" optional>
                    <CountInput :id="id" v-model="curveForm.sort_order" :min="0" :max="9999" class="field-input tabular" />
                </AppField>
                <div class="flex items-center">
                    <AppSwitch v-model="curveForm.is_active" :label="t('production_planning.setup.active')" />
                </div>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="curveDialog = null">{{ t('production_planning.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="production-planning-curve" :loading="busy === 'curve'">{{ t('production_planning.common.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="!!capacityDialog" :title="t('production_planning.setup.capacity_dialog', { line: capacityDialog?.line.code ?? '' })" :description="t('production_planning.setup.capacity_dialog_text')" :icon="Gauge" @close="capacityDialog = null">
            <form id="production-planning-capacity" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="saveCapacity">
                <AppField v-slot="{ id }" :label="t('production_planning.fields.effective_from')" :error="firstError(errors, 'effective_from')">
                    <DateInput :id="id" v-model="capacityForm.effective_from" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('production_planning.fields.operators')" :error="firstError(errors, 'operators')">
                    <CountInput :id="id" v-model="capacityForm.operators" :min="1" :max="5000" class="field-input tabular" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('production_planning.fields.minutes_per_day')" :error="firstError(errors, 'minutes_per_day')">
                    <CountInput :id="id" v-model="capacityForm.minutes_per_day" :min="1" :max="1440" class="field-input tabular" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('production_planning.fields.efficiency')" :error="firstError(errors, 'efficiency_bp')" :hint="t('production_planning.setup.efficiency_hint')">
                    <input :id="id" v-model="capacityForm.efficiency" class="field-input tabular" inputmode="decimal" dir="ltr" maxlength="6" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('production_planning.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                    <input :id="id" v-model="capacityForm.note" class="field-input" maxlength="300" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="capacityDialog = null">{{ t('production_planning.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="production-planning-capacity" :loading="busy === 'capacity'">{{ t('production_planning.common.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="!!dayDialog" :title="t('production_planning.setup.day_dialog')" :description="t('production_planning.setup.day_dialog_text')" :icon="CalendarOff" @close="dayDialog = null">
            <form id="production-planning-day" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="saveDay">
                <AppField v-slot="{ id }" :label="t('production_planning.fields.day')" :error="firstError(errors, 'day')">
                    <DateInput :id="id" v-model="dayForm.day" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('production_planning.fields.line')" :error="firstError(errors, 'line_id')">
                    <select :id="id" v-model="dayForm.line_id" class="field-input" :disabled="!!dayDialog?.entry">
                        <option value="">{{ t('production_planning.setup.for_unit') }}</option>
                        <option v-for="line in lines" :key="line.id" :value="line.id">{{ line.code }} · {{ line.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('production_planning.fields.kind')" :error="firstError(errors, 'kind')">
                    <select :id="id" v-model="dayForm.kind" class="field-input">
                        <option v-for="kind in DAY_KINDS" :key="kind" :value="kind">{{ t(`production_planning.day_kinds.${kind}`) }}</option>
                    </select>
                </AppField>
                <AppField v-if="dayForm.kind !== 'closed'" v-slot="{ id }" :label="t('production_planning.fields.minutes')" :error="firstError(errors, 'minutes')" :hint="t('production_planning.setup.minutes_hint')">
                    <CountInput :id="id" v-model="dayForm.minutes" :min="1" :max="1440" class="field-input tabular" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('production_planning.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                    <input :id="id" v-model="dayForm.note" class="field-input" maxlength="300" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="dayDialog = null">{{ t('production_planning.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="production-planning-day" :loading="busy === 'day'">{{ t('production_planning.common.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
