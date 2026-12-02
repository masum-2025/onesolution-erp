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
const schema = computed(() => data.value?.schema ?? null);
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
    <div v-if="schema && entity">
        <!-- VB-6d: the app is being moved into a code module; read-only here until its records move. -->
        <p v-if="data.promoted" role="status" class="mx-auto mb-3 max-w-6xl rounded-xl border border-warn/25 bg-warn-soft px-4 py-3 text-[12.5px] text-fg">{{ t('nocode.app.promoted') }}</p>
        <GeneratedListPage :key="`${app}/${entity}`" :schema="schema" :entity="entity" :api-base="base" :preloaded="data" />
    </div>
    <PageFrame
        v-else
        :title="t('nocode.app.title')"
        guide="nocode.guide.apps"
        :resource="setup"
        :empty="{ when: !!data, title: t('nocode.app.empty_title'), text: t('nocode.app.empty_text') }"
        :not-found="{ title: t('nocode.app.missing_title'), text: t('nocode.app.missing_text') }"
    />
</template>
