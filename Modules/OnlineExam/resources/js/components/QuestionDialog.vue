<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { CircleHelp, ImagePlus, Plus, Trash2, X } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, AppSwitch, newOpId, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { onlineExamApi } from '../api';
import { useExamSetup } from '../setup';
import { centiInput, nameOf, toCenti } from '../lib';

/**
 * Writing or changing a question: class and subject (ones the person
 * teaches), type, difficulty, the question, marks, and by type the
 * options (one or more right), true or false, or the accepted answers.
 * A picture is added once the question is saved. A question a test uses
 * keeps what it asks; only switching it off, difficulty and explanation change.
 */
const props = defineProps({
    open: Boolean,
    question: { type: Object, default: null },
    start: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['close', 'saved', 'changed', 'conflict']);
const api = onlineExamApi(currentOrganization().id);
const setup = useExamSetup();

const TYPES = ['single', 'multi', 'true_false', 'fill_blank', 'short'];
const form = reactive({ level_id: '', subject_id: '', type: 'single', difficulty: 'easy', body: '', marks: '1', options: [], correct_value: true, accepted: [''], explanation: '', is_active: true });
const errors = ref({});
const busy = ref(false);
const saved = ref(null);
let opId = '';

const blankOptions = () => [{ body: '', is_correct: true }, { body: '', is_correct: false }, { body: '', is_correct: false }, { body: '', is_correct: false }];

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    opId = newOpId();
    const q = props.question;
    saved.value = q;
    Object.assign(form, q
        ? {
            level_id: q.level_id, subject_id: q.subject_id, type: q.type, difficulty: q.difficulty, body: q.body, marks: centiInput(q.marks_centi),
            options: q.options.map((option) => ({ body: option.body, is_correct: option.is_correct })), correct_value: q.correct_value ?? true,
            accepted: q.accepted?.length ? [...q.accepted] : [''], explanation: q.explanation ?? '', is_active: q.is_active,
        }
        : { level_id: props.start.level_id ?? '', subject_id: props.start.subject_id ?? '', type: 'single', difficulty: 'easy', body: '', marks: '1', options: blankOptions(), correct_value: true, accepted: [''], explanation: '', is_active: true });
});

const current = computed(() => props.question ?? saved.value);
const locked = computed(() => current.value?.used === true);
const choice = computed(() => form.type === 'single' || form.type === 'multi');
const marksCenti = computed(() => toCenti(form.marks));
const filledOptions = computed(() => form.options.filter((option) => option.body.trim() !== ''));
const optionsProblem = computed(() => {
    if (!choice.value) return null;
    const right = filledOptions.value.filter((option) => option.is_correct).length;
    if (filledOptions.value.length < 2) return t('online_exam.questions.need_two');
    if (form.type === 'single' && right !== 1) return t('online_exam.questions.need_one_right');
    if (form.type === 'multi' && right < 1) return t('online_exam.questions.need_right');
    return null;
});
const ready = computed(() => form.level_id && form.subject_id && form.body.trim() !== '' && marksCenti.value > 0 && !optionsProblem.value
    && (form.type !== 'fill_blank' || form.accepted.some((answer) => answer.trim() !== '')));

function markRight(index) {
    if (form.type === 'single') form.options.forEach((option, at) => { option.is_correct = at === index; });
    else form.options[index].is_correct = !form.options[index].is_correct;
}

