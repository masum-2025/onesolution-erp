<script setup>
import { computed, inject } from 'vue';
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-vue-next';
import { AppButton, AppField } from '@/ui';
import { confirmAction } from '@/lib/dialogs';
import { i18n, t } from '@/lib/i18n';
import { toast } from '@/lib/toast';
import { NAME, blankField, blankLabel, freeName, labelOf, moveKey, renameEntity, renameField, renameKey, retype, withoutKey } from '@/lib/studio';
import LabelPair from './LabelPair.vue';
import ProblemNote from './ProblemNote.vue';

/**
 * The module's kinds of record and their fields. The order of the fields is
 * the order of the form (the first text field is the title by default).
 */
const props = defineProps({ blueprint: { type: Object, required: true }, entity: { type: String, default: '' } });
const emit = defineEmits(['update:entity']);
const studio = inject('studio');

const types = computed(() => studio.catalogue.value?.field_types ?? []);
const names = computed(() => Object.keys(props.blueprint.entities));
const current = computed(() => props.blueprint.entities[props.entity] ?? null);
const others = computed(() => names.value.filter((name) => name !== props.entity));

function addEntity() {
    const name = freeName(props.blueprint.entities, 'record');
    props.blueprint.entities = { ...props.blueprint.entities, [name]: { label: blankLabel(), plural: blankLabel(), fields: { name: { type: 'text', required: true, label: { en: 'Name', bn: 'নাম' } } } } };
    emit('update:entity', name);
}

function renameEntityTo(name) {
    if (renameEntity(props.blueprint, props.entity, name)) emit('update:entity', name);
    else if (name !== props.entity) toast.error(t('studio.entities.bad_name'));
}

async function removeEntity() {
    const ok = await confirmAction({ title: t('studio.entities.remove_title'), message: t('studio.entities.remove_text', { name: props.entity }), danger: true, confirmLabel: t('studio.remove') });
    if (!ok) return;
    props.blueprint.entities = withoutKey(props.blueprint.entities, props.entity);
    emit('update:entity', Object.keys(props.blueprint.entities)[0] ?? '');
}

const moveEntity = (step) => { props.blueprint.entities = moveKey(props.blueprint.entities, props.entity, step); };

function addField() {
    const entity = current.value;
    entity.fields = { ...entity.fields, [freeName(entity.fields, 'field')]: blankField('text') };
}

function renameFieldTo(from, event) {
    const to = event.target.value.trim();
    if (!renameField(props.blueprint, props.entity, from, to) && to !== from) {
        event.target.value = from;
        toast.error(t('studio.fields.bad_name'));
    }
}

const moveField = (name, step) => { current.value.fields = moveKey(current.value.fields, name, step); };
const removeField = (name) => { current.value.fields = withoutKey(current.value.fields, name); };
const setType = (name, type) => { current.value.fields[name] = retype(current.value.fields[name], type, others.value.length ? others.value : names.value); };

function addOption(field) {
    field.options = { ...field.options, [freeName(field.options ?? {}, 'option')]: blankLabel() };
}
function renameOption(field, from, event) {
    const to = event.target.value.trim();
    if (NAME.test(to) && !Object.hasOwn(field.options, to)) field.options = renameKey(field.options, from, to);
    else if (to !== from) {
        event.target.value = from;
        toast.error(t('studio.fields.bad_name'));
    }
}
const removeOption = (field, key) => { field.options = withoutKey(field.options, key); };
const toggleUnique = (name, on) => {
    const unique = (current.value.unique ?? []).filter((item) => item !== name);
    current.value.unique = on ? [...unique, name] : unique;
    if (!current.value.unique.length) delete current.value.unique;
};
</script>

