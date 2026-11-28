<script setup>
import { computed, inject } from 'vue';
import { AppButton, AppField, AppSwitch } from '@/ui';
import { i18n, t } from '@/lib/i18n';
import { blankBlock, labelOf, withoutKey } from '@/lib/studio';
import ChoiceChips from './ChoiceChips.vue';
import LabelPair from './LabelPair.vue';
import ProblemNote from './ProblemNote.vue';

/**
 * A kind of record's ready-made blocks (each with its own security and
 * tests in the generator): numbers, papers, a second person's approval, the
 * portal, posting to the books. The workflow has its own tab.
 */
const props = defineProps({ blueprint: { type: Object, required: true }, entity: { type: String, required: true } });
const studio = inject('studio');
const current = computed(() => props.blueprint.entities[props.entity]);
const blocks = computed(() => current.value?.blocks ?? {});
const at = (block) => `entities.${props.entity}.blocks.${block}`;
const on = (block) => blocks.value[block] !== undefined && blocks.value[block] !== false && blocks.value[block] !== null;
const options = (block) => (typeof blocks.value[block] === 'object' && blocks.value[block] ? blocks.value[block] : {});

function toggle(block, value) {
    const next = { ...(current.value.blocks ?? {}) };
    if (value) next[block] = blankBlock(block, current.value);
    else delete next[block];
    current.value.blocks = next;
}

const workflow = computed(() => (on('workflow') ? options('workflow') : null));
const steps = computed(() => Object.entries(workflow.value?.transitions ?? {}).map(([name, step]) => ({ value: name, label: labelOf(step.label, i18n.locale) || name })));
const states = computed(() => Object.entries(workflow.value?.states ?? {}).map(([name, label]) => ({ value: name, label: labelOf(label, i18n.locale) || name })));
const fields = (types, entity = current.value) => Object.entries(entity?.fields ?? {})
    .filter(([, field]) => !types || types.includes(field.type))
    .map(([name, field]) => ({ value: name, label: labelOf(field.label, i18n.locale) || name }));
const accountTypes = computed(() => studio.catalogue.value?.account_types ?? []);
const hasAccounting = computed(() => (props.blueprint.requires ?? []).includes('accounting'));
const addAccounting = () => { props.blueprint.requires = [...(props.blueprint.requires ?? []), 'accounting']; };

/** Optional values left out of the blueprint when empty (the generator's default then applies). */
function setOption(block, key, value) {
    const target = blocks.value[block];
    if (value === '' || value === null || (Array.isArray(value) && !value.length)) delete target[key];
    else target[key] = value;
}

// Portal children: other kinds of record linking to this one (belongs_to).
const linking = computed(() => Object.entries(props.blueprint.entities)
    .filter(([name, entity]) => name !== props.entity && Object.values(entity.fields ?? {}).some((field) => field.type === 'belongs_to' && field.entity === props.entity))
    .map(([name, entity]) => ({ name, entity })));
const children = computed(() => (typeof options('portal').children === 'object' ? options('portal').children : {}));
function toggleChild(name, value) {
    const portal = blocks.value.portal;
    const next = { ...children.value };
    if (value) next[name] = { details: [] };
    else delete next[name];
    if (Object.keys(next).length) portal.children = next;
    else delete portal.children;
}
const childStates = (entity) => Object.entries(entity.blocks?.workflow?.states ?? {}).map(([name, label]) => ({ value: name, label: labelOf(label, i18n.locale) || name }));
const setChild = (name, key, value) => {
    if (Array.isArray(value) && !value.length) delete children.value[name][key];
    else children.value[name][key] = value;
};
</script>

