<script setup>
import { computed } from 'vue';
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-vue-next';
import { AppButton, AppSwitch } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import { confirmAction } from '@/lib/dialogs';
import { i18n, t } from '@/lib/i18n';
import { toast } from '@/lib/toast';
import { blankBlock, blankLabel, freeName, labelOf, moveKey, renameState, renameStep, withoutKey } from '@/lib/studio';
import ChoiceChips from './ChoiceChips.vue';
import LabelPair from './LabelPair.vue';
import ProblemNote from './ProblemNote.vue';

/**
 * A kind of record's states and the steps between them. The first state is
 * where a new record starts; locked states allow no change, removal or files.
 */
const props = defineProps({ blueprint: { type: Object, required: true }, entity: { type: String, required: true } });
const current = computed(() => props.blueprint.entities[props.entity]);
const workflow = computed(() => {
    const value = current.value?.blocks?.workflow;
    return value && typeof value === 'object' ? value : null;
});
const at = computed(() => `entities.${props.entity}.blocks.workflow`);
const stateNames = computed(() => Object.keys(workflow.value?.states ?? {}));
const stateOptions = computed(() => Object.entries(workflow.value?.states ?? {}).map(([name, label]) => ({ value: name, label: labelOf(label, i18n.locale) || name })));

async function toggle(on) {
    if (on) {
        current.value.blocks = { ...(current.value.blocks ?? {}), workflow: blankBlock('workflow', current.value) };
        return;
    }
    const ok = await confirmAction({ title: t('studio.workflow.off_title'), message: t('studio.workflow.off_text'), danger: true, confirmLabel: t('studio.workflow.off') });
    if (ok) current.value.blocks = withoutKey(current.value.blocks, 'workflow');
}

function addState() {
    workflow.value.states = { ...workflow.value.states, [freeName(workflow.value.states, 'state')]: blankLabel() };
}
function renameStateTo(from, event) {
    const to = event.target.value.trim();
    if (!renameState(current.value, from, to) && to !== from) {
        event.target.value = from;
        toast.error(t('studio.fields.bad_name'));
    }
}
const moveState = (name, step) => { workflow.value.states = moveKey(workflow.value.states, name, step); };
function removeState(name) {
    workflow.value.states = withoutKey(workflow.value.states, name);
    workflow.value.locked = (workflow.value.locked ?? []).filter((state) => state !== name);
}
function toggleLocked(name, on) {
    const locked = (workflow.value.locked ?? []).filter((state) => state !== name);
    workflow.value.locked = on ? [...locked, name] : locked;
}

function addStep() {
    const [first, second] = stateNames.value;
    workflow.value.transitions = { ...workflow.value.transitions, [freeName(workflow.value.transitions, 'step')]: { from: first ? [first] : [], to: second ?? '', label: blankLabel() } };
}
function renameStepTo(from, event) {
    const to = event.target.value.trim();
    if (!renameStep(current.value, from, to) && to !== from) {
        event.target.value = from;
        toast.error(t('studio.workflow.bad_step'));
    }
}
const removeStep = (name) => { workflow.value.transitions = withoutKey(workflow.value.transitions, name); };
</script>

