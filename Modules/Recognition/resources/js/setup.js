import { computed, ref } from 'vue';
import { currentOrganization } from '@/lib/session';
import { recognitionApi } from './api';

/**
 * What every award screen needs once (what the person may do, the kinds of
 * award, who can receive one here, the currency, the consent rule), fetched
 * once per organization and shared. reload() after kinds change.
 */
const cache = new Map();

export function useRecognitionSetup() {
    const id = currentOrganization().id;
    if (!cache.has(id)) {
        const state = { data: ref(null), error: ref(null), loading: ref(false) };
        state.reload = async () => {
            state.loading.value = true;
            state.error.value = null;
            try {
                state.data.value = (await recognitionApi(id).setup()).data;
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
        currency: computed(() => data.value?.currency ?? null),
        today: computed(() => data.value?.today ?? ''),
        types: computed(() => data.value?.types ?? []),
        recipientTypes: computed(() => data.value?.recipient_types ?? ['other']),
        needsConsent: computed(() => data.value?.web_needs_consent !== false),
    };
}
