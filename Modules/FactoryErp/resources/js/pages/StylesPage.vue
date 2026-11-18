<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Plus, Search, Shirt } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import StyleDialog from '../components/StyleDialog.vue';

/** The company's styles by number, with their buyer and the values they come in; each opens to its bill of materials. */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const route = useRoute();
const router = useRouter();
const search = ref('');
// "Size: S, M · Colour: Navy" for the download.
const variantsText = (style) => (style.variant_values ?? [])
    .map((axis) => `${setup.attributeNames(style.attribute_set_id)[axis.code] || axis.code}: ${axis.values.join(', ')}`).join(' · ');
const list = useResource(() => api.styles({ q: search.value.trim() }));
let timer = null;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(() => list.reload(), 300);
});
const rows = computed(() => list.data.value?.data ?? []);
const buyers = computed(() => list.data.value?.meta?.buyers ?? {});

const making = ref(false);
watch([() => route.query.new, () => setup.data.value], ([value, data]) => {
    if (value && data) {
        making.value = true;
        router.replace({ query: { ...route.query, new: undefined } });
    }
}, { immediate: true });
function saved(style) {
    making.value = false;
    router.push({ name: 'fac-style', params: { id: style.id } });
}

// Export and print: the styles the search finds.
const exported = computed(() => ({
    module: 'factory_erp',
    page: 'factory_erp.styles',
    columns: [
        { key: 'code', label: t('factory_erp.export.code') },
        { key: 'name', label: t('factory_erp.export.name') },
        { key: 'buyer', label: t('factory_erp.export.buyer'), value: (style) => buyers.value[style.buyer_id]?.name ?? '' },
        { key: 'product_type', label: t('factory_erp.export.product_type') },
        { key: 'variants', label: t('factory_erp.export.variants'), value: (style) => variantsText(style) },
        { key: 'is_active', label: t('factory_erp.export.status'), value: (style) => (style.is_active ? t('factory_erp.export.on') : t('factory_erp.off')) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="factory_erp.guide.styles" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.styles.title')" :description="t('factory_erp.styles.text')" width="full" :export="exported">
        <template v-if="setup.can('merchandise')" #actions>
            <AppButton variant="primary" :icon="Plus" @click="making = true">{{ t('factory_erp.styles.new') }}</AppButton>
        </template>
        <AppField v-slot="{ id }" :label="t('factory_erp.styles.search')" sr-only-label class="mb-4 sm:w-96">
            <span class="relative block">
                <Search class="pointer-events-none absolute inset-y-0 start-3 my-auto size-4 text-muted" aria-hidden="true" />
                <input :id="id" v-model="search" type="search" class="field-input ps-9" :placeholder="t('factory_erp.styles.search')" autocomplete="off" />
            </span>
        </AppField>

        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="Shirt" :title="t('factory_erp.styles.empty_title')" :text="t('factory_erp.styles.empty_text')">
                <AppButton v-if="setup.can('merchandise')" variant="primary" :icon="Plus" @click="making = true">{{ t('factory_erp.styles.new') }}</AppButton>
            </EmptyState>
        </div>
        <section v-else class="card">
            <ul class="divide-y divide-line">
                <li v-for="style in rows" :key="style.id">
                    <RouterLink :to="{ name: 'fac-style', params: { id: style.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 transition hover:bg-subtle/60">
                        <span class="min-w-0 flex-1 basis-56">
                            <span class="block text-[14px] font-semibold text-fg"><span class="font-mono" dir="ltr">{{ style.code }}</span> · {{ style.name }}</span>
                            <span class="block text-[12.5px] text-muted">{{ buyers[style.buyer_id]?.name ?? '—' }}<template v-if="style.product_type"> · {{ style.product_type }}</template></span>
                        </span>
                        <span v-for="(axis, index) in style.variant_values" :key="axis.code" class="flex flex-wrap gap-1">
                            <span v-if="index === 0" class="text-[12.5px] text-muted" dir="ltr">{{ axis.values.join(' · ') }}</span>
                            <template v-else><AppBadge v-for="value in axis.values" :key="value" tone="outline">{{ value }}</AppBadge></template>
                        </span>
                        <AppBadge v-if="!style.is_active" tone="neutral">{{ t('factory_erp.off') }}</AppBadge>
                    </RouterLink>
                </li>
            </ul>
        </section>

        <StyleDialog :open="making" @close="making = false" @saved="saved" @conflict="making = false" />
    </PageFrame>
</template>
