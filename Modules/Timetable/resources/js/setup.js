import { computed, ref } from 'vue';
import { currentOrganization } from '@/lib/session';
import { timetableApi } from './api';

/**
 * What every routine screen needs once (what the reader may do, the rules,
 * the open session's sections, bell schedules, rooms and teachers), fetched
 * once per organization and shared. reload() after changing bells or rooms.
 */
const cache = new Map();

export function useTimetableSetup() {
    const id = currentOrganization().id;
    if (!cache.has(id)) {
        const state = { data: ref(null), error: ref(null), loading: ref(false) };
        state.reload = async () => {
            state.loading.value = true;
            state.error.value = null;
            try {
                state.data.value = (await timetableApi(id).setup()).data;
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
        rules: computed(() => data.value?.rules ?? {}),
        today: computed(() => data.value?.today ?? ''),
        days: computed(() => data.value?.days ?? []),
        me: computed(() => data.value?.me ?? null),
        sections: computed(() => data.value?.sections ?? []),
        bells: computed(() => data.value?.bell_schedules ?? []),
        rooms: computed(() => data.value?.rooms ?? []),
        teachers: computed(() => data.value?.teachers ?? []),
    };
}
