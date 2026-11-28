<script setup>
import { computed, reactive, ref } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { Blocks, ChevronRight, Download, FileUp, Plus, Rocket, Sparkles } from 'lucide-vue-next';
import { PageFrame, AppButton, AppDialog, AppField, AppSegmented, TranslatedFields } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import { api } from '@/lib/http';
import { useResource } from '@/lib/useResource';
import { formatDateTime } from '@/lib/format';
import { i18n, t } from '@/lib/i18n';
import { toast } from '@/lib/toast';
import { NAME, labelOf, rememberAiNotes } from '@/lib/studio';

/**
 * The module Studio (VB-3b): the platform's own blueprints. A new one starts
 * empty, from a blueprint file, or from a module made from a blueprint; each
 * opens in the editor. House partner owners only (the API checks it).
 * VB-4: or the AI drafts it from a description; nothing is generated.
 */
const router = useRouter();
const list = useResource(() => api('/api/partner/studio/blueprints'));
const catalogue = useResource(() => api('/api/partner/studio/catalogue'));
const rows = computed(() => list.data.value?.data ?? []);
const modules = computed(() => catalogue.data.value?.data?.modules ?? []);

const start = reactive({ open: false, how: 'empty', key: '', name: { en: '', bn: '' }, module: '', file: null, fileName: '', description: '' });
const AI_MAX = 4000;
const errors = ref({});
const busy = ref(false);
const keyOk = computed(() => NAME.test(start.key) && start.key.length >= 2);

function openStart() {
    Object.assign(start, { open: true, how: 'empty', key: '', name: { en: '', bn: '' }, module: '', file: null, fileName: '', description: '' });
    errors.value = {};
}

async function readFile(event) {
    const file = event.target.files?.[0];
    start.file = null;
    start.fileName = file?.name ?? '';
    if (!file) return;
    if (file.size > 262144) {
        toast.error(t('studio.start.file_too_big'));
        return;
    }
    try {
        const parsed = JSON.parse(await file.text());
        if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) throw new Error('shape');
        start.file = parsed;
    } catch {
        toast.error(t('studio.start.file_bad'));
    }
}