<template>
    <section v-if="current" class="grid gap-4">
        <div class="card flex flex-wrap items-center gap-3 p-5">
            <div class="min-w-0 flex-1">
                <h3 class="text-[14px] font-semibold">{{ t('studio.workflow.title') }}</h3>
                <p class="text-[12.5px] text-muted">{{ t('studio.workflow.text') }}</p>
            </div>
            <AppSwitch :model-value="!!workflow" :label="t('studio.workflow.on')" show-label @update:model-value="toggle" />
        </div>

        <template v-if="workflow">
            <ProblemNote :at="at" exact />
            <div class="card">
                <header class="flex items-center gap-2 border-b border-line px-5 py-3">
                    <h3 class="text-[14px] font-semibold">{{ t('studio.workflow.states') }}</h3>
                    <AppButton size="sm" :icon="Plus" class="ms-auto" @click="addState">{{ t('studio.workflow.add_state') }}</AppButton>
                </header>
                <ProblemNote :at="`${at}.states`" exact class="px-5 pt-3" />
                <ol class="divide-y divide-line">
                    <li v-for="(label, name, index) in workflow.states" :key="name" class="grid gap-2 px-5 py-3">
                        <div class="grid gap-3 sm:grid-cols-[minmax(0,10rem)_1fr_auto_auto] sm:items-center">
                            <input :value="name" class="field-input font-mono" dir="ltr" maxlength="30" :aria-label="t('studio.workflow.state_name')" @change="renameStateTo(name, $event)" />
                            <LabelPair v-model="workflow.states[name]" :label="t('studio.workflow.state_label')" />
                            <span class="flex items-center gap-3 text-[13px]">
                                <AppBadge v-if="index === 0" tone="brand">{{ t('studio.workflow.start') }}</AppBadge>
                                <label v-else class="inline-flex items-center gap-2"><input type="checkbox" class="size-4" :checked="(workflow.locked ?? []).includes(name)" @change="toggleLocked(name, $event.target.checked)" />{{ t('studio.workflow.locked') }}</label>
                            </span>
                            <span class="flex gap-1">
                                <AppButton size="icon-sm" variant="ghost" :icon="ArrowUp" :aria-label="t('studio.move_up')" :disabled="index === 0" @click="moveState(name, -1)" />
                                <AppButton size="icon-sm" variant="ghost" :icon="ArrowDown" :aria-label="t('studio.move_down')" :disabled="index === stateNames.length - 1" @click="moveState(name, 1)" />
                                <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('studio.remove')" @click="removeState(name)" />
                            </span>
                        </div>
                        <ProblemNote :at="`${at}.states.${name}`" />
                        <ProblemNote :at="`${at}.locked.${name}`" />
                    </li>
                </ol>
            </div>

            <div class="card">
                <header class="flex items-center gap-2 border-b border-line px-5 py-3">
                    <h3 class="text-[14px] font-semibold">{{ t('studio.workflow.steps') }}</h3>
                    <AppButton size="sm" :icon="Plus" class="ms-auto" @click="addStep">{{ t('studio.workflow.add_step') }}</AppButton>
                </header>
                <ProblemNote :at="`${at}.transitions`" exact class="px-5 pt-3" />
                <ol class="divide-y divide-line">
                    <li v-for="(step, name) in workflow.transitions" :key="name" class="grid gap-3 px-5 py-4">
                        <div class="grid gap-3 sm:grid-cols-[minmax(0,10rem)_1fr_auto] sm:items-center">
                            <input :value="name" class="field-input font-mono" dir="ltr" maxlength="30" :aria-label="t('studio.workflow.step_name')" @change="renameStepTo(name, $event)" />
                            <LabelPair v-model="step.label" :label="t('studio.workflow.step_label')" />
                            <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('studio.remove')" @click="removeStep(name)" />
                        </div>
                        <div class="grid gap-3 text-[13px] sm:grid-cols-2">
                            <div class="grid gap-1.5">
                                <span class="font-medium">{{ t('studio.workflow.from') }}</span>
                                <ChoiceChips v-model="step.from" :options="stateOptions" :label="t('studio.workflow.from')" />
                            </div>
                            <label class="grid gap-1.5">
                                <span class="font-medium">{{ t('studio.workflow.to') }}</span>
                                <select v-model="step.to" class="field-input">
                                    <option v-for="option in stateOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                                </select>
                            </label>
                        </div>
                        <div class="flex flex-wrap items-center gap-x-5 gap-y-2 text-[13px]">
                            <label class="inline-flex items-center gap-2">{{ t('studio.workflow.who') }}
                                <select :value="step.permission ?? 'manage'" class="field-input w-auto" @change="step.permission = $event.target.value">
                                    <option value="manage">{{ t('studio.workflow.who_manage') }}</option>
                                    <option value="approve">{{ t('studio.workflow.who_approve') }}</option>
                                </select>
                            </label>
                            <label class="inline-flex items-center gap-2"><input v-model="step.not_by_maker" type="checkbox" class="size-4" />{{ t('studio.workflow.not_by_maker') }}</label>
                        </div>
                        <ProblemNote :at="`${at}.transitions.${name}`" />
                    </li>
                </ol>
            </div>
        </template>
    </section>
</template>
