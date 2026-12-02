<script setup>
import { computed, provide, ref, watch } from 'vue';
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router';
import { AlertTriangle, ArrowLeft, CheckCircle2, Download, FileSearch, Hammer, Rocket, Save, Sparkles, Trash2, SearchX, X } from 'lucide-vue-next';
import { PageFrame, AppButton, AppTabs } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import { api } from '@/lib/http';
import { useResource } from '@/lib/useResource';
import { downloadText } from '@/lib/csv';
import { confirmAction } from '@/lib/dialogs';
import { formatDateTime } from '@/lib/format';
import { i18n, t } from '@/lib/i18n';
import { toast } from '@/lib/toast';
import { aiNotesOf, entityOf, forgetAiNotes, labelOf, normalize, tabOf } from '@/lib/studio';
import StudioInfoTab from './parts/StudioInfoTab.vue';
import StudioEntitiesTab from './parts/StudioEntitiesTab.vue';
import StudioListTab from './parts/StudioListTab.vue';
import StudioWorkflowTab from './parts/StudioWorkflowTab.vue';
import StudioBlocksTab from './parts/StudioBlocksTab.vue';
import StudioAutomationsTab from './parts/StudioAutomationsTab.vue';
import StudioAccessTab from './parts/StudioAccessTab.vue';
import StudioRulesTab from './parts/StudioRulesTab.vue';
import StudioPreviewTab from './parts/StudioPreviewTab.vue';
import StudioMapTab from './parts/StudioMapTab.vue';
import StudioGenerateDialog from './parts/StudioGenerateDialog.vue';
import StudioPublishDialog from './parts/StudioPublishDialog.vue';
import EntityPicker from './parts/EntityPicker.vue';

/**
 * The Studio's editor (VB-3b): one blueprint, edited in tabs (module, its
 * kinds of record and their fields, list, workflow, blocks, access and menu,
 * rules). Saved whole against the version it was opened at; after each save
 * the server checks it and every problem shows next to its place. VB-3c adds
 * a live preview, the module map and "Make code" (a developer machine only).
 */
const route = useRoute();
const router = useRouter();
const record = useResource(() => api(`/api/partner/studio/blueprints/${route.params.id}`));
const catalogue = useResource(() => api('/api/partner/studio/catalogue'));
const saved = computed(() => record.data.value?.data ?? null);

const draft = ref(null);
const savedJson = ref('');
const problems = ref(null);
const busy = ref(false);
const tab = ref('info');
const entity = ref('');

watch(saved, (value) => {
    if (!value) return;
    draft.value = normalize(value.blueprint);
    savedJson.value = JSON.stringify(draft.value);
    if (!entity.value || !draft.value.entities[entity.value]) entity.value = Object.keys(draft.value.entities)[0] ?? '';
}, { immediate: true });

// VB-4: a draft the AI just made shows its assumptions and questions until closed, and is checked at once.
const aiNotes = ref(aiNotesOf(route.params.id));
function closeAiNotes() {
    forgetAiNotes(route.params.id);
    aiNotes.value = null;
}
watch(saved, (value) => {
    if (value && aiNotes.value && problems.value === null) check();
}, { immediate: true });

const dirty = computed(() => !!draft.value && JSON.stringify(draft.value) !== savedJson.value);
const entityNames = computed(() => Object.keys(draft.value?.entities ?? {}));

// VB-6c: a partner's Studio makes no code; only the house sees "Make code".
const isHouse = computed(() => catalogue.data.value?.data?.is_house === true);
provide('studio', { problems, catalogue: computed(() => catalogue.data.value?.data ?? null) });

const count = (name) => (problems.value ?? []).filter((problem) => tabOf(problem.path) === name).length || undefined;
const tabs = computed(() => [
    { key: 'info', label: t('studio.tabs.info'), count: count('info') },
    { key: 'entities', label: t('studio.tabs.entities'), count: count('entities') },
    { key: 'list', label: t('studio.tabs.list'), count: count('list') },
    { key: 'workflow', label: t('studio.tabs.workflow'), count: count('workflow') },
    { key: 'blocks', label: t('studio.tabs.blocks'), count: count('blocks') },
    { key: 'automations', label: t('studio.tabs.automations'), count: count('automations') },
    { key: 'access', label: t('studio.tabs.access') },
    { key: 'rules', label: t('studio.tabs.rules'), count: count('rules') },
    { key: 'preview', label: t('studio.tabs.preview') },
    { key: 'map', label: t('studio.tabs.map') },
]);
const perEntity = computed(() => ['entities', 'list', 'workflow', 'blocks', 'automations', 'preview'].includes(tab.value));

const generating = ref(false);
// VB-5a: "Publish as an app" sends the saved draft for another owner's approval.
const publishing = ref(false);
// Why "Make code" is off now (unsaved changes or problems), else empty.
const generateBlocked = computed(() => (dirty.value ? t('studio.generate.blocked_unsaved') : problems.value?.length ? t('studio.generate.blocked_problems') : ''));

