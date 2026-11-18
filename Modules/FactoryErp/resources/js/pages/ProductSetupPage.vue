<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Pencil, Plus, Route, Save, Sparkles, Tags, Type } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import TranslatedFields from '@/components/TranslatedFields.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import AttributeSetDialog from '../components/AttributeSetDialog.vue';
import StageTemplateDialog from '../components/StageTemplateDialog.vue';

/**
 * Fitting the factory to what it makes: a ready-made setup (garments,
 * furniture, any factory) in one tap, then the company's own attribute sets
 * (what products vary by), stage templates (the steps they go through) and
 * the words the screens use. Changed with factory_erp.manage; others read.
 */
const KEYS = ['style', 'buyer', 'order', 'line'];
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const canManage = computed(() => setup.can('manage'));
const sets = useResource(() => api.attributeSets());
const templates = useResource(() => api.stageTemplates());
const terms = useResource(() => api.terms());
const presets = useResource(() => (setup.can('manage') ? api.presets() : Promise.resolve({ data: [] })));
// Others see what is set up; what changes it needs factory_erp.manage.
watch(canManage, () => presets.reload());

// Anything changed here shows in every factory screen.
function changed(resource) {
    resource.reload();
    setup.reload();
}

// A ready-made setup.
const applying = ref(null);
const busy = ref(false);
async function apply() {
    busy.value = true;
    try {
        const { data } = await api.applyPreset(applying.value.key);
        const made = Object.values(data.made).reduce((sum, count) => sum + count, 0);
        toast.success(made ? t('factory_erp.product_setup.applied', {
            sets: formatNumber(data.made.attribute_sets), templates: formatNumber(data.made.stage_templates), defects: formatNumber(data.made.defect_types), terms: formatNumber(data.made.terms),
        }) : t('factory_erp.product_setup.applied_nothing'));
        applying.value = null;
        changed(sets);
        templates.reload();
        terms.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

const editingSet = ref(undefined);
const editingTemplate = ref(undefined);

// The words: one field per language for each; empty takes the standard word.
const words = reactive(Object.fromEntries(KEYS.map((key) => [key, {}])));
watch(() => terms.data.value, (value) => {
    for (const key of KEYS) words[key] = { ...(value?.data?.[key] ?? {}) };
}, { immediate: true });
const savingWords = ref(false);
const wordErrors = ref({});
async function saveWords() {
    savingWords.value = true;
    wordErrors.value = {};
    const body = Object.fromEntries(KEYS.map((key) => {
        const texts = Object.fromEntries(Object.entries(words[key]).map(([locale, text]) => [locale, (text ?? '').trim() || null]));
        return [key, texts.en ? texts : null];
    }));
    try {
        await api.saveTerms(body);
        toast.success(t('factory_erp.product_setup.words_saved'));
        changed(terms);
    } catch (error) {
        wordErrors.value = error.errors ?? {};
        if (!Object.keys(wordErrors.value).length) toast.error(error.message);
    } finally {
        savingWords.value = false;
    }
}
</script>

<template>
    <PageFrame guide="factory_erp.guide.product_setup" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.product_setup.title')" :description="t('factory_erp.product_setup.text')" width="md">
        <div class="space-y-5">
            <section v-if="canManage" class="card">
                <header class="border-b border-line px-5 py-3">
                    <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.product_setup.presets') }}</h2>
                    <p class="text-[12.5px] text-muted">{{ t('factory_erp.product_setup.presets_text') }}</p>
                </header>
                <SkeletonRows v-if="presets.loading.value && !presets.data.value" :rows="3" />
                <ErrorState v-else-if="presets.error.value" compact :error="presets.error.value" @retry="presets.reload()" />
                <ul v-else class="grid gap-3 p-4 sm:grid-cols-3">
                    <li v-for="preset in presets.data.value?.data ?? []" :key="preset.key" class="flex flex-col gap-2 rounded-xl border border-line p-3">
                        <p class="text-[14px] font-semibold text-fg">{{ textIn(preset.name) }}</p>
                        <p class="flex-1 text-[12.5px] text-muted">{{ textIn(preset.description) }}</p>
                        <AppButton size="sm" :icon="Sparkles" @click="applying = preset">{{ t('factory_erp.product_setup.apply') }}</AppButton>
                    </li>
                </ul>
            </section>

            <section class="card">
                <header class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3">
                    <div class="min-w-0 flex-1">
                        <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.product_setup.sets') }}</h2>
                        <p class="text-[12.5px] text-muted">{{ t('factory_erp.product_setup.sets_text') }}</p>
                    </div>
                    <AppButton v-if="canManage" size="sm" :icon="Plus" @click="editingSet = null">{{ t('factory_erp.product_setup.set_new') }}</AppButton>
                </header>
                <SkeletonRows v-if="sets.loading.value && !sets.data.value" :rows="2" />
                <ErrorState v-else-if="sets.error.value" compact :error="sets.error.value" @retry="sets.reload()" />
                <EmptyState v-else-if="!(sets.data.value?.data ?? []).length" compact :icon="Tags" :title="t('factory_erp.product_setup.sets_empty')" :text="t('factory_erp.product_setup.empty_text')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="set in sets.data.value.data" :key="set.id" class="flex flex-wrap items-center gap-3 px-5 py-3">
                        <div class="min-w-0 flex-1">
                            <p class="text-[14px] font-medium text-fg">{{ set.name }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ set.code }}</span></p>
                            <p class="mt-1 flex flex-wrap gap-1">
                                <AppBadge v-for="attribute in set.attributes" :key="attribute.code" tone="outline">{{ attribute.name }}</AppBadge>
                                <span v-if="!set.attributes.length" class="text-[12px] text-muted">{{ t('factory_erp.fields_.no_variants') }}</span>
                            </p>
                        </div>
                        <AppBadge :tone="set.is_active ? 'ok' : 'neutral'" dot>{{ set.is_active ? t('factory_erp.active') : t('factory_erp.off') }}</AppBadge>
                        <AppButton v-if="canManage" size="sm" variant="ghost" :icon="Pencil" :aria-label="t('factory_erp.product_setup.edit_of', { name: set.name })" @click="editingSet = set" />
                    </li>
                </ul>
            </section>

            <section class="card">
                <header class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3">
                    <div class="min-w-0 flex-1">
                        <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.product_setup.templates') }}</h2>
                        <p class="text-[12.5px] text-muted">{{ t('factory_erp.product_setup.templates_text') }}</p>
                    </div>
                    <AppButton v-if="canManage" size="sm" :icon="Plus" @click="editingTemplate = null">{{ t('factory_erp.product_setup.template_new') }}</AppButton>
                </header>
                <SkeletonRows v-if="templates.loading.value && !templates.data.value" :rows="2" />
                <ErrorState v-else-if="templates.error.value" compact :error="templates.error.value" @retry="templates.reload()" />
                <EmptyState v-else-if="!(templates.data.value?.data ?? []).length" compact :icon="Route" :title="t('factory_erp.product_setup.templates_empty')" :text="t('factory_erp.product_setup.empty_text')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="template in templates.data.value.data" :key="template.id" class="flex flex-wrap items-center gap-3 px-5 py-3">
                        <div class="min-w-0 flex-1">
                            <p class="text-[14px] font-medium text-fg">{{ template.name }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ template.code }}</span></p>
                            <ol class="mt-1 flex flex-wrap items-center gap-1 text-[12.5px]">
                                <li v-for="(stage, index) in template.stages" :key="stage.code" class="flex items-center gap-1">
                                    <span v-if="index" class="text-muted" aria-hidden="true">→</span>
                                    <AppBadge :tone="stage.is_qc_point ? 'brand' : 'outline'">{{ stage.name }}</AppBadge>
                                </li>
                            </ol>
                        </div>
                        <AppBadge :tone="template.is_active ? 'ok' : 'neutral'" dot>{{ template.is_active ? t('factory_erp.active') : t('factory_erp.off') }}</AppBadge>
                        <AppButton v-if="canManage" size="sm" variant="ghost" :icon="Pencil" :aria-label="t('factory_erp.product_setup.edit_of', { name: template.name })" @click="editingTemplate = template" />
                    </li>
                </ul>
            </section>

            <section class="card">
                <header class="flex flex-wrap items-center gap-3 border-b border-line px-5 py-3">
                    <div class="min-w-0 flex-1">
                        <h2 class="text-[14px] font-semibold text-fg">{{ t('factory_erp.product_setup.words') }}</h2>
                        <p class="text-[12.5px] text-muted">{{ t('factory_erp.product_setup.words_text') }}</p>
                    </div>
                    <AppButton v-if="canManage" size="sm" variant="primary" :icon="Save" :loading="savingWords" @click="saveWords">{{ t('factory_erp.save') }}</AppButton>
                </header>
                <SkeletonRows v-if="terms.loading.value && !terms.data.value" :rows="2" />
                <ErrorState v-else-if="terms.error.value" compact :error="terms.error.value" @retry="terms.reload()" />
                <div v-else class="grid gap-4 p-5 sm:grid-cols-2">
                    <fieldset v-for="key in KEYS" :key="key" :disabled="!canManage" class="space-y-2">
                        <legend class="flex items-center gap-1.5 text-[13px] font-semibold text-fg"><Type class="size-4 text-muted" aria-hidden="true" />{{ t(`factory_erp.product_setup.word.${key}`) }}</legend>
                        <TranslatedFields v-model="words[key]" :label="t('factory_erp.product_setup.word_label')" :errors="wordErrors" :error-prefix="key" :maxlength="40" />
                    </fieldset>
                </div>
            </section>
        </div>

        <AttributeSetDialog :open="editingSet !== undefined" :set="editingSet ?? null" @close="editingSet = undefined" @saved="editingSet = undefined; changed(sets)" />
        <StageTemplateDialog :open="editingTemplate !== undefined" :template="editingTemplate ?? null" @close="editingTemplate = undefined" @saved="editingTemplate = undefined; changed(templates)" />
        <AppDialog :open="applying !== null" :icon="Sparkles" :title="t('factory_erp.product_setup.apply_title', { name: applying ? textIn(applying.name) : '' })" :description="t('factory_erp.product_setup.apply_text')" @close="applying = null">
            <template #footer>
                <AppButton variant="ghost" @click="applying = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" @click="apply">{{ t('factory_erp.product_setup.apply') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
