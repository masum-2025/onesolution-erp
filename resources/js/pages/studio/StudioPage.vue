<script setup>
import { computed, reactive, ref } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { Blocks, ChevronRight, Download, FileUp, LayoutTemplate, Package, PackageOpen, Plus, Rocket, Sparkles } from 'lucide-vue-next';
import { PageFrame, AppButton, AppDialog, AppField, AppSegmented, TranslatedFields } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import { api } from '@/lib/http';
import { useResource } from '@/lib/useResource';
import { formatDateTime } from '@/lib/format';
import { i18n, t } from '@/lib/i18n';
import { toast } from '@/lib/toast';
import { downloadText } from '@/lib/csv';
import { NAME, labelOf, rememberAiNotes } from '@/lib/studio';

/**
 * The module Studio (VB-3b): the platform's own blueprints. A new one starts
 * empty, from a blueprint file, or from a module made from a blueprint; each
 * opens in the editor. House partner owners only (the API checks it).
 * VB-4: or the AI drafts it from a description; nothing is generated.
 * VB-6a: or a copy of a ready sector template (loaded when the dialog first opens).
 * VB-6b: blueprints go out as one package file and come back as new drafts
 * (looked at first: new keys, damage, problems, missing modules).
 */
const router = useRouter();
const list = useResource(() => api('/api/partner/studio/blueprints'));
const catalogue = useResource(() => api('/api/partner/studio/catalogue'));
const rows = computed(() => list.data.value?.data ?? []);
const isHouse = computed(() => catalogue.data.value?.data?.is_house === true);
const modules = computed(() => catalogue.data.value?.data?.modules ?? []);

const start = reactive({ open: false, how: 'template', key: '', name: { en: '', bn: '' }, module: '', file: null, fileName: '', description: '', template: '', sector: '' });
const templates = reactive({ state: 'idle', rows: [], sectors: {} });
const shownTemplates = computed(() => templates.rows.filter((row) => !start.sector || row.sectors.includes('*') || row.sectors.includes(start.sector)));

async function loadTemplates() {
    if (templates.state === 'ready' || templates.state === 'loading') return;
    templates.state = 'loading';
    try {
        const response = await api('/api/partner/studio/templates');
        Object.assign(templates, { state: 'ready', rows: response.data ?? [], sectors: response.sectors ?? {} });
    } catch {
        templates.state = 'failed';
    }
}
// VB-6b: packages. Chosen rows go out as one file; a file comes in after a look.
const PACKAGE_MAX = 1048576;
const chosen = ref([]);
const exporting = ref(false);
const pkg = reactive({ text: '', fileName: '', state: 'idle', items: [], keys: [] });
const importable = (item) => !item.damaged && !item.problems.length;

async function exportPackage() {
    exporting.value = true;
    try {
        const response = await api('/api/partner/studio/packages/export', { method: 'POST', body: { ids: chosen.value } });
        downloadText(response.data.filename, response.data.package, 'application/json;charset=utf-8');
        chosen.value = [];
    } catch (error) {
        toast.error(error.message);
    } finally {
        exporting.value = false;
    }
}

async function readPackage(event) {
    const file = event.target.files?.[0];
    Object.assign(pkg, { text: '', fileName: file?.name ?? '', state: 'idle', items: [], keys: [] });
    if (!file) return;
    if (file.size > PACKAGE_MAX) {
        toast.error(t('studio.package.too_big'));
        return;
    }
    pkg.text = await file.text();
    pkg.state = 'loading';
    try {
        const response = await api('/api/partner/studio/packages/inspect', { method: 'POST', body: { package: pkg.text } });
        pkg.items = response.data.items;
        pkg.keys = pkg.items.filter(importable).map((item) => item.key);
        pkg.state = 'ready';
    } catch (error) {
        pkg.state = 'failed';
        toast.error(error.message);
    }
}

