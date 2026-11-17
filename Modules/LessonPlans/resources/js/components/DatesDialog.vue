<script setup>
import { computed, reactive, watch } from 'vue';
import { CalendarRange } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, DateInput } from '@/ui';
import { t } from '@/lib/i18n';
import { latinDate } from '../lib';

/**
 * A topic's planned days in this section: from and to (one day: leave "to"
 * empty). Clearing both removes the plan. Emits save({ planned_start, planned_end }).
 */
const props = defineProps({
    open: Boolean,
    topic: { type: Object, default: null },
    saving: Boolean,
    errors: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['close', 'save']);
const form = reactive({ start: '', end: '' });
watch(() => props.open, (open) => {
    if (open) Object.assign(form, { start: props.topic?.plan?.planned_start ?? '', end: props.topic?.plan?.planned_end ?? '' });
});
const backwards = computed(() => form.start && form.end && latinDate(form.end) < latinDate(form.start));
const err = (field) => props.errors?.[field]?.[0];

function save(clear = false) {
    if (!clear && backwards.value) return;
    emit('save', clear ? { planned_start: null, planned_end: null } : { planned_start: latinDate(form.start) || null, planned_end: latinDate(form.end) || null });
}
</script>

<template>
    <AppDialog :open="open" :icon="CalendarRange" :title="t('lesson_plans.plan.dates_title')" :description="topic?.title ?? ''" @close="emit('close')">
        <form id="lesson-plans-dates" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save()">
            <AppField v-slot="{ id }" :label="t('lesson_plans.fields.planned_start')" :error="err('planned_start')">
                <DateInput :id="id" v-model="form.start" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('lesson_plans.fields.planned_end')" :hint="t('lesson_plans.plan.end_hint')" :error="backwards ? t('lesson_plans.plan.end_before_start') : err('planned_end')" optional>
                <DateInput :id="id" v-model="form.end" :min="form.start" />
            </AppField>
        </form>
        <template #footer>
            <AppButton v-if="topic?.plan?.planned_start" variant="ghost" :disabled="saving" @click="save(true)">{{ t('lesson_plans.plan.clear_dates') }}</AppButton>
            <AppButton @click="emit('close')">{{ t('lesson_plans.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="lesson-plans-dates" variant="primary" :loading="saving" :disabled="!form.start || backwards">{{ t('lesson_plans.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