async function create() {
    const ai = start.how === 'ai';
    const body = ai ? { description: start.description }
        : start.how === 'file' ? { blueprint: start.file }
            : start.how === 'module' ? { from_module: start.module }
                : { key: start.key, name: start.name };
    busy.value = true;
    errors.value = {};
    try {
        const response = await api(ai ? '/api/partner/studio/blueprints/ai' : '/api/partner/studio/blueprints', { method: 'POST', body });
        if (ai) rememberAiNotes(response.data.id, response.data.ai);
        toast.success(response.message);
        start.open = false;
        router.push(`/partner/studio/${response.data.id}`);
    } catch (error) {
        errors.value = error.errors ?? {};
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

const describedEnough = computed(() => start.description.trim().length >= 10);
const canCreate = computed(() => (start.how === 'ai' ? describedEnough.value : start.how === 'empty' ? keyOk.value && start.name.en && start.name.bn : start.how === 'file' ? !!start.file : !!start.module));
const hows = computed(() => [
    { value: 'empty', label: t('studio.start.empty'), icon: Plus },
    { value: 'file', label: t('studio.start.file'), icon: FileUp },
    { value: 'module', label: t('studio.start.module'), icon: Download },
    { value: 'ai', label: t('studio.start.ai'), icon: Sparkles },
]);

const exported = computed(() => ({
    module: 'partner',
    page: 'partner.studio',
    columns: [
        { key: 'key', label: t('studio.list.key') },
        { key: 'name', label: t('studio.list.name'), value: (row) => labelOf(row.name, i18n.locale) },
        { key: 'entities', label: t('studio.list.entities'), type: 'number' },
        { key: 'version', label: t('studio.list.version'), type: 'number' },
        { key: 'generated_at', label: t('studio.list.generated_at'), value: (row) => (row.generated_at ? formatDateTime(row.generated_at) : '') },
        { key: 'updated_at', label: t('studio.list.updated_at'), value: (row) => formatDateTime(row.updated_at) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="studio.guide.list" :title="t('studio.list.title')" :description="t('studio.list.text')" :resource="list"
               :empty="{ when: !rows.length, icon: Blocks, title: t('studio.list.empty_title'), text: t('studio.list.empty_text') }" :export="exported">
        <template #actions>
            <AppButton :icon="Rocket" @click="router.push('/partner/studio/publications')">{{ t('studio.list.publications') }}</AppButton>
            <AppButton variant="primary" :icon="Plus" @click="openStart">{{ t('studio.list.new') }}</AppButton>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id">
                    <RouterLink :to="`/partner/studio/${row.id}`" class="flex items-center gap-3 px-5 py-4 transition hover:bg-subtle/60">
                        <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-brand-soft text-brand-text"><Blocks class="size-4" aria-hidden="true" /></span>
                        <div class="min-w-0 flex-1">
                            <p class="flex flex-wrap items-center gap-2 text-[13.5px] font-medium text-fg">
                                {{ labelOf(row.name, i18n.locale) || row.key }}
                                <code dir="ltr" class="rounded bg-subtle px-1.5 py-0.5 text-[11.5px] text-muted">{{ row.key }}</code>
                                <AppBadge v-if="row.generated_at" tone="ok">{{ t('studio.list.made') }}</AppBadge>
                            </p>
                            <p class="mt-0.5 text-[12.5px] text-muted">
                                {{ t('studio.list.summary', { entities: row.entities, version: row.version, when: formatDateTime(row.updated_at) }) }}
                            </p>
                        </div>
                        <ChevronRight class="size-4 shrink-0 text-faint rtl:rotate-180" aria-hidden="true" />
                    </RouterLink>
                </li>
            </ul>
        </section>

        <AppDialog :open="start.open" :title="t('studio.start.title')" :description="t('studio.start.text')" @close="start.open = false">
            <form class="grid gap-4" @submit.prevent="create">
                <AppSegmented v-model="start.how" :options="hows" :label="t('studio.start.how')" block size="sm" />

                <template v-if="start.how === 'empty'">
                    <AppField :label="t('studio.info.key')" :hint="t('studio.info.key_hint')" :error="errors.key?.[0]" v-slot="{ id }">
                        <input :id="id" v-model.trim="start.key" class="field-input font-mono" dir="ltr" maxlength="31" required autocomplete="off" />
                    </AppField>
                    <TranslatedFields v-model="start.name" :label="t('studio.info.name')" required :maxlength="100" :errors="errors" error-prefix="name" />
                </template>

                <AppField v-else-if="start.how === 'file'" :label="t('studio.start.file_label')" :hint="start.fileName || t('studio.start.file_hint')" v-slot="{ id }">
                    <input :id="id" type="file" accept="application/json,.json" class="field-input" @change="readFile" />
                </AppField>

                <template v-else-if="start.how === 'ai'">
                    <AppField :label="t('studio.start.ai_label')" :hint="t('studio.start.ai_hint', { count: start.description.length, max: AI_MAX })" :error="errors.description?.[0]" v-slot="{ id }">
                        <textarea :id="id" v-model="start.description" class="field-input min-h-36" :maxlength="AI_MAX" required :placeholder="t('studio.start.ai_placeholder')" :disabled="busy" />
                    </AppField>
                    <p class="text-[12.5px] text-muted" role="status">{{ busy ? t('studio.start.ai_busy') : t('studio.start.ai_note') }}</p>
                </template>

                <AppField v-else :label="t('studio.start.module_label')" :hint="t('studio.start.module_hint')" :error="errors.from_module?.[0]" v-slot="{ id }">
                    <select :id="id" v-model="start.module" class="field-input" required>
                        <option value="" disabled>{{ t('studio.start.module_pick') }}</option>
                        <option v-for="module in modules" :key="module.key" :value="module.key">{{ labelOf(module.name, i18n.locale) }} ({{ module.key }})</option>
                    </select>
                </AppField>

                <div class="flex justify-end gap-2">
                    <AppButton @click="start.open = false">{{ t('studio.cancel') }}</AppButton>
                    <AppButton type="submit" variant="primary" :loading="busy" :disabled="!canCreate">{{ t('studio.start.go') }}</AppButton>
                </div>
            </form>
        </AppDialog>
    </PageFrame>
</template>
