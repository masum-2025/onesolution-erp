<script setup>
import { computed, reactive, ref } from 'vue';
import { ArrowDown, ArrowUp, ListChecks, Plus, Sparkles, Trash2 } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, AppSwitch, CountInput, PageFrame, toast } from '@/ui';
import TranslatedFields from '@/components/TranslatedFields.vue';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { i18n, t } from '@/lib/i18n';
import { merchandisingApi } from '../api';

/**
 * The company's TNA templates: milestones counted from the ship date
 * (before or after) or from the order date. Ready-made lists (garments,
 * furniture, any product) are added once and then changed freely; a
 * template is switched off, never removed.
 */
const merchandising = merchandisingApi(currentOrganization().id);
const list = useResource(() => merchandising.templates());
const presets = useResource(() => merchandising.presets());
const rows = computed(() => list.data.value?.data ?? []);
const manages = computed(() => can('merchandising.manage'));
const busy = ref(null);

async function apply(preset) {
    busy.value = preset.key;
    try {
        const { data } = await merchandising.applyPreset(preset.key);
        toast.success(data.templates ? t('merchandising.templates.added', { count: data.templates }) : t('merchandising.templates.had_it'));
        list.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
const presetName = (preset) => preset.name[i18n.locale] ?? preset.name.en;
const presetText = (preset) => preset.description[i18n.locale] ?? preset.description.en;

// Making or changing one: code, name, on/off, milestones in order.
const editing = ref(null);
const form = reactive({ code: '', name: {}, is_active: true, tasks: [] });
const errors = ref({});
const codeOf = (text) => String(text ?? '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').replace(/^[^a-z]+/, '').slice(0, 30);

function open(template = null) {
    errors.value = {};
    Object.assign(form, {
        code: template?.code ?? '', name: { ...(template?.names ?? {}) }, is_active: template?.is_active ?? true,
        tasks: (template?.tasks ?? []).map((task) => ({
            code: task.code, name: { ...task.names }, anchor: task.anchor, before: task.offset_days < 0, days: Math.abs(task.offset_days),
            department: task.department ?? '', is_critical: task.is_critical,
        })),
    });
    if (!form.tasks.length) addTask();
    editing.value = { template };
}
function addTask() {
    form.tasks.push({ code: '', name: {}, anchor: 'ship_on', before: true, days: 0, department: '', is_critical: false });
}
const move = (index, by) => {
    const [item] = form.tasks.splice(index, 1);
    form.tasks.splice(index + by, 0, item);
};

async function save() {
    const texts = (value) => Object.fromEntries(Object.entries(value).map(([key, text]) => [key, (text ?? '').trim() || null]));
    const body = {
        code: form.code.trim(), name: texts(form.name),
        tasks: form.tasks.map((task) => ({
            code: task.code || codeOf(task.name.en), name: texts(task.name), anchor: task.anchor,
            offset_days: (task.anchor === 'ship_on' && task.before ? -1 : 1) * (Number(task.days) || 0), department: task.department.trim() || null, is_critical: task.is_critical,
        })),
    };
    const template = editing.value.template;
    busy.value = 'save';
    errors.value = {};
    try {
        if (template) await merchandising.updateTemplate(template.id, { ...body, is_active: form.is_active, base_version: template.version });
        else await merchandising.createTemplate(body);
        toast.success(t('merchandising.common.saved'));
        editing.value = null;
        list.reload();
    } catch (error) {
        if (error.code === 'version_conflict') list.reload();
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

const when = (task) => (task.anchor === 'order_on'
    ? t('merchandising.templates.after_order', { days: task.offset_days })
    : task.offset_days < 0 ? t('merchandising.templates.before_ship', { days: -task.offset_days }) : t('merchandising.templates.after_ship', { days: task.offset_days }));
</script>

<template>
    <PageFrame guide="merchandising.guide.templates" :guide-settings="{ name: 'module-settings', params: { module: 'merchandising' } }" :title="t('merchandising.templates.title')" :description="t('merchandising.templates.text')" width="xl" :resource="list">
        <template v-if="manages" #actions>
            <AppButton variant="primary" :icon="Plus" @click="open()">{{ t('merchandising.templates.new') }}</AppButton>
        </template>

        <section v-if="manages && (presets.data.value?.data ?? []).length" class="card mb-5 p-5">
            <h2 class="flex items-center gap-2 text-[14.5px] font-semibold"><Sparkles class="size-4" aria-hidden="true" />{{ t('merchandising.templates.presets') }}</h2>
            <p class="mt-1 text-[13px] text-muted">{{ t('merchandising.templates.presets_text') }}</p>
            <ul class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
                <li v-for="preset in presets.data.value.data" :key="preset.key" class="rounded-xl border border-line p-3">
                    <p class="text-[14px] font-medium">{{ presetName(preset) }}</p>
                    <p class="mt-0.5 text-[12.5px] text-muted">{{ presetText(preset) }}</p>
                    <AppButton size="sm" variant="secondary" class="mt-2" :loading="busy === preset.key" @click="apply(preset)">{{ t('merchandising.templates.add') }}</AppButton>
                </li>
            </ul>
        </section>

        <p v-if="!rows.length" class="card px-5 py-6 text-center text-[13px] text-muted">{{ t('merchandising.templates.empty') }}</p>
        <section v-for="template in rows" :key="template.id" class="card mb-4">
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3">
                <h2 class="min-w-0 flex-1 text-[14.5px] font-semibold">{{ template.name }} <span class="font-mono text-[12px] font-normal text-muted" dir="ltr">{{ template.code }}</span></h2>
                <AppBadge v-if="!template.is_active" tone="neutral">{{ t('merchandising.templates.off') }}</AppBadge>
                <AppButton v-if="manages" size="sm" variant="ghost" @click="open(template)">{{ t('merchandising.common.edit') }}</AppButton>
            </div>
            <ol class="divide-y divide-line">
                <li v-for="task in template.tasks" :key="task.code" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-5 py-2 text-[13.5px]">
                    <span class="min-w-0 flex-1">{{ task.name }}<template v-if="task.department"> · <span class="text-muted">{{ task.department }}</span></template></span>
                    <span class="text-[12.5px] text-muted">{{ when(task) }}</span>
                    <AppBadge v-if="task.is_critical" tone="bad">{{ t('merchandising.tna.critical') }}</AppBadge>
                </li>
            </ol>
        </section>

        <AppDialog :open="!!editing" size="lg" :icon="ListChecks" :title="editing?.template ? t('merchandising.templates.edit') : t('merchandising.templates.new')" :description="t('merchandising.templates.dialog_text')" @close="editing = null">
            <form id="merchandising-template" class="grid gap-4" novalidate @submit.prevent="save">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <AppField v-slot="{ id }" :label="t('merchandising.templates.code')" :error="errors.code?.[0]">
                        <input :id="id" v-model="form.code" class="field-input font-mono uppercase" maxlength="30" dir="ltr" />
                    </AppField>
                    <div class="sm:col-span-2"><TranslatedFields v-model="form.name" :label="t('merchandising.templates.name')" :errors="errors" required :maxlength="80" /></div>
                </div>
                <AppSwitch v-if="editing?.template" v-model="form.is_active" show-label :label="t('merchandising.templates.active')" />
                <fieldset class="grid gap-3">
                    <legend class="text-[13px] font-semibold">{{ t('merchandising.templates.milestones') }}</legend>
                    <p v-if="errors.tasks?.[0]" class="text-[12.5px] text-bad" role="alert">{{ errors.tasks[0] }}</p>
                    <div v-for="(task, index) in form.tasks" :key="index" class="grid gap-3 rounded-xl border border-line p-3">
                        <div class="flex items-center gap-1">
                            <span class="min-w-0 flex-1 truncate text-[13px] font-medium">{{ index + 1 }}. {{ task.name.en || t('merchandising.tna.milestone') }}</span>
                            <AppButton size="icon-sm" variant="ghost" :icon="ArrowUp" :disabled="index === 0" :aria-label="t('merchandising.templates.up')" @click="move(index, -1)" />
                            <AppButton size="icon-sm" variant="ghost" :icon="ArrowDown" :disabled="index === form.tasks.length - 1" :aria-label="t('merchandising.templates.down')" @click="move(index, 1)" />
                            <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :disabled="form.tasks.length === 1" :aria-label="t('merchandising.templates.remove')" @click="form.tasks.splice(index, 1)" />
                        </div>
                        <TranslatedFields v-model="task.name" :label="t('merchandising.tna.milestone')" :errors="errors" :error-prefix="`tasks.${index}.name`" required :maxlength="80" />
                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                            <AppField v-slot="{ id }" :label="t('merchandising.templates.counts_from')">
                                <select :id="id" v-model="task.anchor" class="field-input">
                                    <option value="ship_on">{{ t('merchandising.templates.ship_date') }}</option>
                                    <option value="order_on">{{ t('merchandising.templates.order_date') }}</option>
                                </select>
                            </AppField>
                            <AppField v-if="task.anchor === 'ship_on'" v-slot="{ id }" :label="t('merchandising.templates.direction')">
                                <select :id="id" v-model="task.before" class="field-input">
                                    <option :value="true">{{ t('merchandising.templates.before') }}</option>
                                    <option :value="false">{{ t('merchandising.templates.after') }}</option>
                                </select>
                            </AppField>
                            <AppField v-slot="{ id }" :label="t('merchandising.templates.days')" :error="errors[`tasks.${index}.offset_days`]?.[0]">
                                <CountInput :id="id" v-model="task.days" :min="0" :max="365" class="field-input tabular" />
                            </AppField>
                            <AppField v-slot="{ id }" :label="t('merchandising.tna.department')" optional>
                                <input :id="id" v-model="task.department" class="field-input" maxlength="60" />
                            </AppField>
                        </div>
                        <AppSwitch v-model="task.is_critical" show-label :label="t('merchandising.templates.critical')" />
                    </div>
                    <AppButton variant="ghost" :icon="Plus" class="justify-self-start" @click="addTask">{{ t('merchandising.templates.add_milestone') }}</AppButton>
                </fieldset>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="editing = null">{{ t('merchandising.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="merchandising-template" :loading="busy === 'save'">{{ t('merchandising.common.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
