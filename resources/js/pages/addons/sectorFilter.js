import { computed, ref } from 'vue';

/**
 * The sector filter and search of a module list (add-on store, add-on prices).
 * A module for every sector (no sectors of its own) is in each of them, unless
 * only those made for the chosen sector are wanted.
 */
export function useSectorFilter() {
    const sector = ref('');
    const only = ref(false);
    const query = ref('');
    const needle = computed(() => query.value.trim().toLocaleLowerCase());

    const inSector = (item) => !sector.value || item.sectors.includes(sector.value) || (!only.value && !item.sectors.length);
    const found = (item) => !needle.value || [item.name, item.key, item.description, item.keywords].join(' ').toLocaleLowerCase().includes(needle.value);

    return { sector, only, query, matches: (item) => inSector(item) && found(item) };
}