async function importPackage() {
    busy.value = true;
    try {
        const response = await api('/api/partner/studio/packages/import', { method: 'POST', body: { package: pkg.text, keys: pkg.keys } });
        toast.success(response.message);
        start.open = false;
        if (response.data.length === 1) router.push(`/partner/studio/${response.data[0].id}`);
        else list.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

const AI_MAX = 4000;
const errors = ref({});
const busy = ref(false);
const keyOk = computed(() => NAME.test(start.key) && start.key.length >= 2);

function openStart() {
    Object.assign(start, { open: true, how: 'template', key: '', name: { en: '', bn: '' }, module: '', file: null, fileName: '', description: '', template: '', sector: '' });
    Object.assign(pkg, { text: '', fileName: '', state: 'idle', items: [], keys: [] });
    errors.value = {};
    loadTemplates();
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
    if (start.how === 'package') return importPackage();
    const ai = start.how === 'ai';
    const body = ai ? { description: start.description }
        : start.how === 'template' ? { from_template: start.template }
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
const canCreate = computed(() => (start.how === 'package' ? pkg.state === 'ready' && pkg.keys.length > 0 : start.how === 'ai' ? describedEnough.value : start.how === 'template' ? !!start.template : start.how === 'empty' ? keyOk.value && start.name.en && start.name.bn : start.how === 'file' ? !!start.file : !!start.module));
const hows = computed(() => [
    { value: 'template', label: t('studio.start.template'), icon: LayoutTemplate },
    { value: 'empty', label: t('studio.start.empty'), icon: Plus },
    { value: 'file', label: t('studio.start.file'), icon: FileUp },
    { value: 'package', label: t('studio.start.package'), icon: PackageOpen },
    // Reading a module back and the AI draft stay the house's own (VB-6c).
    ...(isHouse.value ? [
        { value: 'module', label: t('studio.start.module'), icon: Download },
        { value: 'ai', label: t('studio.start.ai'), icon: Sparkles },
    ] : []),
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
            <AppButton :icon="Package" :disabled="!chosen.length" :loading="exporting" @click="exportPackage">
                {{ chosen.length ? t('studio.package.export_count', { count: chosen.length }) : t('studio.package.export') }}
            </AppButton>
            <AppButton :icon="Rocket" @click="router.push('/partner/studio/publications')">{{ t('studio.list.publications') }}</AppButton>
            <AppButton variant="primary" :icon="Plus" @click="openStart">{{ t('studio.list.new') }}</AppButton>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id" class="flex items-center">
                    <label class="grid shrink-0 place-items-center self-stretch ps-5" :title="t('studio.package.choose')">
                        <input v-model="chosen" type="checkbox" :value="row.id" :aria-label="t('studio.package.choose_one', { name: labelOf(row.name, i18n.locale) || row.key })" />
                    </label>
                    <RouterLink :to="`/partner/studio/${row.id}`" class="flex min-w-0 flex-1 items-center gap-3 px-5 py-4 transition hover:bg-subtle/60">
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

                <template v-if="start.how === 'template'">
                    <p v-if="templates.state === 'loading' || templates.state === 'idle'" class="text-[12.5px] text-muted" role="status">{{ t('studio.start.template_loading') }}</p>
                    <div v-else-if="templates.state === 'failed'" class="flex items-center justify-between gap-3 rounded-xl border border-bad/20 bg-bad-soft px-3.5 py-2.5 text-[12.5px] text-fg-2" role="alert">
                        {{ t('studio.start.template_failed') }}
                        <AppButton size="sm" @click="templates.state = 'idle'; loadTemplates()">{{ t('core.actions.retry') }}</AppButton>
                    </div>
                    <template v-else>
                        <AppField :label="t('studio.start.template_sector')" v-slot="{ id }">
                            <select :id="id" v-model="start.sector" class="field-input">
                                <option value="">{{ t('studio.start.template_all') }}</option>
                                <option v-for="(name, key) in templates.sectors" :key="key" :value="key">{{ labelOf(name, i18n.locale) }}</option>
                            </select>
                        </AppField>
                        <fieldset class="grid gap-2" :aria-describedby="'template-hint'">
                            <legend class="mb-1 text-[13px] font-medium text-fg">{{ t('studio.start.template_label') }}</legend>
                            <p v-if="!shownTemplates.length" class="text-[12.5px] text-muted">{{ t('studio.start.template_none') }}</p>
                            <label v-for="row in shownTemplates" :key="row.id"
                                   class="flex cursor-pointer items-start gap-3 rounded-lg border px-3 py-2.5 transition"
                                   :class="start.template === row.id ? 'border-brand bg-brand-soft/60' : 'border-line hover:bg-subtle/60'">
                                <input v-model="start.template" type="radio" name="template" :value="row.id" class="mt-1" />
                                <span class="min-w-0 flex-1">
                                    <span class="block text-[13.5px] font-medium text-fg">{{ labelOf(row.name, i18n.locale) }}</span>
                                    <span class="mt-0.5 block text-[12.5px] text-muted">{{ labelOf(row.description, i18n.locale) }}</span>
                                    <span class="mt-1.5 flex flex-wrap gap-1.5">
                                        <AppBadge>{{ t('studio.start.template_summary', { entities: row.entities }) }}</AppBadge>
                                        <AppBadge v-if="row.sectors.includes('*')" tone="ok">{{ t('studio.start.template_any') }}</AppBadge>
                                        <template v-else><AppBadge v-for="sector in row.sectors" :key="sector">{{ labelOf(templates.sectors[sector], i18n.locale) || sector }}</AppBadge></template>
                                    </span>
                                </span>
                            </label>
                        </fieldset>
                        <p id="template-hint" class="text-[12.5px] text-muted">{{ t('studio.start.template_hint') }}</p>
                        <p v-if="errors.from_template" class="text-[12.5px] text-bad" role="alert">{{ errors.from_template[0] }}</p>
                    </template>
                </template>

                <template v-else-if="start.how === 'empty'">
                    <AppField :label="t('studio.info.key')" :hint="t('studio.info.key_hint')" :error="errors.key?.[0]" v-slot="{ id }">
                        <input :id="id" v-model.trim="start.key" class="field-input font-mono" dir="ltr" maxlength="31" required autocomplete="off" />
                    </AppField>
                    <TranslatedFields v-model="start.name" :label="t('studio.info.name')" required :maxlength="100" :errors="errors" error-prefix="name" />
                </template>

                <AppField v-else-if="start.how === 'file'" :label="t('studio.start.file_label')" :hint="start.fileName || t('studio.start.file_hint')" v-slot="{ id }">
                    <input :id="id" type="file" accept="application/json,.json" class="field-input" @change="readFile" />
                </AppField>

                <template v-else-if="start.how === 'package'">
                    <AppField :label="t('studio.package.file_label')" :hint="pkg.fileName || t('studio.package.file_hint')" v-slot="{ id }">
                        <input :id="id" type="file" accept=".ospkg.json,application/json,.json" class="field-input" @change="readPackage" />
                    </AppField>
                    <p v-if="pkg.state === 'loading'" class="text-[12.5px] text-muted" role="status">{{ t('studio.package.looking') }}</p>
                    <p v-else-if="pkg.state === 'failed'" class="rounded-xl border border-bad/20 bg-bad-soft px-3.5 py-2.5 text-[12.5px] text-fg-2" role="alert">{{ t('studio.package.failed') }}</p>
                    <fieldset v-else-if="pkg.state === 'ready'" class="grid gap-2">
                        <legend class="mb-1 text-[13px] font-medium text-fg">{{ t('studio.package.items') }}</legend>
                        <label v-for="item in pkg.items" :key="item.key"
                               class="flex items-start gap-3 rounded-lg border px-3 py-2.5"
                               :class="importable(item) ? 'cursor-pointer border-line hover:bg-subtle/60' : 'border-bad/30 bg-bad-soft/40'">
                            <input v-model="pkg.keys" type="checkbox" :value="item.key" :disabled="!importable(item)" class="mt-1" />
                            <span class="min-w-0 flex-1">
                                <span class="block text-[13.5px] font-medium text-fg">{{ labelOf(item.name, i18n.locale) || item.key }}</span>
                                <span class="mt-0.5 block text-[12.5px] text-muted">
                                    <template v-if="item.new_key === item.key">{{ t('studio.package.key_same', { key: item.key }) }}</template>
                                    <template v-else>{{ t('studio.package.key_new', { key: item.key, new: item.new_key }) }}</template>
                                    · {{ t('studio.start.template_summary', { entities: item.entities }) }}
                                </span>
                                <span v-if="item.damaged" class="mt-1 block text-[12.5px] text-bad">{{ t('studio.package.damaged') }}</span>
                                <span v-if="item.missing_modules.length" class="mt-1 block text-[12.5px] text-bad">{{ t('studio.package.missing', { modules: item.missing_modules.join(', ') }) }}</span>
                                <details v-if="item.problems.length" class="mt-1 text-[12.5px] text-bad">
                                    <summary class="cursor-pointer">{{ t('studio.package.problems', { count: item.problems.length }) }}</summary>
                                    <ul class="mt-1 list-disc ps-5" dir="ltr"><li v-for="(problem, i) in item.problems" :key="i">{{ problem }}</li></ul>
                                </details>
                            </span>
                        </label>
                        <p class="text-[12.5px] text-muted">{{ t('studio.package.hint') }}</p>
                    </fieldset>
                </template>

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