async function check() {
    try {
        const response = await api(`/api/partner/studio/blueprints/${route.params.id}/check`, { method: 'POST' });
        problems.value = response.data.problems;
    } catch (error) {
        toast.error(error.message);
    }
}

async function save() {
    busy.value = true;
    try {
        const response = await api(`/api/partner/studio/blueprints/${route.params.id}`, { method: 'PUT', body: { blueprint: draft.value, base_version: saved.value.version } });
        record.data.value = { data: response.data };
        toast.success(response.message);
        await check();
    } catch (error) {
        toast.error(error.message);
        if (error.status === 409) {
            const reload = await confirmAction({ title: t('studio.editor.conflict_title'), message: t('studio.editor.conflict_text'), danger: true, confirmLabel: t('studio.editor.reload') });
            if (reload) {
                savedJson.value = JSON.stringify(draft.value);
                record.reload();
            }
        }
    } finally {
        busy.value = false;
    }
}

function download() {
    downloadText(`${draft.value.key}.blueprint.json`, `${JSON.stringify(draft.value, null, 4)}\n`, 'application/json;charset=utf-8');
}

async function remove() {
    const ok = await confirmAction({
        title: t('studio.editor.delete_title'),
        message: t('studio.editor.delete_text', { key: saved.value.key }),
        danger: true,
        typeToConfirm: saved.value.key,
        confirmLabel: t('studio.editor.delete'),
    });
    if (!ok) return;
    try {
        const response = await api(`/api/partner/studio/blueprints/${route.params.id}`, { method: 'DELETE' });
        toast.success(response.message);
        savedJson.value = JSON.stringify(draft.value);
        router.push('/partner/studio');
    } catch (error) {
        toast.error(error.message);
    }
}

/** A problem's "Show": its tab and its kind of record. */
function show(problem) {
    const where = tabOf(problem.path);
    if (where) tab.value = where;
    const name = entityOf(problem.path);
    if (name && draft.value.entities[name]) entity.value = name;
}

onBeforeRouteLeave(async () => {
    if (!dirty.value) return true;
    return !!(await confirmAction({ title: t('studio.editor.unsaved_title'), message: t('studio.editor.unsaved_text'), danger: true, confirmLabel: t('studio.editor.discard') }));
});

// The first look: what is wrong already.
watch(() => saved.value?.id, (id) => { if (id) check(); }, { immediate: true });
</script>

