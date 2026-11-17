<script setup>
import { computed, reactive, watch } from 'vue';
import { CheckCircle2 } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, DateInput } from '@/ui';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { latinDate } from '../lib';

/**
 * "Taught" with details: the day (today unless changed, never later), a
 * note for colleagues (families never see it) and, when lectures are on,
 * the lecture or homework that taught it. Emits save(body).
 */
const props = defineProps({
    open: Boolean,
    topic: { type: Object, default: null },
    today: { type: String, default: '' },
    links: { type: Object, default: null }, // { available, lectures, homework } or null while loading
    saving: Boolean,
    errors: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['close', 'save']);
const form = reactive({ done_on: '', note: '', link: '' });
watch(() => props.open, (open) => {
    if (!open) return;
    const plan = props.topic?.plan ?? {};
    Object.assign(form, {
        done_on: plan.done_on ?? props.today,
        note: plan.note ?? '',
        link: plan.lecture ? `lecture:${plan.lecture.id}` : plan.homework ? `homework:${plan.homework.id}` : '',
    });
});
const future = computed(() => form.done_on && props.today && latinDate(form.done_on) > props.today);
const err = (field) => props.errors?.[field]?.[0];

function save() {
    if (future.value) return;
    const [kind, id] = form.link ? form.link.split(':') : [null, null];
    emit('save', {
        done_on: latinDate(form.done_on) || null,
        note: form.note.trim() || null,
        lecture_id: kind === 'lecture' ? id : null,
        homework_id: kind === 'homework' ? id : null,
    });
}
</script>

<template>
    <AppDialog :open="open" :icon="CheckCircle2" :title="t('lesson_plans.plan.done_title')" :description="topic?.title ?? ''" @close="emit('close')">
        <form id="lesson-plans-done" class="space-y-4" @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('lesson_plans.fields.done_on')" :error="future ? t('lesson_plans.plan.not_future') : err('done_on')">
                <DateInput :id="id" v-model="form.done_on" not-future />
            </AppField>
            <AppField v-if="links?.available" v-slot="{ id }" :label="t('lesson_plans.fields.link')" :hint="t('lesson_plans.plan.link_hint')" :error="err('lecture_id') ?? err('homework_id')" optional>
                <select :id="id" v-model="form.link" class="field-input">
                    <option value="">{{ t('lesson_plans.plan.no_link') }}</option>
                    <optgroup v-if="links.lectures.length" :label="t('lesson_plans.plan.lectures')">
                        <option v-for="item in links.lectures" :key="item.id" :value="`lecture:${item.id}`">{{ item.title }}<template v-if="item.on"> · {{ formatDate(item.on) }}</template></option>
                    </optgroup>
                    <optgroup v-if="links.homework.length" :label="t('lesson_plans.plan.homework')">
                        <option v-for="item in links.homework" :key="item.id" :value="`homework:${item.id}`">{{ item.title }}<template v-if="item.on"> · {{ formatDate(item.on) }}</template></option>
                    </optgroup>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('lesson_plans.fields.note')" :hint="t('lesson_plans.plan.note_hint')" :error="err('note')" optional>
                <textarea :id="id" v-model="form.note" class="field-input" rows="3" maxlength="1000" />
            </AppField>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('lesson_plans.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="lesson-plans-done" variant="primary" :loading="saving" :disabled="future">{{ t('lesson_plans.plan.mark_done') }}</AppButton>
        </template>
    </AppDialog>
</template>
