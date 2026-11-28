<script setup>
import { computed, inject } from 'vue';
import { Plus, Trash2 } from 'lucide-vue-next';
import { AppButton, AppField } from '@/ui';
import { t } from '@/lib/i18n';
import { blankLabel, freeName, renameKey, withoutKey } from '@/lib/studio';
import LabelPair from './LabelPair.vue';
import ProblemNote from './ProblemNote.vue';

/**
 * The module's own business numbers and choices (Rules::get), set by the
 * platform, a partner, a group, a company or a branch. The blocks add their
 * rules themselves (number prefix, approval limit, file size).
 */
const props = defineProps({ blueprint: { type: Object, required: true } });
const studio = inject('studio');
const types = computed(() => studio.catalogue.value?.rule_types ?? []);
const rules = computed(() => props.blueprint.rules ?? []);

const defaults = { integer: 0, boolean: false, string: '', enum: 'first' };
function add() {
    const taken = Object.fromEntries(rules.value.map((rule) => [rule.name, true]));
    props.blueprint.rules = [...rules.value, { name: freeName(taken, 'setting'), type: 'integer', default: 0, label: blankLabel(), description: blankLabel() }];
}
const remove = (index) => {
    props.blueprint.rules = rules.value.filter((_, at) => at !== index);
    if (!props.blueprint.rules.length) delete props.blueprint.rules;
};
function setType(rule, type) {
    rule.type = type;
    rule.default = defaults[type];
    if (type === 'enum') rule.options = rule.options ?? { first: blankLabel() };
    else delete rule.options;
    if (type !== 'integer') {
        delete rule.min;
        delete rule.max;
    }
}
const number = (value) => (value === '' ? undefined : Number(value));
function setBound(rule, key, value) {
    if (value === '') delete rule[key];
    else rule[key] = Number(value);
}
const addOption = (rule) => { rule.options = { ...rule.options, [freeName(rule.options ?? {}, 'option')]: blankLabel() }; };
function renameOption(rule, from, to) {
    rule.options = renameKey(rule.options, from, to);
    if (rule.default === from) rule.default = to;
}
const removeOption = (rule, key) => { rule.options = withoutKey(rule.options, key); };
</script>

<template>
    <section class="card">
        <header class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
            <div class="min-w-0 flex-1">
                <h3 class="text-[14px] font-semibold">{{ t('studio.rules.title') }}</h3>
                <p class="text-[12.5px] text-muted">{{ t('studio.rules.text') }}</p>
            </div>
            <AppButton size="sm" :icon="Plus" @click="add">{{ t('studio.rules.add') }}</AppButton>
        </header>
        <p v-if="!rules.length" class="px-5 py-6 text-[13.5px] text-muted">{{ t('studio.rules.none') }}</p>
        <ol class="divide-y divide-line">
            <li v-for="(rule, index) in rules" :key="index" class="grid gap-3 px-5 py-4">
                <div class="grid gap-3 sm:grid-cols-[minmax(0,12rem)_minmax(0,9rem)_minmax(0,12rem)_auto] sm:items-end">
                    <AppField :label="t('studio.rules.name')" v-slot="{ id }">
                        <div class="flex items-center gap-1"><code dir="ltr" class="text-[12px] text-faint">{{ blueprint.key }}.</code>
                            <input :id="id" v-model.trim="rule.name" class="field-input min-w-0 font-mono" dir="ltr" maxlength="40" /></div>
                    </AppField>
                    <AppField :label="t('studio.rules.type')" v-slot="{ id }">
                        <select :id="id" :value="rule.type" class="field-input" @change="setType(rule, $event.target.value)">
                            <option v-for="type in types" :key="type" :value="type">{{ t(`studio.rule_types.${type}`) }}</option>
                        </select>
                    </AppField>
                    <AppField :label="t('studio.rules.default')" v-slot="{ id }">
                        <input v-if="rule.type === 'integer'" :id="id" :value="rule.default" type="number" class="field-input" @change="rule.default = number($event.target.value) ?? 0" />
                        <select v-else-if="rule.type === 'boolean'" :id="id" :value="String(rule.default)" class="field-input" @change="rule.default = $event.target.value === 'true'">
                            <option value="true">{{ t('studio.words.yes') }}</option><option value="false">{{ t('studio.words.no') }}</option>
                        </select>
                        <select v-else-if="rule.type === 'enum'" :id="id" v-model="rule.default" class="field-input" dir="ltr">
                            <option v-for="(label, key) in rule.options" :key="key" :value="key">{{ key }}</option>
                        </select>
                        <input v-else :id="id" v-model="rule.default" class="field-input" maxlength="150" />
                    </AppField>
                    <AppButton size="icon" variant="ghost" :icon="Trash2" :aria-label="t('studio.remove')" @click="remove(index)" />
                </div>
                <div v-if="rule.type === 'integer'" class="flex flex-wrap gap-3 text-[13px]">
                    <label class="inline-flex items-center gap-2">{{ t('studio.rules.min') }}<input :value="rule.min ?? ''" type="number" class="field-input w-28" @change="setBound(rule, 'min', $event.target.value)" /></label>
                    <label class="inline-flex items-center gap-2">{{ t('studio.rules.max') }}<input :value="rule.max ?? ''" type="number" class="field-input w-28" @change="setBound(rule, 'max', $event.target.value)" /></label>
                </div>
                <div v-if="rule.type === 'enum'" class="grid gap-2 rounded-lg bg-subtle/60 p-3">
                    <div v-for="(label, key) in rule.options" :key="key" class="grid gap-2 sm:grid-cols-[minmax(0,9rem)_1fr_auto]">
                        <input :value="key" class="field-input font-mono" dir="ltr" maxlength="30" :aria-label="t('studio.fields.option_key')" @change="renameOption(rule, key, $event.target.value.trim())" />
                        <LabelPair v-model="rule.options[key]" :label="t('studio.fields.option_label')" />
                        <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('studio.remove')" @click="removeOption(rule, key)" />
                    </div>
                    <AppButton size="sm" variant="ghost" :icon="Plus" class="justify-self-start" @click="addOption(rule)">{{ t('studio.fields.add_option') }}</AppButton>
                </div>
                <AppField :label="t('studio.rules.label')"><LabelPair v-model="rule.label" :label="t('studio.rules.label')" /></AppField>
                <AppField :label="t('studio.rules.description')"><LabelPair v-model="rule.description" :label="t('studio.rules.description')" :maxlength="300" /></AppField>
                <ProblemNote :at="`rules.${index}`" />
            </li>
        </ol>
    </section>
</template>
