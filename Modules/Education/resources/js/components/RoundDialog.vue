<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { CalendarPlus, Plus, Trash2 } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSwitch, CountInput, DateInput, MoneyInput, TranslatedFields, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { educationApi } from '../api';
import { useEducationSetup } from '../setup';

/**
 * EDU-3b: a new admission round (made as a draft) or a change to one: the
 * campus, program, class and session; the dates people may apply between;
 * seats (empty: no limit); the application fee (0: none); the test date;
 * whether a photo is needed; the papers asked for (a short key each, a name
 * per language, needed or not) and words shown above the website form.
 */
const props = defineProps({
    open: Boolean,
    round: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved', 'conflict']);

const org = currentOrganization();
const education = educationApi(org.id);
const setup = useEducationSetup();
const editing = computed(() => props.round !== null);
const currency = computed(() => props.round?.currency ?? setup.data.value?.currency ?? null);

const form = reactive({});
const errors = ref({});
const saving = ref(false);
const feeInvalid = ref(false);

watch(
    () => props.open,
    (open) => {
        if (!open) return;
        const round = props.round;
        const programs = (setup.data.value?.programs ?? []).filter((program) => program.is_active);
        const campuses = setup.data.value?.campuses ?? [];
        Object.assign(form, {
            unit_id: round?.unit_id ?? (campuses.length === 1 ? campuses[0].id : (campuses.find((campus) => campus.type === 'branch')?.id ?? campuses[0]?.id ?? '')),
            program_id: round?.program_id ?? (programs.length === 1 ? programs[0].id : ''),
            level_id: round?.level_id ?? '',
            session_id: round?.session_id ?? '',
            name: { ...(round?.name ?? {}) },
            opens_on: round?.opens_on ?? '',
            closes_on: round?.closes_on ?? '',
            seats: round?.seats ?? null,
            fee_minor: round?.fee_minor ?? 0,
            test_on: round?.test_on ?? '',
            photo_required: round?.photo_required ?? true,
            instructions: { ...(round?.instructions ?? {}) },
            documents: (round?.documents ?? []).map((paper) => ({ key: paper.key, name: { ...paper.name }, required: Boolean(paper.required) })),
        });
        errors.value = {};
    },
    { immediate: true },
);

const levels = computed(() => (form.program_id ? setup.levelsOf(form.program_id).filter((level) => level.is_active) : []));
const sessions = computed(() => (form.program_id ? setup.sessionsOf(form.program_id).filter((session) => session.status !== 'closed') : []));
const levelWord = computed(() => setup.levelWord(form.program_id, t('education.word.level')));
watch(() => form.program_id, () => {
    if (!levels.value.some((level) => level.id === form.level_id)) form.level_id = '';
    if (!sessions.value.some((session) => session.id === form.session_id)) form.session_id = sessions.value.find((session) => session.status === 'open')?.id ?? sessions.value[0]?.id ?? '';
});

/** A short key for a paper from its name ("Birth certificate" -> birth_certificate). */
function keyFrom(name, index) {
    const base = String(name?.en ?? '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 30);
    return /^[a-z]/.test(base) ? base : `paper_${index + 1}`;
}
function addPaper() {
    form.documents.push({ key: '', name: {}, required: true });
}
function removePaper(index) {
    form.documents.splice(index, 1);
}

const clean = (texts) => Object.fromEntries(Object.entries(texts ?? {}).filter(([, text]) => String(text ?? '').trim() !== ''));

function body() {
    const used = new Set();
    const documents = form.documents.map((paper, index) => {
        let key = paper.key || keyFrom(paper.name, index);
        while (used.has(key)) key = `${key.slice(0, 27)}_${index + 1}`;
        used.add(key);
        return { key, name: clean(paper.name), required: paper.required };
    });
    return {
        session_id: form.session_id,
        program_id: form.program_id,
        level_id: form.level_id,
        name: clean(form.name),
        opens_on: form.opens_on,
        closes_on: form.closes_on,
        seats: form.seats || null,
        fee_minor: form.fee_minor ?? 0,
        test_on: form.test_on || null,
        photo_required: form.photo_required,
        instructions: clean(form.instructions),
        documents,
    };
}

function check() {
    const found = {};
    for (const key of ['program_id', 'level_id', 'session_id', 'opens_on', 'closes_on']) if (!form[key]) found[key] = [t('education.required')];
    if (!editing.value && !form.unit_id) found.unit_id = [t('education.required')];
    if (!Object.keys(clean(form.name)).length) found.name = [t('education.required')];
    if (form.opens_on && form.closes_on && form.closes_on < form.opens_on) found.closes_on = [t('education.rounds.form.closes_after')];
    if (feeInvalid.value) found.fee_minor = [t('education.rounds.form.fee_invalid')];
    form.documents.forEach((paper, index) => {
        if (!Object.keys(clean(paper.name)).length) found[`documents.${index}.name`] = [t('education.required')];
    });
    errors.value = found;
    return !Object.keys(found).length;
}

async function submit() {
    if (!check()) return;
    saving.value = true;
    try {
        const { data } = editing.value
            ? await education.updateRound(props.round.id, { ...body(), base_version: props.round.version })
            : await education.createRound({ ...body(), unit_id: form.unit_id });
        toast.success(editing.value ? t('education.rounds.form.updated') : t('education.rounds.form.saved'));
        emit('saved', data);
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('education.conflict'));
            emit('conflict');
            return;
        }
        errors.value = error.errors ?? {};
        if (error.data?.field) errors.value = { ...errors.value, [error.data.field]: [error.message] };
        toast.error(Object.keys(errors.value).length ? t('education.new_student.check') : error.message);
    } finally {
        saving.value = false;
    }
}

const fieldError = (name) => errors.value[name]?.[0] ?? null;
</script>

<template>
    <AppDialog :open="open" :title="editing ? t('education.rounds.form.edit_title') : t('education.rounds.form.title')" :description="editing ? '' : t('education.rounds.form.hint')" :icon="CalendarPlus" size="lg" @close="emit('close')">
        <form id="education-round" class="space-y-5" novalidate @submit.prevent="submit">
            <TranslatedFields v-model="form.name" :label="t('education.rounds.form.name')" :errors="errors" error-prefix="name" required :maxlength="120" />

            <fieldset class="grid gap-4 sm:grid-cols-2">
                <legend class="mb-2 text-[13px] font-semibold text-fg">{{ t('education.rounds.form.place') }}</legend>
                <AppField v-if="!editing && (setup.data.value?.campuses ?? []).length > 1" v-slot="{ id }" :label="t('education.rounds.form.campus')" :hint="t('education.rounds.form.campus_hint')" :error="fieldError('unit_id')" class="sm:col-span-2">
                    <select :id="id" v-model="form.unit_id" class="field-input">
                        <option v-for="campus in setup.data.value?.campuses ?? []" :key="campus.id" :value="campus.id">{{ campus.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('education.fields.program')" :error="fieldError('program_id')">
                    <select :id="id" v-model="form.program_id" class="field-input">
                        <option value="">—</option>
                        <option v-for="item in (setup.data.value?.programs ?? []).filter((p) => p.is_active)" :key="item.id" :value="item.id">{{ textIn(item.name) }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="levelWord" :error="fieldError('level_id')">
                    <select :id="id" v-model="form.level_id" class="field-input" :disabled="!form.program_id">
                        <option value="">—</option>
                        <option v-for="item in levels" :key="item.id" :value="item.id">{{ textIn(item.name) }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('education.fields.session')" :error="fieldError('session_id')" class="sm:col-span-2">
                    <select :id="id" v-model="form.session_id" class="field-input" :disabled="!form.program_id">
                        <option value="">—</option>
                        <option v-for="item in sessions" :key="item.id" :value="item.id">{{ textIn(item.name) }}</option>
                    </select>
                </AppField>
            </fieldset>

            <fieldset class="grid gap-4 sm:grid-cols-3">
                <legend class="mb-2 text-[13px] font-semibold text-fg">{{ t('education.rounds.form.when') }}</legend>
                <AppField v-slot="{ id }" :label="t('education.rounds.form.opens_on')" :error="fieldError('opens_on')">
                    <DateInput :id="id" v-model="form.opens_on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('education.rounds.form.closes_on')" :error="fieldError('closes_on')">
                    <DateInput :id="id" v-model="form.closes_on" :min="form.opens_on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('education.rounds.form.test_on')" :error="fieldError('test_on')" optional>
                    <DateInput :id="id" v-model="form.test_on" :min="form.opens_on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('education.rounds.form.seats')" :hint="t('education.rounds.form.seats_hint')" :error="fieldError('seats')" optional>
                    <CountInput :id="id" v-model="form.seats" :min="1" :max="100000" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('education.rounds.form.fee')" :hint="t('education.rounds.form.fee_hint')" :error="fieldError('fee_minor')" class="sm:col-span-2">
                    <MoneyInput :id="id" v-model="form.fee_minor" v-model:invalid="feeInvalid" :currency="currency" />
                </AppField>
            </fieldset>

            <section>
                <h3 class="mb-1 text-[13px] font-semibold text-fg">{{ t('education.rounds.form.papers') }}</h3>
                <p class="mb-3 text-[12.5px] text-muted">{{ t('education.rounds.form.papers_hint') }}</p>
                <AppSwitch v-model="form.photo_required" :label="t('education.rounds.form.photo_required')" show-label class="mb-3" />
                <ul class="space-y-3">
                    <li v-for="(paper, index) in form.documents" :key="index" class="rounded-xl border border-line p-3">
                        <TranslatedFields v-model="paper.name" :label="t('education.rounds.form.paper_name')" :errors="errors" :error-prefix="`documents.${index}.name`" required :maxlength="80" />
                        <div class="mt-2 flex items-center justify-between gap-3">
                            <AppSwitch v-model="paper.required" :label="t('education.rounds.form.paper_required')" show-label />
                            <AppButton size="sm" variant="ghost" :icon="Trash2" @click="removePaper(index)">{{ t('education.rounds.form.paper_remove') }}</AppButton>
                        </div>
                    </li>
                </ul>
                <p v-if="fieldError('documents')" class="mt-2 text-[12.5px] text-bad">{{ fieldError('documents') }}</p>
                <AppButton size="sm" class="mt-3" :icon="Plus" @click="addPaper">{{ t('education.rounds.form.paper_add') }}</AppButton>
            </section>

            <TranslatedFields v-model="form.instructions" :label="t('education.rounds.form.instructions')" :errors="errors" error-prefix="instructions" multiline :maxlength="2000" />
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="education-round" :loading="saving">{{ t('core.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