<template>
    <PageFrame guide="studio.guide.editor" :title="saved ? (labelOf(saved.name, i18n.locale) || saved.key) : ''" :description="saved ? t('studio.editor.text', { key: saved.key, version: saved.version }) : ''"
               :resource="record" width="xl" :not-found="{ icon: SearchX, title: t('studio.editor.not_found') }">
        <template #before>
            <AppButton variant="ghost" size="sm" :icon="ArrowLeft" to="/partner/studio" class="mb-2">{{ t('studio.editor.back') }}</AppButton>
        </template>
        <template #actions>
            <AppButton :icon="Download" :disabled="!draft" @click="download">{{ t('studio.editor.download') }}</AppButton>
            <AppButton :icon="Rocket" :disabled="!saved || !!generateBlocked" :title="generateBlocked || undefined" @click="publishing = true">{{ t('studio.editor.publish') }}</AppButton>
            <AppButton v-if="isHouse" :icon="Hammer" :disabled="!saved || !!generateBlocked" :title="generateBlocked || undefined" @click="generating = true">{{ t('studio.editor.make_code') }}</AppButton>
            <AppButton :icon="Trash2" variant="danger-soft" :disabled="!saved" @click="remove">{{ t('studio.editor.delete') }}</AppButton>
            <AppButton :icon="Save" variant="primary" :loading="busy" :disabled="!dirty" @click="save">{{ t('studio.editor.save') }}</AppButton>
        </template>

        <template v-if="draft">
            <div class="mb-4 flex flex-wrap items-center gap-2 text-[12.5px]">
                <AppBadge :tone="saved.mode === 'update' ? 'brand' : 'neutral'">{{ t(`studio.editor.mode.${saved.mode}`) }}</AppBadge>
                <AppBadge v-if="dirty" tone="warn">{{ t('studio.editor.unsaved') }}</AppBadge>
                <span v-if="saved.generated_at" class="text-muted">{{ t('studio.editor.generated', { when: formatDateTime(saved.generated_at) }) }}</span>
                <AppButton size="sm" variant="ghost" :icon="FileSearch" :disabled="dirty" class="ms-auto" @click="check">{{ t('studio.editor.check') }}</AppButton>
            </div>

            <section v-if="aiNotes" class="card mb-4 border-brand/40 p-4" role="note" data-test="ai-notes">
                <div class="flex items-start gap-2">
                    <Sparkles class="mt-0.5 size-4 shrink-0 text-brand-text" aria-hidden="true" />
                    <div class="min-w-0 flex-1">
                        <h2 class="text-[14px] font-semibold">{{ t('studio.ai.notes_title') }}</h2>
                        <p class="mt-1 text-[12.5px] text-muted">{{ t('studio.ai.notes_text') }}</p>
                    </div>
                    <AppButton size="sm" variant="ghost" :icon="X" :aria-label="t('studio.ai.notes_close')" @click="closeAiNotes" />
                </div>
                <div v-if="aiNotes.assumptions.length" class="mt-3">
                    <h3 class="text-[12.5px] font-semibold text-fg-2">{{ t('studio.ai.assumptions') }}</h3>
                    <ul class="mt-1 list-disc ps-5 text-[13px]"><li v-for="(note, index) in aiNotes.assumptions" :key="index">{{ note }}</li></ul>
                </div>
                <div v-if="aiNotes.questions.length" class="mt-3">
                    <h3 class="text-[12.5px] font-semibold text-fg-2">{{ t('studio.ai.questions') }}</h3>
                    <ul class="mt-1 list-disc ps-5 text-[13px]"><li v-for="(note, index) in aiNotes.questions" :key="index">{{ note }}</li></ul>
                </div>
            </section>

            <section v-if="problems && problems.length" class="card mb-4 border-warn/40 p-4" role="status">
                <h2 class="flex items-center gap-2 text-[14px] font-semibold"><AlertTriangle class="size-4 text-warn" aria-hidden="true" />{{ t('studio.problems.title', { count: problems.length }) }}</h2>
                <p class="mt-1 text-[12.5px] text-muted">{{ dirty ? t('studio.problems.stale') : t('studio.problems.text') }}</p>
                <ul class="mt-3 grid max-h-64 gap-1.5 overflow-y-auto text-[13px]">
                    <li v-for="(problem, index) in problems" :key="index" class="flex items-start gap-2">
                        <code v-if="problem.path" dir="ltr" class="shrink-0 rounded bg-subtle px-1.5 py-0.5 text-[11.5px]">{{ problem.path }}</code>
                        <span dir="ltr" class="min-w-0 flex-1 text-fg-2">{{ problem.message }}</span>
                        <AppButton v-if="tabOf(problem.path)" size="sm" variant="ghost" @click="show(problem)">{{ t('studio.problems.show') }}</AppButton>
                    </li>
                </ul>
            </section>
            <p v-else-if="problems" class="card mb-4 flex items-center gap-2 p-4 text-[13px]" role="status">
                <CheckCircle2 class="size-4 text-ok" aria-hidden="true" />{{ t('studio.problems.none') }}
            </p>

            <AppTabs v-model="tab" :tabs="tabs" :label="t('studio.tabs.label')" class="mb-4" />

            <EntityPicker v-if="perEntity && tab !== 'entities'" v-model="entity" :entities="draft.entities" class="mb-4" />

            <StudioInfoTab v-if="tab === 'info'" :blueprint="draft" />
            <StudioEntitiesTab v-else-if="tab === 'entities'" v-model:entity="entity" :blueprint="draft" />
            <template v-else-if="perEntity && !entityNames.length">
                <p class="card p-5 text-[13.5px] text-muted">{{ t('studio.entities.none_yet') }}</p>
            </template>
            <StudioListTab v-else-if="tab === 'list'" :blueprint="draft" :entity="entity" />
            <StudioWorkflowTab v-else-if="tab === 'workflow'" :blueprint="draft" :entity="entity" />
            <StudioBlocksTab v-else-if="tab === 'blocks'" :blueprint="draft" :entity="entity" />
            <StudioAutomationsTab v-else-if="tab === 'automations'" :blueprint="draft" :entity="entity" />
            <StudioAccessTab v-else-if="tab === 'access'" :blueprint="draft" :summary="saved.summary" :dirty="dirty" />
            <StudioRulesTab v-else-if="tab === 'rules'" :blueprint="draft" />
            <StudioPreviewTab v-else-if="tab === 'preview'" :blueprint="draft" :entity="entity" />
            <StudioMapTab v-else-if="tab === 'map'" :id="saved.id" :version="saved.version" :dirty="dirty" />
            <p v-if="generateBlocked && saved" class="mt-4 text-[12.5px] text-muted">{{ generateBlocked }}</p>
        </template>
        <StudioPublishDialog v-if="saved" :open="publishing" :id="saved.id" :version="saved.version" @close="publishing = false" @problems="(list) => (problems = list)" />
        <StudioGenerateDialog v-if="saved && isHouse" :open="generating" :id="saved.id" :blueprint-key="saved.key" @close="generating = false" @generated="record.reload()" />
    </PageFrame>
</template>
