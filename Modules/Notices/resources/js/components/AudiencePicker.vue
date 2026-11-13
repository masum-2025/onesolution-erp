<script setup>
import { computed } from 'vue';
import AppField from '@/components/AppField.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import { textIn } from '@/lib/texts';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';

/**
 * Who a notice goes to. v-model is { staff, people, education } (see
 * audienceForm in lib.js). Staff and roles only where the server says the
 * sender may reach them; the education part only where Education is on.
 * Changing the session asks the form to fetch that session's classes and
 * sections ("session" event). The server checks the choice again.
 */
const props = defineProps({
    modelValue: { type: Object, required: true },
    options: { type: Object, required: true }, // setup.audience
    loading: Boolean,
    errors: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['update:modelValue', 'session']);

const education = computed(() => props.options.education);
const value = computed(() => props.modelValue);
const update = (patch) => emit('update:modelValue', { ...props.modelValue, ...patch });

const staffOn = computed(() => !!value.value.staff);
const rolesChosen = computed(() => (value.value.staff?.role_ids ?? []).length > 0);
const setStaff = (on) => update({ staff: on ? { role_ids: [] } : null });
const setEveryStaff = (every) => update({ staff: { role_ids: every ? [] : (props.options.roles[0] ? [props.options.roles[0].id] : []) } });
function toggle(list, id) {
    return list.includes(id) ? list.filter((item) => item !== id) : [...list, id];
}
const toggleRole = (id) => update({ staff: { role_ids: toggle(value.value.staff?.role_ids ?? [], id) } });

const eduOn = computed(() => !!value.value.education);
const sessionId = computed(() => value.value.education?.session_id ?? '');
function setEducation(on) {
    if (!on) return update({ education: null });
    const first = education.value?.sessions?.[0]?.id ?? '';
    update({ education: { session_id: first, level_ids: [], section_ids: [], who: 'both' } });
    if (first) emit('session', first);
}
function setSession(id) {
    update({ education: { session_id: id, level_ids: [], section_ids: [], who: value.value.education?.who ?? 'both' } });
    emit('session', id);
}
const setEdu = (patch) => update({ education: { ...value.value.education, ...patch } });
const sections = computed(() => {
    const levels = value.value.education?.level_ids ?? [];
    return (education.value?.sections ?? []).filter((section) => !levels.length || levels.includes(section.level_id));
});
const toggleLevel = (id) => {
    const levels = toggle(value.value.education.level_ids ?? [], id);
    // Sections of a class that is no longer chosen leave the choice.
    const allowed = new Set((education.value?.sections ?? []).filter((section) => !levels.length || levels.includes(section.level_id)).map((section) => section.id));
    setEdu({ level_ids: levels, section_ids: (value.value.education.section_ids ?? []).filter((id2) => allowed.has(id2)) });
};
const toggleSection = (id) => setEdu({ section_ids: toggle(value.value.education.section_ids ?? [], id) });
const whoOptions = computed(() => (education.value?.who ?? ['students', 'guardians', 'both']).map((who) => ({ value: who, label: t(`notices.audience.who.${who}`) })));
const levelName = (id) => textIn((education.value?.levels ?? []).find((level) => level.id === id)?.name);
</script>

<template>
    <div class="space-y-4">
        <p v-if="!options.can_send_all && !education" class="rounded-lg bg-warn-soft px-3 py-2 text-[13px] text-warn" role="status">{{ t('notices.audience.nothing') }}</p>

        <fieldset v-if="options.can_send_all" class="rounded-lg border border-line p-3">
            <legend class="px-1 text-[13px] font-semibold">{{ t('notices.audience.staff') }}</legend>
            <label class="inline-flex items-center gap-2 text-[13.5px]">
                <input type="checkbox" class="size-4 accent-brand" :checked="staffOn" @change="setStaff($event.target.checked)" />
                {{ t('notices.audience.staff_on') }}
            </label>
            <div v-if="staffOn" class="mt-3 space-y-2">
                <AppSegmented
                    :label="t('notices.audience.staff')"
                    size="sm"
                    :model-value="rolesChosen ? 'roles' : 'all'"
                    :options="[{ value: 'all', label: t('notices.audience.staff_all') }, { value: 'roles', label: t('notices.audience.staff_roles') }]"
                    @update:model-value="setEveryStaff($event === 'all')"
                />
                <div v-if="rolesChosen" class="flex flex-wrap gap-2">
                    <label v-for="role in options.roles" :key="role.id" class="inline-flex items-center gap-1.5 rounded-lg bg-subtle px-2.5 py-1.5 text-[13px]">
                        <input type="checkbox" class="size-4 accent-brand" :checked="value.staff.role_ids.includes(role.id)" @change="toggleRole(role.id)" />
                        {{ textIn(role.name) }}
                    </label>
                </div>
                <p v-if="errors['audience.staff.role_ids']?.[0]" class="text-[12.5px] text-bad" role="alert">{{ errors['audience.staff.role_ids'][0] }}</p>
            </div>
        </fieldset>

        <fieldset v-if="education" class="rounded-lg border border-line p-3">
            <legend class="px-1 text-[13px] font-semibold">{{ t('notices.audience.education') }}</legend>
            <label class="inline-flex items-center gap-2 text-[13.5px]">
                <input type="checkbox" class="size-4 accent-brand" :checked="eduOn" @change="setEducation($event.target.checked)" />
                {{ t('notices.audience.education_on') }}
            </label>
            <p v-if="education.own_sections_only" class="mt-1 text-[12.5px] text-muted">{{ t('notices.audience.own_sections') }}</p>
            <div v-if="eduOn" class="mt-3 space-y-4">
                <AppField v-slot="{ id }" :label="t('notices.audience.session')" :error="errors['audience.education.session_id']?.[0]">
                    <select :id="id" class="field-input" :value="sessionId" @change="setSession($event.target.value)">
                        <option v-for="session in education.sessions" :key="session.id" :value="session.id">{{ textIn(session.name) }}</option>
                    </select>
                </AppField>

                <div v-if="education.levels.length">
                    <h3 class="mb-1.5 text-[13px] font-medium">{{ t('notices.audience.levels') }} <span class="font-normal text-muted">({{ t('notices.audience.all_if_none') }})</span></h3>
                    <div class="flex flex-wrap gap-2">
                        <label v-for="level in education.levels" :key="level.id" class="inline-flex items-center gap-1.5 rounded-lg bg-subtle px-2.5 py-1.5 text-[13px]">
                            <input type="checkbox" class="size-4 accent-brand" :checked="(value.education.level_ids ?? []).includes(level.id)" @change="toggleLevel(level.id)" />
                            {{ textIn(level.name) }}
                        </label>
                    </div>
                </div>

                <div>
                    <h3 class="mb-1.5 text-[13px] font-medium">{{ t('notices.audience.sections') }} <span v-if="!education.own_sections_only" class="font-normal text-muted">({{ t('notices.audience.all_if_none') }})</span></h3>
                    <p v-if="loading" class="text-[13px] text-muted">{{ t('notices.loading') }}</p>
                    <p v-else-if="!sections.length" class="text-[13px] text-muted">{{ t('notices.audience.no_sections') }}</p>
                    <div v-else class="flex flex-wrap gap-2">
                        <label v-for="section in sections" :key="section.id" class="inline-flex items-center gap-1.5 rounded-lg bg-subtle px-2.5 py-1.5 text-[13px]">
                            <input type="checkbox" class="size-4 accent-brand" :checked="(value.education.section_ids ?? []).includes(section.id)" @change="toggleSection(section.id)" />
                            {{ levelName(section.level_id) }} {{ section.name }}
                            <span class="tabular text-muted">({{ formatNumber(section.students) }})</span>
                        </label>
                    </div>
                    <p v-if="errors['audience.education.section_ids']?.[0]" class="mt-1 text-[12.5px] text-bad" role="alert">{{ errors['audience.education.section_ids'][0] }}</p>
                </div>

                <div>
                    <h3 class="mb-1.5 text-[13px] font-medium">{{ t('notices.audience.who_title') }}</h3>
                    <AppSegmented :label="t('notices.audience.who_title')" size="sm" :options="whoOptions" :model-value="value.education.who" @update:model-value="setEdu({ who: $event })" />
                </div>
            </div>
        </fieldset>
        <p v-if="errors.audience?.[0]" class="text-[12.5px] text-bad" role="alert">{{ errors.audience[0] }}</p>
    </div>
</template>
