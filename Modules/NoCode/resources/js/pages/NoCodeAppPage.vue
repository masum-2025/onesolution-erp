<script setup>
import { computed, watch } from 'vue';
import { useRoute } from 'vue-router';
import { PageFrame } from '@/ui';
import GeneratedListPage from '@/components/generated/GeneratedListPage.vue';
import { api } from '@/lib/http';
import { currentOrganization } from '@/lib/session';
import { i18n, t } from '@/lib/i18n';
import { useResource } from '@/lib/useResource';

/**
 * One list of an installed no-code app (VB-5c): the app's setup is read
 * once (its screen schema from the version the company runs, its texts in
 * both languages, who may write), the texts are put under the app's own
 * namespace, and the shared generated list page shows the records, with
 * the app's API instead of a code module's. The server checks the app, the
 * module and every permission again.
 */
const route = useRoute();
const app = computed(() => String(route.params.app));
const base = computed(() => `/api/organizations/${currentOrganization().id}/nocode/apps/${app.value}`);
const setup = useResource(() => api(`${base.value}/setup`));
watch(app, () => setup.reload());

const data = computed(() => setup.data.value?.data ?? null);
// Papers on records come with VB-5c-2; until then the files button stays hidden.
const schema = computed(() => (data.value ? { ...data.value.schema, entities: data.value.schema.entities.map((entity) => ({ ...entity, attachments: null })) } : null));
const entity = computed(() => {
    const entities = schema.value?.entities ?? [];
    return (entities.find((item) => item.path === route.params.entity) ?? entities[0])?.name ?? null;
});

// The app's texts, as a code module's locale files would give them.
watch(data, (value) => {
    if (!value?.texts) return;
    for (const [locale, texts] of Object.entries(value.texts)) {
        i18n.messages[locale] = { ...(i18n.messages[locale] ?? {}), [value.schema.key]: texts };
    }
}, { immediate: true });
</script>

<template>
    <GeneratedListPage v-if="schema && entity" :key="`${app}/${entity}`" :schema="schema" :entity="entity" :api-base="base" :preloaded="data" />
    <PageFrame
        v-else
        :title="t('nocode.app.title')"
        guide="nocode.guide.apps"
        :resource="setup"
        :empty="{ when: !!data, title: t('nocode.app.empty_title'), text: t('nocode.app.empty_text') }"
        :not-found="{ title: t('nocode.app.missing_title'), text: t('nocode.app.missing_text') }"
    />
</template>
