<script setup>
import { computed, reactive, ref } from 'vue';
import { PackagePlus, Pencil, Plus, Settings2, Shapes } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, AppSwitch, CountInput, PageFrame, TranslatedFields, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { i18n, t } from '@/lib/i18n';
import { productDevApi } from '../api';
import { firstError, LINE_KINDS } from '../lib';

/**
 * The company's lists: kinds of samples and lines a cost sheet is made of,
 * added from a ready-made list (garments, furniture, any product) and
 * changed here; switched off, never removed. Numbers (cost per minute,
 * overhead, profit, approval, due days, files) are rules in the settings.
 */
const dev = productDevApi(currentOrganization().id);
const manages = can('product_dev.manage');
const setup = useResource(() => dev.setup());
const presets = useResource(() => dev.presets());
const types = computed(() => setup.data.value?.data?.sample_types ?? []);
const components = computed(() => setup.data.value?.data?.cost_components ?? []);
const busy = ref(null);
const presetName = (preset) => preset.name[i18n.locale] ?? preset.name.en;
const presetText = (preset) => preset.description[i18n.locale] ?? preset.description.en;

async function apply(preset) {
    const confirmed = await confirmAction({ title: t('product_dev.setup.confirm_title', { name: presetName(preset) }), message: t('product_dev.setup.confirm_text'), confirmLabel: t('product_dev.setup.apply') });
    if (!confirmed) return;
    busy.value = preset.key;
    try {
        const { data } = await dev.applyPreset(preset.key);
        toast.success(t('product_dev.setup.applied', { types: data.sample_types, components: data.cost_components }));
        setup.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

// One dialog for a sample type or a cost component, new or changed.
const editing = ref(null);
const form = reactive({ code: '', name: {}, kind: 'material', sort_order: 0, is_active: true });
const errors = ref({});

function open(list, entry = null) {
    Object.assign(form, { code: entry?.code ?? '', name: { ...(entry?.names ?? {}) }, kind: entry?.kind ?? 'material', sort_order: entry?.sort_order ?? 0, is_active: entry?.is_active ?? true });
    errors.value = {};
    editing.value = { list, entry };
}

async function save() {
    const { list, entry } = editing.value;
    const body = { code: form.code.trim(), name: form.name, sort_order: form.sort_order ?? 0, is_active: form.is_active };
    busy.value = 'save';
    errors.value = {};
    try {
        if (list === 'types') {
            if (entry) await dev.updateSampleType(entry.id, { ...body, base_version: entry.version });
            else await dev.createSampleType(body);
        } else if (entry) await dev.updateComponent(entry.id, { ...body, base_version: entry.version });
        else await dev.createComponent({ ...body, kind: form.kind });
        toast.success(t('product_dev.common.saved'));
        editing.value = null;
        setup.reload();
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
</script>

<template>
    <PageFrame guide="product_dev.guide.setup" :guide-settings="{ name: 'module-settings', params: { module: 'product_dev' } }" :title="t('product_dev.setup.title')" :description="t('product_dev.setup.text')" width="lg" :resource="setup">
        <template #actions>
            <AppButton variant="secondary" :icon="Settings2" :to="{ name: 'module-settings', params: { module: 'product_dev' } }">{{ t('product_dev.setup.rules') }}</AppButton>
        </template>

        <section v-if="manages" class="card mb-5">
            <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('product_dev.setup.presets') }}</h2>
            <ul class="divide-y divide-line">
                <li v-for="preset in presets.data.value?.data ?? []" :key="preset.key" class="flex flex-wrap items-center gap-3 px-5 py-3">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[14px] font-medium">{{ presetName(preset) }}</span>
                        <span class="block text-[12.5px] text-muted">{{ presetText(preset) }}</span>
                    </span>
                    <AppButton size="sm" variant="secondary" :icon="PackagePlus" :loading="busy === preset.key" @click="apply(preset)">{{ t('product_dev.setup.apply') }}</AppButton>
                </li>
            </ul>
        </section>

        <section v-for="list in ['types', 'components']" :key="list" class="card mb-5">
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <h2 class="flex-1 text-[14.5px] font-semibold">{{ t(`product_dev.setup.${list}`) }}</h2>
                <AppButton v-if="manages" size="sm" variant="secondary" :icon="Plus" @click="open(list)">{{ t('product_dev.setup.add') }}</AppButton>
            </div>
            <p v-if="!(list === 'types' ? types : components).length" class="px-5 py-4 text-[13px] text-muted">{{ t('product_dev.setup.none') }}</p>
            <ul v-else class="divide-y divide-line">
                <li v-for="entry in (list === 'types' ? types : components)" :key="entry.id" class="flex flex-wrap items-center gap-3 px-5 py-3" :class="entry.is_active ? '' : 'opacity-60'">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[14px] font-medium">{{ entry.name }}</span>
                        <span class="block text-[12.5px] text-muted"><span class="font-mono" dir="ltr">{{ entry.code }}</span><template v-if="entry.kind"> · {{ t(`product_dev.line_kinds.${entry.kind}`) }}</template></span>
                    </span>
                    <AppBadge v-if="!entry.is_active" tone="neutral">{{ t('product_dev.setup.off') }}</AppBadge>
                    <AppButton v-if="manages" size="sm" variant="ghost" :icon="Pencil" @click="open(list, entry)">{{ t('product_dev.common.edit') }}</AppButton>
                </li>
            </ul>
        </section>

        <AppDialog :open="!!editing" :title="editing ? t(`product_dev.setup.dialog_${editing.list}`) : ''" :icon="Shapes" @close="editing = null">
            <form id="product-dev-setup" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
                <AppField v-slot="{ id }" :label="t('product_dev.fields.code')" :error="firstError(errors, 'code')" :hint="t('product_dev.setup.code_hint')">
                    <input :id="id" v-model="form.code" class="field-input font-mono" maxlength="30" dir="ltr" />
                </AppField>
                <AppField v-if="editing?.list === 'components'" v-slot="{ id }" :label="t('product_dev.sheet.kind')" :error="firstError(errors, 'kind')" :hint="editing?.entry ? t('product_dev.setup.kind_fixed') : ''">
                    <select :id="id" v-model="form.kind" class="field-input" :disabled="!!editing?.entry">
                        <option v-for="kind in LINE_KINDS" :key="kind" :value="kind">{{ t(`product_dev.line_kinds.${kind}`) }}</option>
                    </select>
                </AppField>
                <div class="sm:col-span-2">
                    <TranslatedFields v-model="form.name" :label="t('product_dev.fields.name')" required :maxlength="80" :errors="errors" />
                </div>
                <AppField v-slot="{ id }" :label="t('product_dev.setup.order')" :error="firstError(errors, 'sort_order')" optional>
                    <CountInput :id="id" v-model="form.sort_order" :min="0" :max="9999" class="field-input tabular" />
                </AppField>
                <div class="flex items-center">
                    <AppSwitch v-model="form.is_active" :label="t('product_dev.setup.active')" />
                </div>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="editing = null">{{ t('product_dev.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="product-dev-setup" :loading="busy === 'save'">{{ t('product_dev.common.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
