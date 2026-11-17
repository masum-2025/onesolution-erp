import { computed, ref } from 'vue';
import { currentOrganization } from '@/lib/session';
import { calendarApi } from './api';

/**
 * What every calendar screen needs once (what the person may do, the rules,
 * which sources are on, classes, kinds), fetched once per organization and
 * shared.
 */
const cache = new Map();

export function useCalendarSetup() {
    const id = currentOrganization().id;
    if (!cache.has(id)) {
        const state = { data: ref(null), error: ref(null), loading: ref(false) };
        state.reload = async () => {
            state.loading.value = true;
            state.error.value = null;
            try {
                state.data.value = (await calendarApi(id).setup()).data;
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
        sources: computed(() => data.value?.sources ?? {}),
        today: computed(() => data.value?.today ?? ''),
        levels: computed(() => data.value?.levels ?? []),
        kinds: computed(() => data.value?.kinds ?? []),
        audiences: computed(() => data.value?.audiences ?? []),
        pictureTypes: computed(() => data.value?.picture_types ?? []),
        publicYears: computed(() => data.value?.public_years ?? []),
        wholeCompany: computed(() => data.value?.whole_company === true),
    };
}
