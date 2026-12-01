<script setup>
import { computed } from 'vue';
import { Plus, Trash2, Zap } from 'lucide-vue-next';
import { AppButton, AppField } from '@/ui';
import { confirmAction } from '@/lib/dialogs';
import { i18n, t } from '@/lib/i18n';
import { AUTOMATION_LIMITS, VALUE_TYPES, asObject, automationsOf, blankAction, blankValue, labelOf } from '@/lib/studio';
import AutomationValue from './AutomationValue.vue';
import LabelPair from './LabelPair.vue';
import ProblemNote from './ProblemNote.vue';

/**
 * A kind of record's automations (VB-5d-3b): when a record is made, a step
 * is taken or a state is reached, do up to five whitelisted actions: set a
 * field, tell people, make a record of this app. Never code. The generator
 * checks each (AutomationCheck); its problems show next to their place.
 * They run in no-code apps only; "Make code" refuses them.
 */
const props = defineProps({ blueprint: { type: Object, required: true }, entity: { type: String, required: true } });
const current = computed(() => props.blueprint.entities[props.entity]);
const list = computed(() => automationsOf(current.value));
const at = (index, rest = '') => `entities.${props.entity}.automations.${index}${rest}`;
const label = (value, fallback) => labelOf(value, i18n.locale) || fallback;

const workflow = computed(() => {
    const value = current.value?.blocks?.workflow;
    return value && typeof value === 'object' ? value : null;
});
const steps = computed(() => Object.entries(asObject(workflow.value?.transitions)).map(([name, step]) => ({ value: name, label: label(step.label, name) })));
const states = computed(() => Object.entries(asObject(workflow.value?.states)).map(([name, text]) => ({ value: name, label: label(text, name) })));
const fieldsOf = (name) => Object.entries(asObject(props.blueprint.entities[name]?.fields)).map(([key, field]) => ({ name: key, ...field, text: label(field.label, key) }));
const settable = computed(() => fieldsOf(props.entity).filter((field) => VALUE_TYPES.includes(field.type) && !field.unique));
const entities = computed(() => Object.entries(props.blueprint.entities).map(([name, entity]) => ({ value: name, label: label(entity.label, name) })));
const hasApproval = computed(() => !!current.value?.blocks?.approval);

function add() {
    current.value.automations = [...list.value, { when: { on: 'created' }, do: [blankAction('set_field', props.entity, props.blueprint)] }];
}
async function remove(index) {
    const ok = await confirmAction({ title: t('studio.automations.remove_title'), message: t('studio.automations.remove_text'), danger: true, confirmLabel: t('studio.remove') });
    if (!ok) return;
    const next = list.value.filter((_, position) => position !== index);
    if (next.length) current.value.automations = next;
    else delete current.value.automations;
}
function setWhen(automation, on) {
    automation.when = on === 'step' ? { on, step: steps.value[0]?.value ?? '' } : on === 'state' ? { on, state: states.value[0]?.value ?? '' } : { on };
}
const addAction = (automation) => automation.do.push(blankAction('set_field', props.entity, props.blueprint));
const removeAction = (automation, number) => automation.do.splice(number, 1);
function setKind(automation, number, kind) {
    automation.do[number] = blankAction(kind, props.entity, props.blueprint);
}

// set_field: a new field starts from a value of its type.
function setField(action, name) {
    action.field = name;
    action.value = blankValue(fieldsOf(props.entity).find((field) => field.name === name));
}
const fieldOf = (entity, name) => fieldsOf(entity).find((field) => field.name === name);

// create_record: the target's link back here, and each of its fields: left empty, a value, or from a field here.
const linksBack = (target) => fieldsOf(target).filter((field) => field.type === 'belongs_to' && field.entity === props.entity);
function setTarget(action, target) {
    action.entity = target;
    action.fields = {};
    const link = linksBack(target)[0]?.name;
    if (link) action.link = link;
    else delete action.link;
}
const setLink = (action, value) => { if (value) action.link = value; else delete action.link; };
const sources = (field) => fieldsOf(props.entity).filter((source) => source.type === field.type
    && (field.type !== 'belongs_to' || source.entity === field.entity)
    && (field.type !== 'enum' || Object.keys(asObject(source.options)).every((option) => Object.hasOwn(asObject(field.options), option))));
