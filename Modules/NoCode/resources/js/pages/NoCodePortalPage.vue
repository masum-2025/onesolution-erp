<script setup>
import { computed, watch } from 'vue';
import { useRoute } from 'vue-router';
import { PageFrame } from '@/ui';
import GeneratedPortalPage from '@/components/generated/GeneratedPortalPage.vue';
import { api } from '@/lib/http';
import { i18n, t } from '@/lib/i18n';
import { useResource } from '@/lib/useResource';

/**
 * A person's own record of a no-code app in the company's portal (VB-5d-2):
 * the record is read once (with the schema of only this entity and its
 * child kinds, and the app's texts), the texts go under the app's own
 * namespace, and the shared generated portal page shows it with the app's
 * portal API. The server checks the link, the app and the modules.
 */
const route = useRoute();
const base = computed(() => `/api/portal/no-code/${route.params.app}/${route.params.entity}/${route.params.id}`);
const record = useResource(() => api(base.value).then((response) => response.data));
watch(base, () => record.reload());

const data = computed(() => record.data.value);
const entity = computed(() => data.value?.schema.entities.find((item) => item.path === route.params.entity)?.name ?? null);

watch(data, (value) => {
    if (!value?.texts) return;
    for (const [locale, texts] of Object.entries(value.texts)) {
        i18n.messages[locale] = { ...(i18n.messages[locale] ?? {}), [value.schema.key]: texts };
    }
}, { immediate: true });
</script>

<template>
    <GeneratedPortalPage v-if="data && entity" :key="base" :schema="data.schema" :entity="entity" :id="String(route.params.id)" :api-base="base" :preloaded="data" />
    <PageFrame
        v-else
        :title="t('nocode.portal.title')"
        guide="nocode.guide.portal"
        :resource="record"
        :not-found="{ title: t('nocode.portal.missing_title'), text: t('nocode.portal.missing_text') }"
        width="md"
    />
</template>