<template>
    <div class="grid gap-4 lg:grid-cols-[15rem_1fr]">
        <aside class="card h-fit p-3">
            <h3 class="px-2 pb-2 text-[12.5px] font-medium uppercase tracking-wide text-muted">{{ t('studio.entities.title') }}</h3>
            <ul class="grid gap-0.5">
                <li v-for="name in names" :key="name">
                    <button type="button" class="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-start text-[13.5px] transition"
                            :class="name === entity ? 'bg-brand-soft text-brand-text' : 'hover:bg-subtle'" :aria-current="name === entity" @click="emit('update:entity', name)">
                        <span class="min-w-0 flex-1 truncate">{{ labelOf(blueprint.entities[name].label, i18n.locale) || name }}</span>
                        <code dir="ltr" class="text-[11px] text-faint">{{ name }}</code>
                    </button>
                </li>
            </ul>
            <AppButton size="sm" variant="ghost" :icon="Plus" class="mt-2 w-full" @click="addEntity">{{ t('studio.entities.add') }}</AppButton>
        </aside>

        <p v-if="!current" class="card p-5 text-[13.5px] text-muted">{{ t('studio.entities.none_yet') }}</p>
        <section v-else class="grid min-w-0 gap-4">
            <div class="card grid gap-4 p-5">
                <div class="flex flex-wrap items-end gap-3">
                    <AppField :label="t('studio.entities.name')" :hint="t('studio.entities.name_hint')" class="min-w-48 flex-1" v-slot="{ id }">
                        <input :id="id" :key="entity" :value="entity" class="field-input font-mono" dir="ltr" maxlength="31" @change="renameEntityTo($event.target.value.trim())" />
                    </AppField>
                    <div class="flex gap-1">
                        <AppButton size="icon" variant="ghost" :icon="ArrowUp" :aria-label="t('studio.move_up')" :disabled="names[0] === entity" @click="moveEntity(-1)" />
                        <AppButton size="icon" variant="ghost" :icon="ArrowDown" :aria-label="t('studio.move_down')" :disabled="names.at(-1) === entity" @click="moveEntity(1)" />
                        <AppButton size="icon" variant="danger-soft" :icon="Trash2" :aria-label="t('studio.entities.remove_title')" @click="removeEntity" />
                    </div>
                </div>
                <ProblemNote :at="`entities.${entity}`" exact />
                <div class="grid gap-3 sm:grid-cols-2">
                    <AppField :label="t('studio.entities.label')"><LabelPair v-model="current.label" :label="t('studio.entities.label')" /></AppField>
                    <AppField :label="t('studio.entities.plural')"><LabelPair v-model="current.plural" :label="t('studio.entities.plural')" /></AppField>
                </div>
                <ProblemNote :at="`entities.${entity}.label`" /><ProblemNote :at="`entities.${entity}.plural`" />
            </div>

            <div class="card">
                <header class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                    <h3 class="text-[14px] font-semibold">{{ t('studio.fields.title') }}</h3>
                    <span class="text-[12.5px] text-muted">{{ t('studio.fields.order_hint') }}</span>
                    <AppButton size="sm" :icon="Plus" class="ms-auto" @click="addField">{{ t('studio.fields.add') }}</AppButton>
                </header>
                <ProblemNote :at="`entities.${entity}.fields`" exact class="px-5 pt-3" />
                <ol class="divide-y divide-line">
                    <li v-for="(field, name, index) in current.fields" :key="`${entity}.${name}`" class="grid gap-3 px-5 py-4">
                        <div class="grid gap-3 sm:grid-cols-[minmax(0,10rem)_minmax(0,10rem)_1fr_auto] sm:items-start">
                            <input :value="name" class="field-input font-mono" dir="ltr" maxlength="30" :aria-label="t('studio.fields.name')" @change="renameFieldTo(name, $event)" />
                            <select :value="field.type" class="field-input" :aria-label="t('studio.fields.type')" @change="setType(name, $event.target.value)">
                                <option v-for="type in types" :key="type" :value="type">{{ t(`studio.types.${type}`) }}</option>
                            </select>
                            <LabelPair v-model="field.label" :label="t('studio.fields.label')" />
                            <div class="flex gap-1">
                                <AppButton size="icon-sm" variant="ghost" :icon="ArrowUp" :aria-label="t('studio.move_up')" :disabled="index === 0" @click="moveField(name, -1)" />
                                <AppButton size="icon-sm" variant="ghost" :icon="ArrowDown" :aria-label="t('studio.move_down')" :disabled="index === Object.keys(current.fields).length - 1" @click="moveField(name, 1)" />
                                <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('studio.fields.remove')" @click="removeField(name)" />
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-x-5 gap-y-2 text-[13px]">
                            <label class="inline-flex items-center gap-2"><input v-model="field.required" type="checkbox" class="size-4" />{{ t('studio.fields.required') }}</label>
                            <label v-if="['text', 'integer'].includes(field.type)" class="inline-flex items-center gap-2">
                                <input type="checkbox" class="size-4" :checked="(current.unique ?? []).includes(name)" @change="toggleUnique(name, $event.target.checked)" />{{ t('studio.fields.unique') }}
                            </label>
                            <label v-if="field.type === 'text'" class="inline-flex items-center gap-2">{{ t('studio.fields.max') }}
                                <input :value="field.max ?? ''" type="number" min="1" max="255" class="field-input w-24" placeholder="150" @change="field.max = $event.target.value ? Number($event.target.value) : undefined" />
                            </label>
                            <label v-if="field.type === 'belongs_to'" class="inline-flex items-center gap-2">{{ t('studio.fields.entity') }}
                                <select v-model="field.entity" class="field-input w-auto">
                                    <option v-for="other in names" :key="other" :value="other">{{ labelOf(blueprint.entities[other].label, i18n.locale) || other }}</option>
                                </select>
                            </label>
                            <span v-if="field.type === 'belongs_to' || field.type === 'employee'" class="text-[12px] text-muted">{{ t('studio.fields.id_hint') }}</span>
                            <span v-if="field.type === 'money'" class="text-[12px] text-muted">{{ t('studio.fields.money_hint') }}</span>
                        </div>
                        <div v-if="field.type === 'enum'" class="grid gap-2 rounded-lg bg-subtle/60 p-3">
                            <p class="text-[12.5px] font-medium">{{ t('studio.fields.options') }}</p>
                            <div v-for="(option, key) in field.options" :key="key" class="grid gap-2 sm:grid-cols-[minmax(0,9rem)_1fr_auto]">
                                <input :value="key" class="field-input font-mono" dir="ltr" maxlength="30" :aria-label="t('studio.fields.option_key')" @change="renameOption(field, key, $event)" />
                                <LabelPair v-model="field.options[key]" :label="t('studio.fields.option_label')" />
                                <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('studio.remove')" @click="removeOption(field, key)" />
                            </div>
                            <AppButton size="sm" variant="ghost" :icon="Plus" class="justify-self-start" @click="addOption(field)">{{ t('studio.fields.add_option') }}</AppButton>
                        </div>
                        <ProblemNote :at="`entities.${entity}.fields.${name}`" />
                    </li>
                </ol>
            </div>
        </section>
    </div>
</template>
