<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Calculator, ExternalLink, FilePlus2, Paperclip, Plus, Rocket, Ruler, Save, Trash2, Upload } from 'lucide-vue-next';
import { AppBadge, AppButton, AppTabs, PageFrame, confirmAction, newOpId, toast } from '@/ui';
import { appUrl } from '@/lib/basePath';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { productDevApi } from '../api';
import SampleDialog from '../components/SampleDialog.vue';
import SpecSheet from '../components/SpecSheet.vue';
import { day, FILE_KINDS, fileSize, firstError, money, statusTone } from '../lib';

/**
 * One style (FactoryErp's) in product development: its tech pack versions
 * (spec sheet and files; changed while a draft, released once agreed), its
 * samples, and its cost sheets (for who costs or approves). Every button
 * is checked by the server again.
 */
const dev = productDevApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const styleId = computed(() => route.params.id);
const seesCosts = can('product_dev.cost') || can('product_dev.approve');
const tab = ref(route.query.tab ?? 'tech_pack');
const tabs = computed(() => [
    { key: 'tech_pack', label: t('product_dev.style.tech_pack') },
    { key: 'samples', label: t('product_dev.samples.title') },
    ...(seesCosts ? [{ key: 'costs', label: t('product_dev.sheets.title') }] : []),
]);
watch(tab, (value) => router.replace({ query: { tab: value } }));

const packs = useResource(() => dev.techPacks(styleId.value));
const style = computed(() => packs.data.value?.meta?.style ?? null);
const versions = computed(() => packs.data.value?.data ?? []);
const chosen = ref(null);
const pack = computed(() => versions.value.find((row) => row.id === chosen.value) ?? versions.value[0] ?? null);
const sizes = computed(() => style.value?.variant_values?.[0]?.values ?? []);
const hasDraft = computed(() => versions.value.some((row) => row.status === 'draft'));
const busy = ref(null);
const errors = ref({});

// The spec sheet and note being edited (a copy of the draft's).
const specs = ref(null);
const note = ref('');
watch(pack, (value) => {
    specs.value = value?.specs ? JSON.parse(JSON.stringify(value.specs)) : { unit: 'cm', points: [] };
    note.value = value?.note ?? '';
    errors.value = {};
}, { immediate: true });

async function run(name, call, done) {
    busy.value = name;
    errors.value = {};
    try {
        const result = await call();
        if (done) toast.success(done);
        return result;
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length || error.status === 409) toast.error(error.message);
        if (error.code === 'version_conflict') packs.reload();
        return null;
    } finally {
        busy.value = null;
    }
}

async function newVersion() {
    const result = await run('new', () => dev.createTechPack(styleId.value, { op_id: newOpId() }), t('product_dev.tech_pack.done.new'));
    if (result) {
        await packs.reload();
        chosen.value = result.data.id;
    }
}

async function saveDraft() {
    const cleaned = { unit: specs.value.unit, points: specs.value.points.map((point) => ({ ...point, values: Object.fromEntries(Object.entries(point.values ?? {}).filter(([, value]) => value !== null && value !== '')) })) };
    if (await run('save', () => dev.updateTechPack(pack.value.id, { base_version: pack.value.version, specs: cleaned, note: note.value.trim() || null }), t('product_dev.common.saved'))) packs.reload();
}

async function release() {
    const confirmed = await confirmAction({ title: t('product_dev.tech_pack.confirm.release_title'), message: t('product_dev.tech_pack.confirm.release_text'), confirmLabel: t('product_dev.steps.release') });
    if (!confirmed) return;
    if (await run('release', () => dev.releaseTechPack(pack.value.id, { base_version: pack.value.version }), t('product_dev.tech_pack.done.release'))) packs.reload();
}

// Files: picked, uploaded with what they are; opened through a short-lived link.
const fileInput = ref(null);
const kind = ref('spec');
async function upload(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    if (await run('upload', () => dev.uploadFile(pack.value.id, file, kind.value), t('product_dev.tech_pack.done.upload'))) packs.reload();
}
async function openFile(file) {
    const result = await run(`open-${file.id}`, () => dev.fileLink(pack.value.id, file.id));
    // The signed link is relative to the app (it may live in a folder, SUBDIR-1).
    if (result) window.open(appUrl(result.data.url), '_blank', 'noopener');
}
async function removeFile(file) {
    const confirmed = await confirmAction({ title: t('product_dev.tech_pack.confirm.remove_title'), message: t('product_dev.tech_pack.confirm.remove_text', { title: file.title }), confirmLabel: t('product_dev.common.remove'), danger: true });
    if (!confirmed) return;
    if (await run(`remove-${file.id}`, () => dev.removeFile(pack.value.id, file.id), t('product_dev.tech_pack.done.remove'))) packs.reload();
}

