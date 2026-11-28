<script setup>
import { computed, inject } from 'vue';
import { AppField, AppSwitch, TranslatedFields } from '@/ui';
import { i18n, t } from '@/lib/i18n';
import { labelOf } from '@/lib/studio';
import ChoiceChips from './ChoiceChips.vue';
import ProblemNote from './ProblemNote.vue';

/** The module itself: key, names, menu icon, the modules it needs, the sectors it is for. */
const props = defineProps({ blueprint: { type: Object, required: true } });
const studio = inject('studio');
const catalogue = computed(() => studio.catalogue.value);

const modules = computed(() => (catalogue.value?.modules ?? []).filter((module) => module.key !== props.blueprint.key)
    .map((module) => ({ value: module.key, label: labelOf(module.name, i18n.locale) || module.key })));
const sectors = computed(() => (catalogue.value?.sectors ?? []).map((sector) => ({ value: sector, label: sector })));

// All sectors = no list (the generator writes ['*']).
const everySector = computed({
    get: () => !Array.isArray(props.blueprint.sectors) || props.blueprint.sectors.includes('*'),
    set: (all) => {
        if (all) delete props.blueprint.sectors;
        else props.blueprint.sectors = [];
    },
});

const label = (value) => value ?? { en: '', bn: '' };
</script>

<template>
    <section class="card grid gap-5 p-5">
        <div class="grid gap-4 sm:grid-cols-2">
            <AppField :label="t('studio.info.key')" :hint="t('studio.info.key_locked')" v-slot="{ id }">
                <input :id="id" :value="blueprint.key" class="field-input font-mono" dir="ltr" readonly />
            </AppField>
            <AppField :label="t('studio.info.icon')" :hint="t('studio.info.icon_hint')" v-slot="{ id }">
                <select :id="id" v-model="blueprint.icon" class="field-input" dir="ltr">
                    <option v-for="icon in catalogue?.icons ?? []" :key="icon" :value="icon">{{ icon }}</option>
                </select>
                <ProblemNote at="icon" />
            </AppField>
        </div>
        <div>
            <TranslatedFields :model-value="label(blueprint.name)" :label="t('studio.info.name')" required :maxlength="100" @update:model-value="blueprint.name = $event" />
            <ProblemNote at="name" />
        </div>
        <div>
            <TranslatedFields :model-value="label(blueprint.description)" :label="t('studio.info.description')" multiline required :maxlength="300" @update:model-value="blueprint.description = $event" />
            <ProblemNote at="description" />
        </div>
        <div class="grid gap-2">
            <h3 class="text-[13.5px] font-medium">{{ t('studio.info.requires') }}</h3>
            <p class="text-[12.5px] text-muted">{{ t('studio.info.requires_hint') }}</p>
            <ChoiceChips :model-value="blueprint.requires ?? []" :options="modules" :label="t('studio.info.requires')" @update:model-value="blueprint.requires = $event" />
            <ProblemNote at="requires" />
        </div>
        <div class="grid gap-2">
            <h3 class="text-[13.5px] font-medium">{{ t('studio.info.sectors') }}</h3>
            <AppSwitch v-model="everySector" :label="t('studio.info.every_sector')" show-label />
            <ChoiceChips v-if="!everySector" :model-value="blueprint.sectors ?? []" :options="sectors" :label="t('studio.info.sectors')" @update:model-value="blueprint.sectors = $event" />
            <ProblemNote at="sectors" />
        </div>
    </section>
</template>