async function save() {
    busy.value = true;
    errors.value = {};
    const content = {
        type: form.type, body: form.body.trim(), marks_centi: marksCenti.value,
        ...(choice.value ? { options: filledOptions.value.map((option) => ({ body: option.body.trim(), is_correct: option.is_correct })) } : {}),
        ...(form.type === 'true_false' ? { correct_value: form.correct_value } : {}),
        ...(form.type === 'fill_blank' ? { accepted: form.accepted.map((answer) => answer.trim()).filter(Boolean) } : {}),
    };
    const body = { difficulty: form.difficulty, explanation: form.explanation.trim() || null, is_active: form.is_active, ...(locked.value ? {} : content) };
    try {
        // Saved once already (a picture was added after): later saves change it.
        const { data } = current.value
            ? await api.updateQuestion(current.value.id, { ...body, base_version: current.value.version })
            : await api.createQuestion({ ...body, level_id: form.level_id, subject_id: form.subject_id, op_id: opId });
        toast.success(t('online_exam.questions.saved'));
        saved.value = data;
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

// The picture: on a saved question only (size checked here, content on the server).
const picker = ref(null);
async function picked(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file || !saved.value) return;
    if (file.size > (setup.rules.value.image_max_kb ?? 2048) * 1024) {
        toast.error(t('online_exam.questions.image_too_big', { kb: setup.rules.value.image_max_kb ?? 2048 }));
        return;
    }
    try {
        const { data } = await api.setImage(saved.value.id, file);
        saved.value = data;
        toast.success(t('online_exam.questions.image_added'));
        emit('changed', data);
    } catch (error) {
        toast.error(error.message);
    }
}
async function dropImage() {
    try {
        const { data } = await api.removeImage(saved.value.id);
        saved.value = data;
        emit('changed', data);
    } catch (error) {
        toast.error(error.message);
    }
}
</script>

<template>
    <AppDialog :open="open" size="lg" :icon="CircleHelp" :title="question ? t('online_exam.questions.edit_title') : t('online_exam.questions.new')" :description="t('online_exam.questions.dialog_text')" @close="emit('close')">
        <p v-if="locked" class="mb-4 rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn">{{ t('online_exam.questions.locked') }}</p>
        <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="ready && save()">
            <AppField v-slot="{ id }" :label="t('online_exam.fields.class')" :error="errors.level_id?.[0] ?? null">
                <select :id="id" v-model="form.level_id" class="field-input" :disabled="!!question" required @change="form.subject_id = ''">
                    <option value="" disabled>{{ t('online_exam.fields.pick') }}</option>
                    <option v-for="level in (question ? setup.allLevels.value : setup.levels.value)" :key="level.id" :value="level.id">{{ nameOf(level.name) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('online_exam.fields.subject')" :error="errors.subject_id?.[0] ?? null">
                <select :id="id" v-model="form.subject_id" class="field-input" :disabled="!!question || !form.level_id" required>
                    <option value="" disabled>{{ t('online_exam.fields.pick') }}</option>
                    <option v-for="subject in (question ? setup.subjects.value : setup.subjectsFor(form.level_id))" :key="subject.id" :value="subject.id">{{ nameOf(subject.name) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('online_exam.questions.type')">
                <select :id="id" v-model="form.type" class="field-input" :disabled="locked">
                    <option v-for="type in TYPES" :key="type" :value="type">{{ t(`online_exam.types.${type}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('online_exam.questions.body')" :error="errors.body?.[0] ?? null">
                <textarea :id="id" v-model="form.body" class="field-input min-h-24" maxlength="5000" required :disabled="locked" :placeholder="t(`online_exam.questions.body_hint.${form.type}`)" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('online_exam.questions.difficulty')">
                <AppSegmented :id="id" v-model="form.difficulty" block :label="t('online_exam.questions.difficulty')" :options="['easy', 'medium', 'hard'].map((value) => ({ value, label: t(`online_exam.difficulty.${value}`) }))" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('online_exam.questions.marks')" :error="(form.marks && !marksCenti ? t('online_exam.questions.marks_bad') : null) ?? errors.marks_centi?.[0] ?? null">
                <input :id="id" v-model="form.marks" inputmode="decimal" class="field-input tabular" required :disabled="locked" />
            </AppField>

            <fieldset v-if="choice" class="sm:col-span-2" :disabled="locked">
                <legend class="mb-2 text-[13px] font-medium text-fg">{{ t(form.type === 'single' ? 'online_exam.questions.options_single' : 'online_exam.questions.options_multi') }}</legend>
                <div class="space-y-2">
                    <div v-for="(option, index) in form.options" :key="index" class="flex items-center gap-2">
                        <input :type="form.type === 'single' ? 'radio' : 'checkbox'" :checked="option.is_correct" class="size-4 shrink-0" :aria-label="t('online_exam.questions.right_option', { n: index + 1 })" @change="markRight(index)" />
                        <input v-model="option.body" class="field-input" maxlength="500" :placeholder="t('online_exam.questions.option_n', { n: index + 1 })" />
                        <button v-if="form.options.length > 2" type="button" class="rounded-lg p-1.5 text-muted hover:text-bad" :aria-label="t('online_exam.questions.remove_option')" @click="form.options.splice(index, 1)"><X class="size-4" aria-hidden="true" /></button>
                    </div>
                </div>
                <AppButton v-if="form.options.length < 6" class="mt-2" size="sm" variant="ghost" :icon="Plus" @click="form.options.push({ body: '', is_correct: false })">{{ t('online_exam.questions.add_option') }}</AppButton>
                <p v-if="optionsProblem" class="mt-1 text-[12.5px] text-warn">{{ optionsProblem }}</p>
                <p v-else-if="errors.options" class="mt-1 text-[12.5px] text-bad">{{ errors.options[0] }}</p>
            </fieldset>

            <AppField v-if="form.type === 'true_false'" v-slot="{ id }" class="sm:col-span-2" :label="t('online_exam.questions.correct_value')">
                <AppSegmented :id="id" v-model="form.correct_value" :label="t('online_exam.questions.correct_value')" :options="[{ value: true, label: t('online_exam.answer.true') }, { value: false, label: t('online_exam.answer.false') }]" />
            </AppField>

            <fieldset v-if="form.type === 'fill_blank'" class="sm:col-span-2" :disabled="locked">
                <legend class="mb-1 text-[13px] font-medium text-fg">{{ t('online_exam.questions.accepted') }}</legend>
                <p class="mb-2 text-[12.5px] text-muted">{{ t('online_exam.questions.accepted_hint') }}</p>
                <div class="space-y-2">
                    <div v-for="(answer, index) in form.accepted" :key="index" class="flex items-center gap-2">
                        <input v-model="form.accepted[index]" class="field-input" maxlength="200" :aria-label="t('online_exam.questions.accepted_n', { n: index + 1 })" />
                        <button v-if="form.accepted.length > 1" type="button" class="rounded-lg p-1.5 text-muted hover:text-bad" :aria-label="t('online_exam.questions.remove_option')" @click="form.accepted.splice(index, 1)"><X class="size-4" aria-hidden="true" /></button>
                    </div>
                </div>
                <AppButton v-if="form.accepted.length < 10" class="mt-2" size="sm" variant="ghost" :icon="Plus" @click="form.accepted.push('')">{{ t('online_exam.questions.add_accepted') }}</AppButton>
                <p v-if="errors.accepted" class="mt-1 text-[12.5px] text-bad">{{ errors.accepted[0] }}</p>
            </fieldset>
            <p v-if="form.type === 'short'" class="sm:col-span-2 rounded-xl bg-subtle px-4 py-3 text-[13px] text-fg-2">{{ t('online_exam.questions.short_note') }}</p>

            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('online_exam.questions.explanation')" :hint="t('online_exam.questions.explanation_hint')" optional>
                <textarea :id="id" v-model="form.explanation" class="field-input min-h-16" maxlength="5000" />
            </AppField>
            <AppSwitch v-model="form.is_active" class="sm:col-span-2" :label="t('online_exam.questions.active')" show-label />

            <div v-if="saved" class="sm:col-span-2 flex flex-wrap items-center gap-3 rounded-xl bg-subtle p-3">
                <img v-if="saved.image_url" :src="saved.image_url" :alt="t('online_exam.questions.image')" class="max-h-28 rounded-lg" />
                <AppButton v-if="!locked" size="sm" :icon="ImagePlus" @click="picker?.click()">{{ saved.image_url ? t('online_exam.questions.change_image') : t('online_exam.questions.add_image') }}</AppButton>
                <AppButton v-if="saved.image_url && !locked" size="sm" variant="danger-soft" :icon="Trash2" @click="dropImage">{{ t('online_exam.questions.remove_image') }}</AppButton>
                <input ref="picker" type="file" class="sr-only" tabindex="-1" accept=".jpg,.jpeg,.png,.webp" @change="picked" />
            </div>
            <p v-else class="sm:col-span-2 text-[12.5px] text-muted">{{ t('online_exam.questions.image_after_save') }}</p>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ saved && !question ? t('core.actions.close') : t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ t('core.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
