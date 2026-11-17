import { computed, ref } from 'vue';
import { currentOrganization } from '@/lib/session';
import { libraryApi } from './api';

/**
 * What every library screen needs once (what the person may do, the rules
 * in force, the currency, which helping modules are on, classes and
 * subjects), fetched once per organization and shared.
 */
const cache = new Map();

export function useLibrarySetup() {
    const id = currentOrganization().id;
    if (!cache.has(id)) {
        const state = { data: ref(null), error: ref(null), loading: ref(false) };
        state.reload = async () => {
            state.loading.value = true;
            state.error.value = null;
            try {
                state.data.value = (await libraryApi(id).setup()).data;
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

    return {
        ...state,
        can: (ability) => data.value?.can?.[ability] === true,
        on: (module) => data.value?.modules?.[module] === true,
        rules: computed(() => data.value?.rules ?? {}),
        currency: computed(() => data.value?.currency ?? null),
        today: computed(() => data.value?.today ?? ''),
        levels: computed(() => data.value?.levels ?? []),
        subjects: computed(() => data.value?.subjects ?? []),
        sessions: computed(() => data.value?.sessions ?? []),
    };
}
