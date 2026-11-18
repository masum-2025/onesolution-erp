<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Search, UserPlus } from 'lucide-vue-next';
import { DateInput } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { currentOrganization } from '@/lib/session';
import { textIn } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { feesApi } from '../api';
import { useFeesSetup } from '../setup';
import { choosableIds, seatsLeft } from '../lib';

/**
 * Students chosen for a scholarship: a session, then a class (and a section),
 * then tick the students (a name filter helps in a big class). Students
 * already on it are shown, not ticked. The server checks seats and
 * whether someone else must approve.
 */
const props = defineProps({ open: Boolean, scheme: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved']);
const api = feesApi(currentOrganization().id);
const setup = useFeesSetup();

const form = reactive({ session_id: '', level_id: '', section_id: '', starts_on: '', ends_on: '', note: '', search: '' });
const picked = ref(new Set());
const list = ref({ data: [], sections: [] });
const loading = ref(false);
const saving = ref(false);
const errors = ref({});

watch(() => props.open, (open) => {
    if (!open) return;
    const sessions = setup.data.value?.sessions ?? [];
    Object.assign(form, {
        session_id: sessions.find((session) => session.status === 'open')?.id ?? sessions[0]?.id ?? '', level_id: '', section_id: '',
        starts_on: props.scheme?.starts_on && props.scheme.starts_on > setup.today.value ? props.scheme.starts_on : setup.today.value, ends_on: props.scheme?.ends_on ?? '', note: '', search: '',
    });
    picked.value = new Set();
    errors.value = {};
    load();
});

// Only the latest request counts: on a slow line an older answer (another class) may come back last.
let latest = 0;
async function load() {
    if (!form.session_id || !props.scheme) return;
    const ticket = ++latest;
    loading.value = true;
    try {
        const answer = await api.candidates(props.scheme.id, { session_id: form.session_id, level_id: form.level_id || undefined, section_id: form.section_id || undefined });
        if (ticket === latest) list.value = answer;
    } catch (error) {
        if (ticket === latest) toast.error(error.message);
    } finally {
        if (ticket === latest) loading.value = false;
    }
}
watch(() => [form.session_id, form.level_id, form.section_id], () => props.open && load());
watch(() => form.level_id, () => { form.section_id = ''; });

const levels = computed(() => (setup.data.value?.levels ?? []).filter((level) => list.value.sections.some((section) => section.level_id === level.id)));
const sections = computed(() => list.value.sections.filter((section) => section.level_id === form.level_id));
const shown = computed(() => {
    const term = form.search.trim().toLowerCase();
    return (list.value.data ?? []).filter((student) => !term || `${student.name} ${student.name_local ?? ''} ${student.code}`.toLowerCase().includes(term));
});
const choosable = computed(() => choosableIds(shown.value));
const allTicked = computed(() => choosable.value.length > 0 && choosable.value.every((id) => picked.value.has(id)));
const left = computed(() => seatsLeft(props.scheme));
const tooMany = computed(() => left.value !== null && picked.value.size > left.value);

function toggle(id) {
    const next = new Set(picked.value);
    next.has(id) ? next.delete(id) : next.add(id);
    picked.value = next;
}
function toggleAll() {
    const next = new Set(picked.value);
    choosable.value.forEach((id) => (allTicked.value ? next.delete(id) : next.add(id)));
    picked.value = next;
}
const levelName = (level) => `${textIn(level.program?.name)} · ${textIn(level.name)}`.replace(/^ · /, '');

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await api.award(props.scheme.id, { student_ids: [...picked.value], starts_on: form.starts_on || null, ends_on: form.ends_on || null, note: form.note.trim() || null });
        const waiting = data.filter((award) => award.status === 'pending').length;
        toast.success(t(waiting ? 'education_fees.scholarships.chosen_waiting' : 'education_fees.scholarships.chosen', { count: data.length }));
        emit('saved', data);
    } catch (error) {
        errors.value = error.errors ?? {};
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :title="t('education_fees.scholarships.choose_title', { name: scheme?.name ?? '' })" :description="t('education_fees.scholarships.choose_text')" :icon="UserPlus" @close="emit('close')">
        <form id="fee-choose" class="grid gap-4 sm:grid-cols-3" novalidate @submit.prevent="picked.size && !tooMany && save()">
            <AppField v-slot="{ id }" :label="t('education_fees.scholarships.session')">
                <select :id="id" v-model="form.session_id" class="field-input">
                    <option v-for="session in setup.data.value?.sessions ?? []" :key="session.id" :value="session.id">{{ textIn(session.name) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.scholarships.class')">
                <select :id="id" v-model="form.level_id" class="field-input">
                    <option value="">{{ t('education_fees.scholarships.choose_class') }}</option>
                    <option v-for="level in levels" :key="level.id" :value="level.id">{{ levelName(level) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.scholarships.section')">
                <select :id="id" v-model="form.section_id" class="field-input" :disabled="!form.level_id">
                    <option value="">{{ t('education_fees.scholarships.all_sections') }}</option>
                    <option v-for="section in sections" :key="section.id" :value="section.id">{{ section.name }} ({{ section.students }})</option>
                </select>
            </AppField>

            <div class="sm:col-span-3">
                <div class="mb-2 flex flex-wrap items-center gap-3">
                    <label class="relative min-w-0 flex-1">
                        <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                        <input v-model="form.search" class="field-input ps-9" :placeholder="t('education_fees.scholarships.search')" :aria-label="t('education_fees.scholarships.search')" />
                    </label>
                    <AppButton v-if="choosable.length" size="sm" variant="ghost" @click="toggleAll">{{ t(allTicked ? 'education_fees.scholarships.untick_all' : 'education_fees.scholarships.tick_all') }}</AppButton>
                </div>
                <div class="max-h-72 overflow-y-auto rounded-xl border border-line">
                    <SkeletonRows v-if="loading" :rows="4" />
                    <p v-else-if="!form.level_id" class="px-4 py-6 text-center text-[13px] text-muted">{{ t('education_fees.scholarships.pick_class_first') }}</p>
                    <p v-else-if="!shown.length" class="px-4 py-6 text-center text-[13px] text-muted">{{ t('education_fees.scholarships.no_students') }}</p>
                    <ul v-else class="divide-y divide-line">
                        <li v-for="student in shown" :key="student.id">
                            <label class="flex items-center gap-3 px-4 py-2.5" :class="student.on_scheme ? 'opacity-60' : 'cursor-pointer hover:bg-subtle/60'">
                                <input type="checkbox" class="size-4 accent-[var(--color-brand)]" :checked="student.on_scheme || picked.has(student.id)" :disabled="student.on_scheme" @change="toggle(student.id)" />
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-[13.5px] font-medium text-fg">{{ student.name }}</span>
                                    <span class="block text-[12px] text-muted"><span class="font-mono" dir="ltr">{{ student.code }}</span><template v-if="student.on_scheme"> · {{ t('education_fees.scholarships.already_on') }}</template></span>
                                </span>
                            </label>
                        </li>
                    </ul>
                </div>
                <p class="mt-2 text-[12.5px]" :class="tooMany ? 'text-bad' : 'text-muted'">
                    {{ t('education_fees.scholarships.ticked', { count: picked.size }) }}<template v-if="left !== null"> · {{ t('education_fees.scholarships.seats_left', { count: left }) }}</template>
                </p>
                <p v-if="errors.student_ids" class="mt-1 text-[12.5px] text-bad">{{ errors.student_ids[0] }}</p>
            </div>

            <AppField v-slot="{ id }" :label="t('education_fees.discount.starts_on')" :error="errors.starts_on?.[0] ?? null">
                <DateInput :id="id" v-model="form.starts_on" :min="scheme?.starts_on ?? ''" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.discount.ends_on')" :error="errors.ends_on?.[0] ?? null">
                <DateInput :id="id" v-model="form.ends_on" :min="form.starts_on" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.scholarships.why')" :error="errors.note?.[0] ?? null">
                <input :id="id" v-model="form.note" class="field-input" maxlength="300" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="fee-choose" :loading="saving" :disabled="!picked.size || tooMany">{{ t('education_fees.scholarships.choose_save', { count: picked.size }) }}</AppButton>
        </template>
    </AppDialog>
</template>
