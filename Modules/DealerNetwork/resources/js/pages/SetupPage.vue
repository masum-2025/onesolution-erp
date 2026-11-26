<script setup>
import { computed, reactive, ref } from 'vue';
import { Layers, PackagePlus, Pencil, Plus, Store, Tags, Trash2 } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, AppSwitch, CountInput, PageFrame, TranslatedFields, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { i18n, t } from '@/lib/i18n';
import { dealerApi } from '../api';
import { firstError } from '../lib';

/**
 * Dealer network setup: the levels of the territory tree (top first; new
 * ones go at the bottom, only the lowest unused one can be removed), the
 * kinds of dealer (primary buys from the company, secondary is an outlet
 * served by a dealer) and the kinds of outlet; ready-made lists for an
 * industry. Rules (number prefix, registration numbers, KYC before
 * approval, paper size) are in the module's settings.
 */
const dn = dealerApi(currentOrganization().id);
const manages = can('dealer_network.manage');
const setup = useResource(() => dn.setup());
const presets = useResource(() => dn.presets());
const data = computed(() => setup.data.value?.data ?? { levels: [], tiers: [], channels: [] });
const busy = ref(null);
const errors = ref({});
const KINDS = ['levels', 'tiers', 'channels'];
const ICONS = { levels: Layers, tiers: Store, channels: Tags };

