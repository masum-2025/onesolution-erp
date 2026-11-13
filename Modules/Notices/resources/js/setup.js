import { computed, ref } from 'vue';
import { currentOrganization } from '@/lib/session';
import { noticesApi } from './api';

/**
 * What the notice form needs once (channels, fields, who the sender may
 * reach, the SMS rules, templates), fetched once per organization and shared.
 * reload(sessionId) fetches again for another session's classes and sections.
 */
const cache = new Map();

export function useNoticesSetup() {
    const id = currentOrganization().id;
    if (!cache.has(id)) {
        const state = { data: ref(null), error: ref(null), loading: ref(false) };
        state.reload = async (sessionId = null) => {
            state.loading.value = true;
            state.error.value = null;
            try {
                state.data.value = (await noticesApi(id).setup(sessionId)).data;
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
        channels: computed(() => data.value?.channels ?? []),
        fields: computed(() => data.value?.fields ?? []),
        personalFields: computed(() => data.value?.personal_fields ?? []),
        audience: computed(() => data.value?.audience ?? { can_send_all: false, roles: [], education: null }),
        sms: computed(() => data.value?.sms ?? { enabled: false }),
        templates: computed(() => data.value?.templates ?? []),
    };
}