const modeOf = (action, name) => {
    const spec = asObject(action.fields)[name];
    return !spec ? '' : Object.hasOwn(spec, 'from') ? 'from' : 'value';
};
function setMode(action, field, mode) {
    const fields = { ...asObject(action.fields) };
    if (mode === 'value') fields[field.name] = { value: blankValue(field) };
    else if (mode === 'from') fields[field.name] = { from: sources(field)[0]?.name ?? '' };
    else delete fields[field.name];
    action.fields = fields;
}
</script>

<template>
    <div v-if="current" class="grid gap-4">
        <section class="card grid gap-2 p-5">
            <div class="flex flex-wrap items-center gap-3">
                <Zap class="size-5 text-accent" aria-hidden="true" />
                <div class="min-w-0 flex-1">
                    <h3 class="text-[14px] font-semibold">{{ t('studio.automations.title') }}</h3>
                    <p class="text-[12.5px] text-muted">{{ t('studio.automations.text') }}</p>
                </div>
                <AppButton size="sm" :icon="Plus" :disabled="list.length >= AUTOMATION_LIMITS.automations" @click="add">{{ t('studio.automations.add') }}</AppButton>
            </div>
            <p class="text-[12px] text-muted">{{ t('studio.automations.app_only') }}</p>
            <ProblemNote :at="`entities.${entity}.automations`" exact />
        </section>

        <p v-if="!list.length" class="card p-5 text-[13.5px] text-muted">{{ t('studio.automations.none') }}</p>

        <section v-for="(automation, index) in list" :key="index" class="card grid gap-4 p-5">
            <div class="flex flex-wrap items-end gap-3">
                <AppField :label="t('studio.automations.when')" v-slot="{ id }" class="min-w-44">
                    <select :id="id" :value="automation.when?.on" class="field-input" @change="setWhen(automation, $event.target.value)">
                        <option value="created">{{ t('studio.automations.on_created') }}</option>
                        <option value="step" :disabled="!steps.length">{{ t('studio.automations.on_step') }}</option>
                        <option value="state" :disabled="!states.length">{{ t('studio.automations.on_state') }}</option>
                    </select>
                </AppField>
                <AppField v-if="automation.when?.on === 'step'" :label="t('studio.automations.step')" v-slot="{ id }" class="min-w-44">
                    <select :id="id" v-model="automation.when.step" class="field-input"><option v-for="step in steps" :key="step.value" :value="step.value">{{ step.label }}</option></select>
                </AppField>
                <AppField v-if="automation.when?.on === 'state'" :label="t('studio.automations.state')" v-slot="{ id }" class="min-w-44">
                    <select :id="id" v-model="automation.when.state" class="field-input"><option v-for="state in states" :key="state.value" :value="state.value">{{ state.label }}</option></select>
                </AppField>
                <span class="flex-1" />
                <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('studio.automations.remove_title')" @click="remove(index)" />
            </div>
            <ProblemNote :at="at(index, '.when')" />

            <ol class="grid gap-3">
                <li v-for="(action, number) in automation.do" :key="number" class="grid gap-3 rounded-lg bg-subtle/60 p-3">
                    <div class="flex flex-wrap items-end gap-3">
                        <AppField :label="t('studio.automations.do', { number: number + 1 })" v-slot="{ id }" class="min-w-44">
                            <select :id="id" :value="action.action" class="field-input" @change="setKind(automation, number, $event.target.value)">
                                <option value="set_field">{{ t('studio.automations.set_field') }}</option>
                                <option value="notify">{{ t('studio.automations.notify') }}</option>
                                <option value="create_record">{{ t('studio.automations.create_record') }}</option>
                            </select>
                        </AppField>

                        <!-- Set a field -->
                        <template v-if="action.action === 'set_field'">
                            <AppField :label="t('studio.automations.field')" v-slot="{ id }" class="min-w-44">
                                <select :id="id" :value="action.field" class="field-input" @change="setField(action, $event.target.value)">
                                    <option v-for="field in settable" :key="field.name" :value="field.name">{{ field.text }}</option>
                                </select>
                            </AppField>
                            <AppField v-if="fieldOf(entity, action.field)" :label="t('studio.automations.value')" v-slot="{ id }" class="min-w-44 flex-1">
                                <AutomationValue :id="id" v-model="action.value" :field="fieldOf(entity, action.field)" />
                            </AppField>
                        </template>

                        <!-- Tell people -->
                        <AppField v-else-if="action.action === 'notify'" :label="t('studio.automations.to')" v-slot="{ id }" class="min-w-44">
                            <select :id="id" v-model="action.to" class="field-input">
                                <option value="maker">{{ t('studio.automations.to_maker') }}</option>
                                <option value="submitter" :disabled="!hasApproval">{{ t('studio.automations.to_submitter') }}</option>
                                <option value="approvers">{{ t('studio.automations.to_approvers') }}</option>
                            </select>
                        </AppField>

                        <!-- Make a record -->
                        <template v-else>
                            <AppField :label="t('studio.automations.entity')" v-slot="{ id }" class="min-w-44">
                                <select :id="id" :value="action.entity" class="field-input" @change="setTarget(action, $event.target.value)">
                                    <option v-for="item in entities" :key="item.value" :value="item.value">{{ item.label }}</option>
                                </select>
                            </AppField>
                            <AppField :label="t('studio.automations.link')" :hint="t('studio.automations.link_hint')" v-slot="{ id }" class="min-w-44">
                                <select :id="id" :value="action.link ?? ''" class="field-input" @change="setLink(action, $event.target.value)">
                                    <option value="">{{ t('studio.automations.no_link') }}</option>
                                    <option v-for="field in linksBack(action.entity)" :key="field.name" :value="field.name">{{ field.text }}</option>
                                </select>
                            </AppField>
                        </template>

                        <span class="flex-1" />
                        <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :disabled="automation.do.length < 2" :aria-label="t('studio.automations.remove_action')" @click="removeAction(automation, number)" />
                    </div>

                    <LabelPair v-if="action.action === 'notify'" v-model="action.message" :label="t('studio.automations.message')" :maxlength="300" />

                    <div v-if="action.action === 'create_record'" class="grid gap-2">
                        <p class="text-[12.5px] font-medium">{{ t('studio.automations.fields') }}</p>
                        <div v-for="field in fieldsOf(action.entity).filter((item) => item.name !== action.link)" :key="field.name"
                             class="grid items-center gap-2 sm:grid-cols-[minmax(0,10rem)_minmax(0,10rem)_1fr]">
                            <span class="text-[13px]">{{ field.text }}<span v-if="field.required" class="text-bad" :title="t('studio.automations.required')"> *</span></span>
                            <select :value="modeOf(action, field.name)" class="field-input" :aria-label="`${field.text}: ${t('studio.automations.fill')}`" @change="setMode(action, field, $event.target.value)">
                                <option value="">{{ t('studio.automations.leave_empty') }}</option>
                                <option value="value" :disabled="!VALUE_TYPES.includes(field.type)">{{ t('studio.automations.fixed') }}</option>
                                <option value="from" :disabled="!sources(field).length">{{ t('studio.automations.from') }}</option>
                            </select>
                            <AutomationValue v-if="modeOf(action, field.name) === 'value'" v-model="action.fields[field.name].value" :field="field" :aria-label="field.text" />
                            <select v-else-if="modeOf(action, field.name) === 'from'" v-model="action.fields[field.name].from" class="field-input" :aria-label="field.text">
                                <option v-for="source in sources(field)" :key="source.name" :value="source.name">{{ source.text }}</option>
                            </select>
                            <span v-else />
                        </div>
                    </div>
                    <ProblemNote :at="at(index, `.do.${number}`)" />
                </li>
            </ol>
            <div>
                <AppButton size="sm" variant="ghost" :icon="Plus" :disabled="automation.do.length >= AUTOMATION_LIMITS.actions" @click="addAction(automation)">{{ t('studio.automations.add_action') }}</AppButton>
            </div>
            <ProblemNote :at="at(index, '.do')" exact />
        </section>
    </div>
</template>