// Samples of the style.
const samples = useResource(() => dev.samples({ style_id: styleId.value }));
const sampleRows = computed(() => samples.data.value?.data ?? []);
const lookups = useResource(() => dev.lookups());
const adding = ref(false);
const sampleSaved = (sample) => {
    adding.value = false;
    router.push({ name: 'product-dev-sample', params: { id: sample.id } });
};

// Cost sheets of the style, newest revision first.
const sheets = useResource(() => (seesCosts ? dev.styleCostSheets(styleId.value) : Promise.resolve({ data: [] })));
const sheetRows = computed(() => sheets.data.value?.data ?? []);
async function newSheet(from) {
    const result = await run(`sheet-${from}`, () => dev.createCostSheet(styleId.value, { from, op_id: newOpId() }), t('product_dev.sheet.done.new'));
    if (result) router.push({ name: 'product-dev-cost-sheet', params: { id: result.data.id } });
}
</script>

<template>
    <PageFrame guide="product_dev.guide.style" :guide-settings="{ name: 'module-settings', params: { module: 'product_dev' } }"
               :title="style ? `${style.code} · ${style.name}` : ''" :description="t('product_dev.style.text')" :resource="packs" width="xl" :not-found="{ icon: Ruler, title: t('product_dev.style.not_found') }">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'product-dev-styles' }" :icon="ArrowLeft" class="mb-3 print:hidden">{{ t('product_dev.styles.title') }}</AppButton>
        </template>

        <AppTabs v-model="tab" :tabs="tabs" :label="t('product_dev.style.tabs')" class="mb-4 print:hidden" />

        <!-- Tech pack -->
        <template v-if="tab === 'tech_pack'">
            <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
                <select v-if="versions.length" v-model="chosen" class="field-input w-auto" :aria-label="t('product_dev.tech_pack.versions')">
                    <option :value="null" disabled>{{ t('product_dev.tech_pack.versions') }}</option>
                    <option v-for="row in versions" :key="row.id" :value="row.id">{{ t('product_dev.tech_pack.version', { n: row.version_no }) }} · {{ t(`product_dev.status.${row.status}`) }}</option>
                </select>
                <AppButton v-if="can('product_dev.manage') && !hasDraft" variant="primary" :icon="FilePlus2" :loading="busy === 'new'" @click="newVersion">
                    {{ versions.length ? t('product_dev.tech_pack.new_version') : t('product_dev.tech_pack.first') }}
                </AppButton>
            </div>

            <p v-if="!pack" class="card px-5 py-6 text-[13px] text-muted">{{ t('product_dev.tech_pack.none') }}</p>
            <template v-else>
                <section class="card mb-5 p-5">
                    <div class="mb-4 flex flex-wrap items-center gap-3">
                        <h2 class="flex-1 text-[15px] font-semibold">{{ t('product_dev.tech_pack.version', { n: pack.version_no }) }}</h2>
                        <AppBadge :tone="statusTone(pack.status)" dot>{{ t(`product_dev.status.${pack.status}`) }}</AppBadge>
                        <span v-if="pack.released_by" class="text-[12.5px] text-muted">{{ t('product_dev.tech_pack.released_by', { name: pack.released_by }) }}</span>
                    </div>
                    <SpecSheet v-model="specs" :sizes="sizes" :editable="pack.can.edit" :error="firstError(errors, 'specs', 'specs.unit', 'specs.points')" />
                    <div v-if="pack.can.edit" class="mt-4">
                        <label class="mb-1 block text-[13px] text-muted" for="tech-pack-note">{{ t('product_dev.fields.note') }}</label>
                        <textarea id="tech-pack-note" v-model="note" class="field-input" rows="2" maxlength="2000" />
                    </div>
                    <p v-else-if="pack.note" class="mt-4 whitespace-pre-line text-[13.5px]">{{ pack.note }}</p>
                    <div v-if="pack.can.edit" class="mt-4 flex flex-wrap gap-2 print:hidden">
                        <AppButton variant="primary" :icon="Save" :loading="busy === 'save'" @click="saveDraft">{{ t('product_dev.common.save') }}</AppButton>
                        <AppButton v-if="pack.can.release" variant="secondary" :icon="Rocket" :loading="busy === 'release'" @click="release">{{ t('product_dev.steps.release') }}</AppButton>
                    </div>
                </section>

                <section class="card">
                    <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                        <h2 class="flex-1 text-[14.5px] font-semibold">{{ t('product_dev.tech_pack.files') }}</h2>
                        <template v-if="pack.can.edit">
                            <select v-model="kind" class="field-input w-auto" :aria-label="t('product_dev.tech_pack.file_kind')">
                                <option v-for="value in FILE_KINDS" :key="value" :value="value">{{ t(`product_dev.file_kinds.${value}`) }}</option>
                            </select>
                            <input ref="fileInput" type="file" class="hidden" :accept="(lookups.data.value?.data?.file_types ?? []).map((type) => `.${type}`).join(',')" @change="upload" />
                            <AppButton size="sm" variant="secondary" :icon="Upload" :loading="busy === 'upload'" @click="fileInput.click()">{{ t('product_dev.tech_pack.upload') }}</AppButton>
                        </template>
                    </div>
                    <p v-if="firstError(errors, 'file')" class="px-5 pt-3 text-[12.5px] text-bad" role="alert">{{ firstError(errors, 'file') }}</p>
                    <p v-if="pack.can.edit" class="px-5 pt-3 text-[12.5px] text-muted">
                        {{ t('product_dev.tech_pack.file_rule', { types: (lookups.data.value?.data?.file_types ?? []).join(', ').toUpperCase(), max: lookups.data.value?.data?.file_max_kb ?? '' }) }}
                    </p>
                    <p v-if="!pack.files.length" class="px-5 py-4 text-[13px] text-muted">{{ t('product_dev.tech_pack.no_files') }}</p>
                    <ul v-else class="divide-y divide-line">
                        <li v-for="file in pack.files" :key="file.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3">
                            <Paperclip class="size-4 text-muted" aria-hidden="true" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-[14px] font-medium" dir="auto">{{ file.title }}</span>
                                <span class="block text-[12.5px] text-muted">{{ t(`product_dev.file_kinds.${file.kind}`) }} · {{ fileSize(file.size_bytes) }}<template v-if="file.uploaded_by"> · {{ file.uploaded_by }}</template></span>
                            </span>
                            <AppButton size="sm" variant="ghost" :icon="ExternalLink" :loading="busy === `open-${file.id}`" @click="openFile(file)">{{ t('product_dev.tech_pack.open') }}</AppButton>
                            <AppButton v-if="pack.can.edit" size="sm" variant="ghost" :icon="Trash2" :loading="busy === `remove-${file.id}`" @click="removeFile(file)">{{ t('product_dev.common.remove') }}</AppButton>
                        </li>
                    </ul>
                </section>
            </template>
        </template>

        <!-- Samples -->
        <template v-if="tab === 'samples'">
            <div class="mb-4 print:hidden">
                <AppButton v-if="can('product_dev.manage')" variant="primary" :icon="Plus" @click="adding = true">{{ t('product_dev.samples.new') }}</AppButton>
            </div>
            <section class="card">
                <p v-if="!sampleRows.length" class="px-5 py-4 text-[13px] text-muted">{{ t('product_dev.samples.empty') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="row in sampleRows" :key="row.id">
                        <RouterLink :to="{ name: 'product-dev-sample', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 hover:bg-surface-2">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium">{{ row.sample_type }} · {{ t('product_dev.samples.round', { n: row.round }) }}<template v-if="row.variant"> · {{ row.variant }}</template></span>
                                <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t('product_dev.samples.due', { date: day(row.due_on) }) }}</span>
                            </span>
                            <AppBadge :tone="statusTone(row.status)" dot>{{ t(`product_dev.status.${row.status}`) }}</AppBadge>
                        </RouterLink>
                    </li>
                </ul>
            </section>
            <SampleDialog :open="adding" :api="dev" :look="lookups.data.value?.data ?? null" :style-id="styleId" @close="adding = false" @saved="sampleSaved" />
        </template>

        <!-- Cost sheets -->
        <template v-if="tab === 'costs'">
            <div v-if="can('product_dev.cost')" class="mb-4 flex flex-wrap gap-2 print:hidden">
                <AppButton variant="primary" :icon="Calculator" :loading="busy === 'sheet-last'" @click="newSheet(sheetRows.length ? 'last' : 'bom')">
                    {{ sheetRows.length ? t('product_dev.sheet.new_revision') : t('product_dev.sheet.first') }}
                </AppButton>
                <AppButton v-if="sheetRows.length" variant="secondary" :icon="FilePlus2" :loading="busy === 'sheet-bom'" @click="newSheet('bom')">{{ t('product_dev.sheet.from_bom') }}</AppButton>
            </div>
            <section class="card">
                <p v-if="!sheetRows.length" class="px-5 py-4 text-[13px] text-muted">{{ t('product_dev.sheets.empty') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="row in sheetRows" :key="row.id">
                        <RouterLink :to="{ name: 'product-dev-cost-sheet', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-3 hover:bg-surface-2" :class="row.status === 'superseded' ? 'opacity-70' : ''">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[14px] font-medium"><span class="font-mono" dir="ltr">{{ row.number }}</span> · {{ t('product_dev.sheet.revision', { n: row.revision }) }}</span>
                                <span class="block text-[12.5px] text-muted">{{ t('product_dev.sheet.piece_price', { price: money(row.piece_price_minor, row.currency_code) }) }}</span>
                            </span>
                            <AppBadge :tone="statusTone(row.status)" dot>{{ t(`product_dev.status.${row.status}`) }}</AppBadge>
                        </RouterLink>
                    </li>
                </ul>
            </section>
        </template>
    </PageFrame>
</template>
