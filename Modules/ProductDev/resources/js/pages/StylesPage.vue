<script setup>
import { computed, ref, watch } from 'vue';
import { Ruler } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { productDevApi } from '../api';

/** The company's styles in use (FactoryErp's), by code; search by code or name. Open one for its tech packs, samples and cost sheets. */
const dev = productDevApi(currentOrganization().id);
const search = ref('');
const list = useResource(() => dev.lookups(search.value.trim() ? { q: search.value.trim() } : {}));
let timer = null;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(() => list.reload(), 350);
});
const rows = computed(() => list.data.value?.data?.styles ?? []);
const axes = (style) => (style.variant_values ?? []).map((axis) => axis.values.join(', ')).filter(Boolean).join(' · ');

const exported = computed(() => ({
    module: 'product_dev',
    page: 'product_dev.styles',
    columns: [
        { key: 'code', label: t('product_dev.fields.code') },
        { key: 'name', label: t('product_dev.fields.name') },
        { key: 'variants', label: t('product_dev.fields.variant'), value: (row) => axes(row) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="product_dev.guide.styles" :guide-settings="{ name: 'module-settings', params: { module: 'product_dev' } }" :title="t('product_dev.styles.title')" :description="t('product_dev.styles.text')" width="lg" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Ruler, title: t('product_dev.styles.empty'), text: t('product_dev.styles.empty_text') }">
        <template #top>
            <div class="mb-4 print:hidden">
                <input v-model="search" type="search" class="field-input w-full sm:w-72" maxlength="60" :placeholder="t('product_dev.styles.search')" :aria-label="t('product_dev.styles.search')" />
            </div>
        </template>
        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="{ name: 'product-dev-style', params: { id: row.id } }" class="block px-5 py-3 hover:bg-surface-2">
                        <span class="block text-[14px] font-medium"><span class="font-mono" dir="ltr">{{ row.code }}</span> · {{ row.name }}</span>
                        <span v-if="axes(row)" class="block text-[12.5px] text-muted">{{ axes(row) }}</span>
                    </RouterLink>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