<template>
    <div v-if="current" class="grid gap-4">
        <!-- Numbering -->
        <section class="card grid gap-3 p-5">
            <div class="flex flex-wrap items-center gap-3">
                <div class="min-w-0 flex-1"><h3 class="text-[14px] font-semibold">{{ t('studio.blocks.numbering') }}</h3><p class="text-[12.5px] text-muted">{{ t('studio.blocks.numbering_text') }}</p></div>
                <AppSwitch :model-value="on('numbering')" :label="t('studio.blocks.numbering')" @update:model-value="toggle('numbering', $event)" />
            </div>
            <AppField v-if="on('numbering')" :label="t('studio.blocks.prefix')" :hint="t('studio.blocks.prefix_hint')" v-slot="{ id }">
                <input :id="id" :value="options('numbering').prefix ?? ''" class="field-input w-40 font-mono uppercase" dir="ltr" maxlength="8" @input="setOption('numbering', 'prefix', $event.target.value.trim())" />
            </AppField>
            <ProblemNote :at="at('numbering')" />
        </section>

        <!-- Attachments -->
        <section class="card grid gap-3 p-5">
            <div class="flex flex-wrap items-center gap-3">
                <div class="min-w-0 flex-1"><h3 class="text-[14px] font-semibold">{{ t('studio.blocks.attachments') }}</h3><p class="text-[12.5px] text-muted">{{ t('studio.blocks.attachments_text') }}</p></div>
                <AppSwitch :model-value="on('attachments')" :label="t('studio.blocks.attachments')" @update:model-value="toggle('attachments', $event)" />
            </div>
            <AppField v-if="on('attachments')" :label="t('studio.blocks.max_files')" v-slot="{ id }">
                <input :id="id" :value="options('attachments').max_files ?? 10" type="number" min="1" max="50" class="field-input w-28" @change="blocks.attachments.max_files = Number($event.target.value)" />
            </AppField>
            <ProblemNote :at="at('attachments')" />
        </section>

        <!-- Approval -->
        <section class="card grid gap-3 p-5">
            <div class="flex flex-wrap items-center gap-3">
                <div class="min-w-0 flex-1"><h3 class="text-[14px] font-semibold">{{ t('studio.blocks.approval') }}</h3><p class="text-[12.5px] text-muted">{{ t('studio.blocks.approval_text') }}</p></div>
                <AppSwitch :model-value="on('approval')" :label="t('studio.blocks.approval')" :disabled="!workflow && !on('approval')" @update:model-value="toggle('approval', $event)" />
            </div>
            <p v-if="!workflow" class="text-[12.5px] text-warn">{{ t('studio.blocks.needs_workflow') }}</p>
            <div v-if="on('approval')" class="grid gap-3 sm:grid-cols-3">
                <AppField :label="t('studio.blocks.approve_step')" v-slot="{ id }">
                    <select :id="id" :value="options('approval').approve ?? ''" class="field-input" @change="setOption('approval', 'approve', $event.target.value)">
                        <option v-for="step in steps" :key="step.value" :value="step.value">{{ step.label }}</option>
                    </select>
                </AppField>
                <AppField :label="t('studio.blocks.reject_step')" v-slot="{ id }">
                    <select :id="id" :value="options('approval').reject ?? ''" class="field-input" @change="setOption('approval', 'reject', $event.target.value)">
                        <option value="">{{ t('studio.blocks.none_or_reject') }}</option>
                        <option v-for="step in steps" :key="step.value" :value="step.value">{{ step.label }}</option>
                    </select>
                </AppField>
                <AppField :label="t('studio.blocks.amount')" :hint="t('studio.blocks.amount_hint')" v-slot="{ id }">
                    <select :id="id" :value="options('approval').amount ?? ''" class="field-input" @change="setOption('approval', 'amount', $event.target.value)">
                        <option value="">{{ t('studio.blocks.always_waits') }}</option>
                        <option v-for="field in fields(['money'])" :key="field.value" :value="field.value">{{ field.label }}</option>
                    </select>
                </AppField>
            </div>
            <ProblemNote :at="at('approval')" />
        </section>

        <!-- Portal -->
        <section class="card grid gap-3 p-5">
            <div class="flex flex-wrap items-center gap-3">
                <div class="min-w-0 flex-1"><h3 class="text-[14px] font-semibold">{{ t('studio.blocks.portal') }}</h3><p class="text-[12.5px] text-muted">{{ t('studio.blocks.portal_text') }}</p></div>
                <AppSwitch :model-value="on('portal')" :label="t('studio.blocks.portal')" @update:model-value="toggle('portal', $event)" />
            </div>
            <template v-if="on('portal')">
                <div class="grid gap-1.5 text-[13px]">
                    <span class="font-medium">{{ t('studio.blocks.portal_details') }}</span>
                    <ChoiceChips :model-value="options('portal').details ?? []" :options="fields(null)" :label="t('studio.blocks.portal_details')" @update:model-value="setOption('portal', 'details', $event)" />
                </div>
                <div v-if="workflow" class="grid gap-1.5 text-[13px]">
                    <span class="font-medium">{{ t('studio.blocks.portal_states') }}</span>
                    <span class="text-[12px] text-muted">{{ t('studio.blocks.portal_states_hint') }}</span>
                    <ChoiceChips :model-value="options('portal').states ?? []" :options="states" :label="t('studio.blocks.portal_states')" @update:model-value="setOption('portal', 'states', $event)" />
                </div>
                <div class="grid gap-2 text-[13px]">
                    <span class="font-medium">{{ t('studio.blocks.portal_children') }}</span>
                    <span v-if="!linking.length" class="text-[12px] text-muted">{{ t('studio.blocks.portal_no_children') }}</span>
                    <div v-for="child in linking" :key="child.name" class="grid gap-2 rounded-lg bg-subtle/60 p-3">
                        <label class="inline-flex items-center gap-2 font-medium">
                            <input type="checkbox" class="size-4" :checked="!!children[child.name]" @change="toggleChild(child.name, $event.target.checked)" />
                            {{ labelOf(child.entity.plural ?? child.entity.label, i18n.locale) || child.name }}
                        </label>
                        <template v-if="children[child.name]">
                            <ChoiceChips :model-value="children[child.name].details ?? []" :options="fields(null, child.entity)" :label="t('studio.blocks.portal_details')" @update:model-value="setChild(child.name, 'details', $event)" />
                            <ChoiceChips v-if="childStates(child.entity).length" :model-value="children[child.name].states ?? []" :options="childStates(child.entity)" :label="t('studio.blocks.portal_states')" @update:model-value="setChild(child.name, 'states', $event)" />
                        </template>
                    </div>
                </div>
            </template>
            <ProblemNote :at="at('portal')" />
        </section>

        <!-- Posting to the books -->
        <section class="card grid gap-3 p-5">
            <div class="flex flex-wrap items-center gap-3">
                <div class="min-w-0 flex-1"><h3 class="text-[14px] font-semibold">{{ t('studio.blocks.ledger_posting') }}</h3><p class="text-[12.5px] text-muted">{{ t('studio.blocks.ledger_text') }}</p></div>
                <AppSwitch :model-value="on('ledger_posting')" :label="t('studio.blocks.ledger_posting')" :disabled="!workflow && !on('ledger_posting')" @update:model-value="toggle('ledger_posting', $event)" />
            </div>
            <p v-if="!workflow" class="text-[12.5px] text-warn">{{ t('studio.blocks.needs_workflow') }}</p>
            <p v-if="on('ledger_posting') && !hasAccounting" class="flex flex-wrap items-center gap-2 text-[12.5px] text-warn">
                {{ t('studio.blocks.needs_accounting') }}
                <AppButton size="sm" @click="addAccounting">{{ t('studio.blocks.add_accounting') }}</AppButton>
            </p>
            <div v-if="on('ledger_posting')" class="grid gap-4">
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <AppField :label="t('studio.blocks.post_on')" v-slot="{ id }">
                        <select :id="id" v-model="blocks.ledger_posting.on" class="field-input"><option v-for="step in steps" :key="step.value" :value="step.value">{{ step.label }}</option></select>
                    </AppField>
                    <AppField :label="t('studio.blocks.reverse_on')" v-slot="{ id }">
                        <select :id="id" :value="options('ledger_posting').reverse_on ?? ''" class="field-input" @change="setOption('ledger_posting', 'reverse_on', $event.target.value)">
                            <option value="">{{ t('studio.blocks.never') }}</option>
                            <option v-for="step in steps" :key="step.value" :value="step.value">{{ step.label }}</option>
                        </select>
                    </AppField>
                    <AppField :label="t('studio.blocks.amount')" v-slot="{ id }">
                        <select :id="id" v-model="blocks.ledger_posting.amount" class="field-input"><option v-for="field in fields(['money'])" :key="field.value" :value="field.value">{{ field.label }}</option></select>
                    </AppField>
                    <AppField :label="t('studio.blocks.date')" v-slot="{ id }">
                        <select :id="id" :value="options('ledger_posting').date ?? ''" class="field-input" @change="setOption('ledger_posting', 'date', $event.target.value)">
                            <option value="">{{ t('studio.blocks.date_today') }}</option>
                            <option v-for="field in fields(['date'])" :key="field.value" :value="field.value">{{ field.label }}</option>
                        </select>
                    </AppField>
                </div>
                <div v-for="side in ['debit', 'credit']" :key="side" class="grid gap-2 rounded-lg bg-subtle/60 p-3 sm:grid-cols-[minmax(0,11rem)_minmax(0,9rem)_1fr]">
                    <p class="text-[12.5px] font-medium sm:col-span-3">{{ t(`studio.blocks.${side}`) }}</p>
                    <input v-model.trim="blocks.ledger_posting[side].key" class="field-input font-mono" dir="ltr" maxlength="40" :placeholder="t('studio.blocks.posting_key')" :aria-label="t('studio.blocks.posting_key')" />
                    <select v-model="blocks.ledger_posting[side].type" class="field-input" :aria-label="t('studio.blocks.account_type')">
                        <option v-for="type in accountTypes" :key="type" :value="type">{{ t(`studio.account_types.${type}`) }}</option>
                    </select>
                    <LabelPair v-model="blocks.ledger_posting[side].label" :label="t('studio.blocks.posting_label')" />
                </div>
            </div>
            <ProblemNote :at="at('ledger_posting')" />
        </section>
    </div>
</template>
