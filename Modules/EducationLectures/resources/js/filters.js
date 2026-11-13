import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';

/**
 * A list's filters kept in the address (so a link or a reload keeps them):
 * section, subject, a tab and the page. Changing one goes back to page 1;
 * changing the section clears the subject.
 */
export function useListFilters({ tab = 'tab', tabDefault = 'all' } = {}) {
    const route = useRoute();
    const router = useRouter();
    const read = (key) => (typeof route.query[key] === 'string' ? route.query[key] : '');
    const write = (changes) => router.replace({ query: { ...route.query, ...changes, page: undefined } });

    return {
        section: computed({ get: () => read('section'), set: (value) => write({ section: value || undefined, subject: undefined }) }),
        subject: computed({ get: () => read('subject'), set: (value) => write({ subject: value || undefined }) }),
        tab: computed({ get: () => read(tab) || tabDefault, set: (value) => write({ [tab]: value === tabDefault ? undefined : value }) }),
        page: computed(() => Number(route.query.page ?? 1) || 1),
        goPage: (to) => router.replace({ query: { ...route.query, page: to > 1 ? to : undefined } }),
        query: computed(() => route.query),
    };
}
