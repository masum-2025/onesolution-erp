<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { ClipboardList } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, AppSwitch, SkeletonRows, newOpId, toast, wholeNumber } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { onlineExamApi } from '../api';
import { useExamSetup } from '../setup';
import { centiInput, fromLocalInput, marksText, nameOf, toCenti, toLocalInput } from '../lib';
import QuestionPicker from './QuestionPicker.vue';

/**
 * Setting a test (or changing it): the class and its sections, the
 * subject, when it opens and closes, minutes, tries, the pass mark,
 * negative marks, shuffling, and its questions (picked from the bank, or
 * drawn per student by difficulty). Defaults come from the rules. A
 * published test changes only its title, note, instruction, closing time
 * and when answers are shown.
 */
const props = defineProps({
    open: Boolean,
    test: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = onlineExamApi(currentOrganization().id);
const setup = useExamSetup();

const blank = () => ({
    level_id: '', section_ids: [], subject_id: '', title: '', instruction_id: '', note: '', opens_at: '', closes_at: '', minutes: '', max_attempts: '',
    pass_type: 'percent', pass_value: '40', negative_percent: '0', shuffle_questions: true, shuffle_options: true, question_mode: 'fixed',
    draw_easy: '0', draw_medium: '0', draw_hard: '0', marks_each: '1', show_answers: '', questions: [],
});
const form = reactive(blank());
const errors = ref({});
const busy = ref(false);
const loading = ref(false);
let opId = '';

watch(() => props.open, async (open) => {
    if (!open) return;
    errors.value = {};
    opId = newOpId();
    const rules = setup.rules.value;
    Object.assign(form, blank(), {
        minutes: String(rules.default_minutes ?? 30), max_attempts: String(rules.max_attempts_default ?? 1), show_answers: rules.show_answers_after ?? 'after_close',
    });
    if (!props.test) return;
    loading.value = true;
    try {
        const { data: test } = await api.test(props.test.id);
        Object.assign(form, {
            level_id: test.level_id, section_ids: [...test.section_ids], subject_id: test.subject_id, title: test.title, instruction_id: test.instruction_id ?? '', note: test.note ?? '',
            opens_at: toLocalInput(test.opens_at), closes_at: toLocalInput(test.closes_at), minutes: String(test.minutes), max_attempts: String(test.max_attempts),
            pass_type: test.pass_type, pass_value: test.pass_type === 'percent' ? String(test.pass_percent ?? '') : centiInput(test.pass_marks_centi),
            negative_percent: String(test.negative_percent), shuffle_questions: test.shuffle_questions, shuffle_options: test.shuffle_options, question_mode: test.question_mode,
            draw_easy: String(test.draw_easy), draw_medium: String(test.draw_medium), draw_hard: String(test.draw_hard), marks_each: centiInput(test.marks_each_centi) || '1',
            show_answers: test.show_answers, questions: test.questions.map((question) => ({ question_id: question.id, marks_centi: question.test_marks_centi })),
        });
    } catch (error) {
        toast.error(error.message);
        emit('close');
    } finally {
        loading.value = false;
    }
});

const live = computed(() => props.test !== null && props.test.status !== 'draft');
// Classes with sections in the open session that the person sets tests for.
const levels = computed(() => setup.allLevels.value.filter((level) => setup.sections.value.some((section) => section.level_id === level.id) && setup.subjectsFor(level.id).length));
const levelSections = computed(() => setup.sections.value.filter((section) => section.level_id === form.level_id));
// A typed whole number (Bangla digits too) up to max, or null.
const whole = (value, max) => wholeNumber(String(value), { min: 0, max });
const randomCount = computed(() => (whole(form.draw_easy, 200) ?? 0) + (whole(form.draw_medium, 200) ?? 0) + (whole(form.draw_hard, 200) ?? 0));
const fullMarks = computed(() => (form.question_mode === 'random'
    ? randomCount.value * (toCenti(form.marks_each) ?? 0)
    : form.questions.reduce((sum, item) => sum + item.marks_centi, 0)));
const timesBad = computed(() => form.opens_at && form.closes_at && form.closes_at <= form.opens_at);
const ready = computed(() => form.title.trim().length >= 3 && form.opens_at && form.closes_at && !timesBad.value
    && (live.value || (form.section_ids.length && form.subject_id && whole(form.minutes, 600) > 0)));

function toggleSection(id) {
    form.section_ids = form.section_ids.includes(id) ? form.section_ids.filter((at) => at !== id) : [...form.section_ids, id];
}

function body() {
    const always = { title: form.title.trim(), note: form.note.trim() || null, instruction_id: form.instruction_id || null, closes_at: fromLocalInput(form.closes_at), show_answers: form.show_answers };
    if (live.value) return always;
    return {
        ...always,
        section_ids: form.section_ids, subject_id: form.subject_id, opens_at: fromLocalInput(form.opens_at),
        minutes: whole(form.minutes, 600), max_attempts: whole(form.max_attempts, 10) ?? 1, pass_type: form.pass_type,
        pass_percent: form.pass_type === 'percent' ? whole(form.pass_value, 100) : null,
        pass_marks_centi: form.pass_type === 'marks' ? toCenti(form.pass_value) : null,
        negative_percent: whole(form.negative_percent, 100) ?? 0, shuffle_questions: form.shuffle_questions, shuffle_options: form.shuffle_options,
        question_mode: form.question_mode,
        draw_easy: whole(form.draw_easy, 200) ?? 0, draw_medium: whole(form.draw_medium, 200) ?? 0, draw_hard: whole(form.draw_hard, 200) ?? 0,
        marks_each_centi: form.question_mode === 'random' ? toCenti(form.marks_each) : null,
        questions: form.question_mode === 'fixed' ? form.questions : [],
    };
}

async function save() {
    busy.value = true;
    errors.value = {};
    try {
        const { data } = props.test
            ? await api.updateTest(props.test.id, { ...body(), base_version: props.test.version })
            : await api.createTest({ ...body(), op_id: opId });
        toast.success(t('online_exam.tests.saved'));
        emit('saved', data);
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('online_exam.conflict'));
            emit('conflict');
            return;
        }
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
const err = (field) => errors.value[field]?.[0] ?? null;
</script>

<template>
    <AppDialog :open="open" size="lg" :icon="ClipboardList" :title="test ? t('online_exam.tests.edit_title') : t('online_exam.tests.new')" :description="t('online_exam.tests.dialog_text')" @close="emit('close')">
        <SkeletonRows v-if="loading" :rows="4" />
        <p v-else-if="!test && !levels.length" class="rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn">{{ t('online_exam.tests.nothing_to_set') }}</p>
        <form v-else class="grid gap-4 sm:grid-cols-2" @submit.prevent="ready && save()">
            <p v-if="live" class="sm:col-span-2 rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn">{{ t('online_exam.tests.live_note') }}</p>
            <AppField v-slot="{ id }" :label="t('online_exam.fields.class')" :error="err('section_ids')">
                <select :id="id" v-model="form.level_id" class="field-input" :disabled="!!test" required @change="form.section_ids = []; form.subject_id = ''; form.questions = []">
                    <option value="" disabled>{{ t('online_exam.fields.pick') }}</option>
                    <option v-for="level in (test ? setup.allLevels.value : levels)" :key="level.id" :value="level.id">{{ nameOf(level.name) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('online_exam.fields.subject')" :error="err('subject_id')">
                <select :id="id" v-model="form.subject_id" class="field-input" :disabled="live || !form.level_id" required @change="form.questions = []">
                    <option value="" disabled>{{ t('online_exam.fields.pick') }}</option>
                    <option v-for="subject in (test ? setup.subjects.value : setup.subjectsFor(form.level_id))" :key="subject.id" :value="subject.id">{{ nameOf(subject.name) }}</option>
                </select>
            </AppField>
            <fieldset v-if="form.level_id" class="sm:col-span-2" :disabled="live">
                <legend class="mb-2 text-[13px] font-medium text-fg">{{ t('online_exam.tests.sections') }}</legend>
                <div class="flex flex-wrap gap-2">
                    <label v-for="section in levelSections" :key="section.id" class="inline-flex items-center gap-2 rounded-lg border border-line px-3 py-1.5 text-[13px]">
                        <input type="checkbox" class="size-4" :checked="form.section_ids.includes(section.id)" @change="toggleSection(section.id)" />{{ section.name }}
                    </label>
                </div>
            </fieldset>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('online_exam.fields.title')" :error="err('title')">
                <input :id="id" v-model="form.title" class="field-input" maxlength="150" required :placeholder="t('online_exam.tests.title_hint')" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('online_exam.tests.opens_at')" :error="err('opens_at')">
                <input :id="id" v-model="form.opens_at" type="datetime-local" class="field-input tabular" :disabled="live" required />
            </AppField>
            <AppField v-slot="{ id }" :label="t('online_exam.tests.closes_at')" :error="(timesBad ? t('online_exam.tests.closes_before') : null) ?? err('closes_at')">
                <input :id="id" v-model="form.closes_at" type="datetime-local" class="field-input tabular" required />
            </AppField>
            <AppField v-slot="{ id }" :label="t('online_exam.tests.minutes')" :error="err('minutes')">
                <input :id="id" v-model="form.minutes" inputmode="numeric" class="field-input tabular" :disabled="live" required />
            </AppField>
            <AppField v-slot="{ id }" :label="t('online_exam.tests.max_attempts')" :hint="t('online_exam.tests.max_attempts_hint')" :error="err('max_attempts')">
                <input :id="id" v-model="form.max_attempts" inputmode="numeric" class="field-input tabular" :disabled="live" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('online_exam.tests.pass_type')">
                <AppSegmented :id="id" v-model="form.pass_type" block :label="t('online_exam.tests.pass_type')" :options="[{ value: 'percent', label: t('online_exam.tests.pass_percent') }, { value: 'marks', label: t('online_exam.tests.pass_marks') }]" />
            </AppField>
            <AppField v-slot="{ id }" :label="form.pass_type === 'percent' ? t('online_exam.tests.pass_percent_value') : t('online_exam.tests.pass_marks_value')" :error="err('pass_percent') ?? err('pass_marks_centi')">
                <input :id="id" v-model="form.pass_value" inputmode="decimal" class="field-input tabular" :disabled="live" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('online_exam.tests.negative')" :hint="t('online_exam.tests.negative_hint')" :error="err('negative_percent')">
                <input :id="id" v-model="form.negative_percent" inputmode="numeric" class="field-input tabular" :disabled="live" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('online_exam.tests.show_answers')">
                <select :id="id" v-model="form.show_answers" class="field-input">
                    <option v-for="value in ['never', 'after_close', 'immediately']" :key="value" :value="value">{{ t(`online_exam.show_answers.${value}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('online_exam.tests.instruction')" optional>
                <select :id="id" v-model="form.instruction_id" class="field-input">
                    <option value="">{{ t('online_exam.tests.no_instruction') }}</option>
                    <option v-for="item in setup.instructions.value" :key="item.id" :value="item.id">{{ item.title }}</option>
                </select>
            </AppField>
            <div class="sm:col-span-2 flex flex-wrap gap-x-6 gap-y-2">
                <AppSwitch v-model="form.shuffle_questions" :disabled="live" :label="t('online_exam.tests.shuffle_questions')" show-label />
                <AppSwitch v-model="form.shuffle_options" :disabled="live" :label="t('online_exam.tests.shuffle_options')" show-label />
            </div>

            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('online_exam.tests.mode')">
                <AppSegmented :id="id" v-model="form.question_mode" :label="t('online_exam.tests.mode')" :options="[{ value: 'fixed', label: t('online_exam.tests.mode_fixed') }, { value: 'random', label: t('online_exam.tests.mode_random') }]" />
            </AppField>
            <div v-if="form.question_mode === 'fixed'" class="sm:col-span-2">
                <QuestionPicker v-model="form.questions" :level-id="form.level_id" :subject-id="form.subject_id" :disabled="live" />
                <p v-if="err('questions')" class="mt-1 text-[12.5px] text-bad">{{ err('questions') }}</p>
            </div>
            <div v-else class="sm:col-span-2 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <AppField v-for="level in ['easy', 'medium', 'hard']" :key="level" v-slot="{ id }" :label="t(`online_exam.difficulty.${level}`)">
                    <input :id="id" v-model="form[`draw_${level}`]" inputmode="numeric" class="field-input tabular" :disabled="live" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('online_exam.tests.marks_each')" :error="err('draw_easy')">
                    <input :id="id" v-model="form.marks_each" inputmode="decimal" class="field-input tabular" :disabled="live" />
                </AppField>
                <p class="col-span-2 text-[12.5px] text-muted sm:col-span-4">{{ t('online_exam.tests.random_hint') }}</p>
            </div>
            <p class="sm:col-span-2 text-[13px] font-medium text-fg">{{ t('online_exam.tests.full_marks', { marks: marksText(fullMarks) }) }}</p>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('online_exam.tests.note')" optional>
                <textarea :id="id" v-model="form.note" class="field-input min-h-16" maxlength="5000" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton v-if="test || levels.length" variant="primary" :loading="busy" :disabled="!ready || loading" @click="save">{{ test ? t('core.actions.save') : t('online_exam.tests.save_draft') }}</AppButton>
        </template>
    </AppDialog>
</template>
