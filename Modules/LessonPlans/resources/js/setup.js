import { computed, ref } from 'vue';
import { currentOrganization } from '@/lib/session';
import { lessonPlansApi } from './api';

/**
 * What every lesson plan screen needs once (what the person may do, the
 * rules, the sessions, the classes with their subjects and the sections they
 * see), fetched once per organization and session and shared.
 */
const cache = new Map();

export function useLessonPlansSetup(sessionId = null) {
    const id = currentOrganization().id;
    const key = `${id}|${sessionId ?? ''}`;
    if (!cache.has(key)) {
        const state = { data: ref(null), error: ref(null), loading: ref(false) };
        state.reload = async () => {
            state.loading.value = true;
            state.error.value = null;
            try {
                state.data.value = (await lessonPlansApi(id).setup(sessionId)).data;
            } catch (error) {
                state.error.value = error;
            } finally {
                state.loading.value = false;
            }
        };
        state.reload();
        cache.set(key, state);
    }
    const state = cache.get(key);
    const data = state.data;

    return {
        ...state,
        can: (ability) => data.value?.can?.[ability] === true,
        rules: computed(() => data.value?.rules ?? {}),
        today: computed(() => data.value?.today ?? ''),
        session: computed(() => data.value?.session ?? null),
        sessions: computed(() => data.value?.sessions ?? []),
        levels: computed(() => data.value?.levels ?? []),
        sections: computed(() => data.value?.sections ?? []),
        linksAvailable: computed(() => data.value?.links_available === true),
        fileTypes: computed(() => data.value?.file_types ?? []),
    };
}