const presetName = (preset) => preset.name[i18n.locale] ?? preset.name.en;
const presetText = (preset) => preset.description[i18n.locale] ?? preset.description.en;
async function apply(preset) {
    const confirmed = await confirmAction({ title: t('dealer_network.setup.confirm_title', { name: presetName(preset) }), message: t('dealer_network.setup.confirm_text'), confirmLabel: t('dealer_network.setup.apply') });
    if (!confirmed) return;
    busy.value = preset.key;
    try {
        const { data: made } = await dn.applyPreset(preset.key);
        toast.success(t('dealer_network.setup.applied', { levels: made.levels, tiers: made.tiers, channels: made.channels }));
        setup.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

const dialog = ref(null);
const form = reactive({ code: '', name: {}, kind: 'primary', sort_order: 0, is_active: true });
function open(kind, item = null) {
    Object.assign(form, { code: item?.code ?? '', name: { ...(item?.names ?? {}) }, kind: item?.kind ?? 'primary', sort_order: item?.sort_order ?? 0, is_active: item?.is_active ?? true });
    errors.value = {};
    dialog.value = { kind, item };
}
async function save() {
    const { kind, item } = dialog.value;
    const body = { code: form.code.trim(), name: form.name, ...(kind === 'levels' ? {} : { sort_order: form.sort_order ?? 0, is_active: form.is_active }), ...(kind === 'tiers' && !item ? { kind: form.kind } : {}) };
    busy.value = 'item';
    errors.value = {};
    try {
        if (item) await dn.updateItem(kind, item.id, { ...body, base_version: item.version });
        else await dn.createItem(kind, body);
        toast.success(t('dealer_network.common.saved'));
        dialog.value = null;
        setup.reload();
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
async function removeLevel(level) {
    const confirmed = await confirmAction({ title: t('dealer_network.setup.remove_level_title', { name: level.name }), message: t('dealer_network.setup.remove_level_text'), confirmLabel: t('dealer_network.setup.remove'), danger: true });
    if (!confirmed) return;
    busy.value = `remove-${level.id}`;
    try {
        await dn.removeLevel(level.id, { base_version: level.version });
        setup.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
const lowest = computed(() => data.value.levels.at(-1)?.id ?? null);
</script>

<template>
    <PageFrame guide="dealer_network.guide.setup" :guide-settings="{ name: 'module-settings', params: { module: 'dealer_network' } }" :title="t('dealer_network.setup.title')" :description="t('dealer_network.setup.text')" width="lg" :resource="setup">
        <section v-for="kind in KINDS" :key="kind" class="card mb-5">
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <h2 class="flex flex-1 items-center gap-2 text-[14.5px] font-semibold"><component :is="ICONS[kind]" class="size-4" aria-hidden="true" />{{ t(`dealer_network.setup.${kind}`) }}</h2>
                <AppButton v-if="manages" size="sm" variant="secondary" :icon="Plus" @click="open(kind)">{{ t(`dealer_network.setup.add_${kind}`) }}</AppButton>
            </div>
            <p class="border-b border-line px-5 py-2 text-[12.5px] text-muted">{{ t(`dealer_network.setup.${kind}_text`) }}</p>
            <p v-if="!data[kind].length" class="px-5 py-4 text-[13px] text-muted">{{ t('dealer_network.setup.none_yet') }}</p>
            <ul v-else class="divide-y divide-line">
                <li v-for="item in data[kind]" :key="item.id" class="flex flex-wrap items-center gap-3 px-5 py-3" :class="item.is_active === false ? 'opacity-60' : ''">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[14px] font-medium"><template v-if="kind === 'levels'">{{ item.depth }}. </template>{{ item.name }}</span>
                        <span class="block text-[12.5px] text-muted font-mono" dir="ltr">{{ item.code }}</span>
                    </span>
                    <AppBadge v-if="kind === 'tiers'" :tone="item.kind === 'primary' ? 'brand' : 'neutral'">{{ t(`dealer_network.tier_kinds.${item.kind}`) }}</AppBadge>
                    <AppBadge v-if="item.is_active === false" tone="neutral">{{ t('dealer_network.common.off') }}</AppBadge>
                    <template v-if="manages">
                        <AppButton size="icon-sm" variant="ghost" :icon="Pencil" :aria-label="t('dealer_network.common.edit')" @click="open(kind, item)" />
                        <AppButton v-if="kind === 'levels' && item.id === lowest" size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('dealer_network.setup.remove')" :loading="busy === `remove-${item.id}`" @click="removeLevel(item)" />
                    </template>
                </li>
            </ul>
        </section>

        <section v-if="manages" class="card mb-5">
            <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_network.setup.presets') }}</h2>
            <ul class="divide-y divide-line">
                <li v-for="preset in presets.data.value?.data ?? []" :key="preset.key" class="flex flex-wrap items-center gap-3 px-5 py-3">
                    <span class="min-w-0 flex-1">
                        <span class="block text-[14px] font-medium">{{ presetName(preset) }}</span>
                        <span class="block text-[12.5px] text-muted">{{ presetText(preset) }}</span>
                    </span>
                    <AppButton size="sm" variant="secondary" :icon="PackagePlus" :loading="busy === preset.key" @click="apply(preset)">{{ t('dealer_network.setup.apply') }}</AppButton>
                </li>
            </ul>
        </section>

        <AppDialog :open="!!dialog" :title="dialog ? t(`dealer_network.setup.dialog_${dialog.kind}`) : ''" :icon="dialog ? ICONS[dialog.kind] : null" @close="dialog = null">
            <form id="dealer-network-item" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
                <AppField v-slot="{ id }" :label="t('dealer_network.fields.code')" :error="firstError(errors, 'code')" :hint="t('dealer_network.setup.code_hint')">
                    <input :id="id" v-model="form.code" class="field-input font-mono" maxlength="30" dir="ltr" />
                </AppField>
                <AppField v-if="dialog?.kind === 'tiers'" v-slot="{ id }" :label="t('dealer_network.fields.tier_kind')" :error="firstError(errors, 'kind')" :hint="t('dealer_network.setup.kind_hint')">
                    <select :id="id" v-model="form.kind" class="field-input" :disabled="!!dialog?.item">
                        <option v-for="value in ['primary', 'secondary']" :key="value" :value="value">{{ t(`dealer_network.tier_kinds.${value}`) }}</option>
                    </select>
                </AppField>
                <AppField v-if="dialog && dialog.kind !== 'levels'" v-slot="{ id }" :label="t('dealer_network.fields.sort_order')" :error="firstError(errors, 'sort_order')" optional>
                    <CountInput :id="id" v-model="form.sort_order" :min="0" class="field-input tabular" />
                </AppField>
                <div class="sm:col-span-2">
                    <TranslatedFields v-model="form.name" :label="t('dealer_network.fields.name')" required :maxlength="80" :errors="errors" />
                </div>
                <div v-if="dialog && dialog.kind !== 'levels'" class="sm:col-span-2">
                    <AppSwitch v-model="form.is_active" :label="t('dealer_network.common.active')" />
                </div>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="dialog = null">{{ t('dealer_network.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="dealer-network-item" :loading="busy === 'item'">{{ t('dealer_network.common.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
