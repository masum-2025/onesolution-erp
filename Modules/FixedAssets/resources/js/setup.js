import { computed, ref } from 'vue';
import { currentOrganization } from '@/lib/session';
import { assetsApi } from './api';

/**
 * What every asset screen needs once (what the person may do, the rules in
 * force, the currency, categories, units, who can hold assets), fetched
 * once per organization and shared. reload() after categories change.
 */
const cache = new Map();

export function useAssetsSetup() {
    const id = currentOrganization().id;
    if (!cache.has(id)) {
        const state = { data: ref(null), error: ref(null), loading: ref(false) };
        state.reload = async () => {
            state.loading.value = true;
            state.error.value = null;
            try {
                state.data.value = (await assetsApi(id).setup()).data;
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
        currency: computed(() => data.value?.currency ?? null),
        today: computed(() => data.value?.today ?? ''),
        categories: computed(() => data.value?.categories ?? []),
        units: computed(() => data.value?.units ?? []),
        holderTypes: computed(() => data.value?.holder_types ?? ['other']),
        unitName: (unitId) => (data.value?.units ?? []).find((unit) => unit.id === unitId)?.name ?? '',
    };
}
