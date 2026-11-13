<script setup>
import { reactive, ref, watch } from 'vue';
import { BellRing, Plus, X } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSwitch from '@/components/AppSwitch.vue';
import TranslatedFields from '@/components/TranslatedFields.vue';
import { cleanTexts, textsFor } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { defaultEnd, hm, nextPeriod } from '../lib';

/**
 * Bell times: a name and the periods of a school day (number, name, start,
 * optional end, break or not). Periods are sent whole. A period without an end
 * lasts the default length (a rule).
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    schedule: { type: Object, default: null },
    minutes: { type: Number, default: 45 },
});
const emit = defineEmits(['close', 'saved', 'conflict']);

const form = reactive({ name: textsFor({}), is_active: true, periods: [] });
const errors = ref({});
const busy = ref(false);

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    const schedule = props.schedule;
    form.name = textsFor(schedule?.name);
    form.is_active = schedule?.is_active ?? true;
    form.periods = schedule
        ? schedule.periods.map((period) => ({ id: period.id, number: period.number, name: textsFor(period.name), starts_at: hm(period.starts_at), ends_at: hm(period.ends_at), is_break: !!period.is_break }))
        : [{ ...nextPeriod([], props.minutes), name: textsFor({}) }];
});

function addRow() {
    const next = nextPeriod(form.periods, props.minutes);
    form.periods.push({ ...next, name: textsFor({}) });
}
const removeRow = (index) => form.periods.splice(index, 1);
const hint = (period) => (period.ends_at ? '' : t('timetable.bells.end_hint', { time: defaultEnd(period.starts_at, props.minutes) || '—', minutes: props.minutes }));

async function save() {
    errors.value = {};
    busy.value = true;
    const body = {
        name: cleanTexts(form.name),
        is_active: form.is_active,
        periods: form.periods.map((period) => ({
            ...(period.id ? { id: period.id } : {}), number: Number(period.number), name: cleanTexts(period.name),
            starts_at: period.starts_at, ...(period.ends_at ? { ends_at: period.ends_at } : {}), is_break: period.is_break,
        })),
    };
    try {
        if (props.schedule) body.base_version = props.schedule.version;
        await props.api.saveBells(body, props.schedule?.id ?? null);
        toast.success(t(props.schedule ? 'timetable.bells.changed' : 'timetable.bells.added'));
        emit('saved');
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('timetable.conflict'));
            emit('conflict');
        } else {
            errors.value = error.errors ?? {};
            toast.error(error.message);
        }
    } finally {
        busy.value = false;
    }
}
const rowError = (index, field) => errors.value[`periods.${index}.${field}`]?.[0] ?? errors.value[`periods.${index}.${field}.en`]?.[0] ?? null;
</script>

<template>
    <AppDialog :open="open" size="lg" :icon="BellRing" :title="schedule ? t('timetable.bells.edit_title') : t('timetable.bells.new_title')" :description="t('timetable.bells.dialog_text')" @close="emit('close')">
        <form class="space-y-4" novalidate @submit.prevent="save">
            <TranslatedFields v-model="form.name" :label="t('timetable.fields.name')" required :errors="errors" :maxlength="60" />
            <AppSwitch v-model="form.is_active" :label="t('timetable.bells.active')" show-label />

            <div class="space-y-3">
                <h3 class="text-[13px] font-semibold">{{ t('timetable.bells.periods') }}</h3>
                <div v-for="(period, index) in form.periods" :key="index" class="rounded-lg border border-line p-3">
                    <div class="grid gap-3 sm:grid-cols-3">
                        <AppField v-slot="{ id }" :label="t('timetable.bells.number')" :error="rowError(index, 'number')">
                            <input :id="id" v-model.number="period.number" type="number" min="1" max="20" class="field-input" />
                        </AppField>
                        <AppField v-slot="{ id }" :label="t('timetable.bells.starts')" :error="rowError(index, 'starts_at')">
                            <input :id="id" v-model="period.starts_at" type="time" class="field-input" />
                        </AppField>
                        <AppField v-slot="{ id }" :label="t('timetable.bells.ends')" :hint="hint(period)" :error="rowError(index, 'ends_at')" optional>
                            <input :id="id" v-model="period.ends_at" type="time" class="field-input" />
                        </AppField>
                    </div>
                    <div class="mt-3">
                        <TranslatedFields v-model="period.name" :label="t('timetable.bells.period_name')" required :maxlength="40" :errors="errors" :error-prefix="`periods.${index}.name`" />
                    </div>
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                        <label class="inline-flex items-center gap-2 text-[13px]">
                            <input v-model="period.is_break" type="checkbox" class="size-4 accent-brand" />{{ t('timetable.bells.is_break') }}
                        </label>
                        <AppButton v-if="form.periods.length > 1" size="sm" variant="danger-soft" :icon="X" @click="removeRow(index)">{{ t('timetable.bells.remove_period') }}</AppButton>
                    </div>
                </div>
                <AppButton v-if="form.periods.length < 20" :icon="Plus" @click="addRow">{{ t('timetable.bells.add_period') }}</AppButton>
                <p v-if="errors.periods?.[0]" class="text-[12.5px] text-bad" role="alert">{{ errors.periods[0] }}</p>
            </div>
            <button type="submit" class="sr-only" tabindex="-1">{{ t('core.actions.save') }}</button>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" :loading="busy" @click="save">{{ schedule ? t('timetable.bells.save_change') : t('timetable.bells.save_new') }}</AppButton>
        </template>
    </AppDialog>
</template>
