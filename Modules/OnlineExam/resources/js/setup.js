import { computed, ref } from 'vue';
import { currentOrganization } from '@/lib/session';
import { onlineExamApi } from './api';

/**
 * What every online exam screen needs once (what the person may do, the
 * rules, the open session's sections, classes, subjects, instructions),
 * fetched once per organization and shared.
 */
const cache = new Map();

export function useExamSetup() {
    const id = currentOrganization().id;
    if (!cache.has(id)) {
        const state = { data: ref(null), error: ref(null), loading: ref(false) };
        state.reload = async () => {
            state.loading.value = true;
            state.error.value = null;
            try {
                state.data.value = (await onlineExamApi(id).setup()).data;
            } catch (error) {
                state.error.value = error;
            } finally {
                state.loading.value = false;
            }
        };
        state.reload();
        cache.set(id, state);
    }
    const state = cache.get(id);
    const data = state.data;
    // Class and subject pairs the person writes for (null: every one).
    const teaches = computed(() => data.value?.teaches ?? null);
    const writes = (levelId, subjectId) => teaches.value === null || teaches.value.some((pair) => pair.level_id === levelId && pair.subject_id === subjectId);

    return {
        ...state,
        can: (ability) => data.value?.can?.[ability] === true,
        rules: computed(() => data.value?.rules ?? {}),
        sections: computed(() => data.value?.sections ?? []),
        // Classes the person writes for (who manages: every class).
        levels: computed(() => (data.value?.levels ?? []).filter((level) => teaches.value === null || teaches.value.some((pair) => pair.level_id === level.id))),
        allLevels: computed(() => data.value?.levels ?? []),
        subjects: computed(() => data.value?.subjects ?? []),
        instructions: computed(() => data.value?.instructions ?? []),
        // Subjects the person writes for in a class.
        subjectsFor: (levelId) => (data.value?.subjects ?? []).filter((subject) => levelId && writes(levelId, subject.id)),
        writes,
    };
}
