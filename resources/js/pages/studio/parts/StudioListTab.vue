<script setup>
import { computed } from 'vue';
import { AppField } from '@/ui';
import { i18n, t } from '@/lib/i18n';
import { labelOf } from '@/lib/studio';
import ChoiceChips from './ChoiceChips.vue';
import ProblemNote from './ProblemNote.vue';

/** How a kind of record is listed: its title, the columns, what search looks in, the filters. */
const props = defineProps({ blueprint: { type: Object, required: true }, entity: { type: String, required: true } });
const current = computed(() => props.blueprint.entities[props.entity]);

const fieldsOf = (types) => Object.entries(current.value?.fields ?? {})
    .filter(([, field]) => !types || types.includes(field.type))
    .map(([name, field]) => ({ value: name, label: labelOf(field.label, i18n.locale) || name }));

const titles = computed(() => fieldsOf(['text', 'translatable']));
const searchable = computed(() => fieldsOf(['text', 'long_text']));
const filterable = computed(() => fieldsOf(['enum', 'boolean', 'belongs_to', 'employee']));
const columns = computed(() => fieldsOf(null));

/** Empty = the generator's default (absent from the blueprint). */
const set = (key, value) => {
    if (value === '' || (Array.isArray(value) && !value.length)) delete current.value[key];
    else current.value[key] = value;
};
const autoColumns = computed(() => Object.keys(current.value?.fields ?? {}).slice(0, 4).join(', '));
</script>

<template>
    <section v-if="current" class="card grid gap-5 p-5">
        <AppField :label="t('studio.list_tab.title_field')" :hint="t('studio.list_tab.title_hint')" v-slot="{ id }">
            <select :id="id" :value="current.title ?? ''" class="field-input" @change="set('title', $event.target.value)">
                <option value="">{{ t('studio.list_tab.first_field') }}</option>
                <option v-for="option in titles" :key="option.value" :value="option.value">{{ option.label }}</option>
            </select>
            <ProblemNote :at="`entities.${entity}.title`" />
        </AppField>
        <div class="grid gap-2">
            <h3 class="text-[13.5px] font-medium">{{ t('studio.list_tab.columns') }}</h3>
            <p class="text-[12.5px] text-muted">{{ t('studio.list_tab.columns_hint', { fields: autoColumns }) }}</p>
            <ChoiceChips :model-value="current.columns ?? []" :options="columns" :label="t('studio.list_tab.columns')" @update:model-value="set('columns', $event)" />
            <ProblemNote :at="`entities.${entity}.columns`" />
        </div>
        <div class="grid gap-2">
            <h3 class="text-[13.5px] font-medium">{{ t('studio.list_tab.search') }}</h3>
            <p class="text-[12.5px] text-muted">{{ t('studio.list_tab.search_hint') }}</p>
            <ChoiceChips :model-value="current.search ?? []" :options="searchable" :label="t('studio.list_tab.search')" @update:model-value="set('search', $event)" />
            <ProblemNote :at="`entities.${entity}.search`" />
        </div>
        <div class="grid gap-2">
            <h3 class="text-[13.5px] font-medium">{{ t('studio.list_tab.filters') }}</h3>
            <p class="text-[12.5px] text-muted">{{ t('studio.list_tab.filters_hint') }}</p>
            <ChoiceChips :model-value="current.filters ?? []" :options="filterable" :label="t('studio.list_tab.filters')" @update:model-value="set('filters', $event)" />
            <ProblemNote :at="`entities.${entity}.filters`" />
        </div>
    </section>
</template>
