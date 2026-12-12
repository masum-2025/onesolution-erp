<script setup>
import { computed, ref, watch } from 'vue';
import { ListChecks } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { newOpId } from '@/lib/billing';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/**
 * Tasks from a template into a running project (PJ-4): pick a task or
 * project template, tick the steps wanted (all at first), choose the
 * milestone they go in. Their checklists come with them; their due days
 * count from today once the project has started (from its start before).
 */
const props = defineProps({
    open: Boolean,
    projectId: { type: String, required: true },
    templates: { type: Array, default: () => [] },
    milestones: { type: Array, default: () => [] },
    milestoneId: { type: String, default: null },
    started: Boolean,
    calls: { type: Object, required: true },
});
const emit = defineEmits(['close', 'added']);

const templateId = ref('');
const template = ref(null);
const chosen = ref([]);
const milestone = ref('');
const loading = ref(false);
const saving = ref(false);
let opId = null;

watch(() => props.open, (open) => {
    if (!open) return;
    templateId.value = '';
    template.value = null;
    chosen.value = [];
    milestone.value = props.milestoneId ?? '';
    opId = newOpId().slice(0, 40);
});
watch(templateId, async (id) => {
    template.value = null;
    chosen.value = [];
    if (!id) return;
    loading.value = true;
    try {
        const { data } = await props.calls.template(id);
        if (templateId.value !== id) return;
        template.value = data;
        chosen.value = data.steps.map((_, index) => index + 1);
    } catch (error) {
        toast.error(error.message);
    } finally {
        loading.value = false;
    }
});
const allChosen = computed(() => !!template.value && chosen.value.length === template.value.steps.length);
function toggleAll() {
    chosen.value = allChosen.value ? [] : template.value.steps.map((_, index) => index + 1);
}

async function add() {
    saving.value = true;
    try {
        const { data } = await props.calls.tasksFromTemplate(props.projectId, {
            template_id: templateId.value,
            steps: allChosen.value ? null : chosen.value,
            milestone_id: milestone.value || null,
            op_id: opId,
        });
        toast.success(t('projects.from_template.added', { count: formatNumber(data.length) }));
        emit('added', data);
    } catch (error) {
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :title="t('projects.from_template.title')" :description="t(started ? 'projects.from_template.text_started' : 'projects.from_template.text_planned')" @close="emit('close')">
        <form id="from-template" class="grid gap-4" novalidate @submit.prevent="add">
            <AppField v-slot="{ id }" :label="t('projects.fields.template')">
                <select :id="id" v-model="templateId" class="field-input">
                    <option value="" disabled>{{ templates.length ? t('projects.from_template.choose') : t('projects.from_template.none') }}</option>
                    <optgroup v-for="kind in ['tasks', 'project'].filter((name) => templates.some((item) => (item.kind ?? 'tasks') === name))" :key="kind" :label="t(`projects.templates.kinds.${kind}`)">
                        <option v-for="item in templates.filter((one) => (one.kind ?? 'tasks') === kind)" :key="item.id" :value="item.id">{{ item.name }}</option>
                    </optgroup>
                </select>
            </AppField>

            <p v-if="loading" class="text-[13px] text-muted">{{ t('projects.from_template.loading') }}</p>
            <fieldset v-else-if="template">
                <legend class="mb-2 flex w-full items-center justify-between text-[13px] font-medium text-fg-2">
                    {{ t('projects.from_template.steps', { chosen: formatNumber(chosen.length), total: formatNumber(template.steps.length) }) }}
                    <button type="button" class="text-[12.5px] font-normal text-brand underline" @click="toggleAll">{{ allChosen ? t('projects.from_template.none_chosen') : t('projects.from_template.all') }}</button>
                </legend>
                <ul class="max-h-72 space-y-1 overflow-y-auto rounded-xl border border-line p-2">
                    <li v-for="(step, index) in template.steps" :key="index">
                        <label class="flex items-start gap-2.5 rounded-lg px-2 py-1.5 text-[13.5px] hover:bg-subtle">
                            <input v-model="chosen" type="checkbox" :value="index + 1" class="mt-0.5" />
                            <span class="min-w-0 flex-1">
                                <span class="block" dir="auto">{{ step.title }}</span>
                                <span class="flex flex-wrap gap-x-3 text-[12px] text-muted">
                                    <span>{{ t('projects.from_template.after', { days: formatNumber(step.due_after_days) }) }}</span>
                                    <span v-if="step.checklist?.length" class="inline-flex items-center gap-1"><ListChecks class="size-3.5" aria-hidden="true" />{{ formatNumber(step.checklist.length) }}</span>
                                </span>
                            </span>
                        </label>
                    </li>
                </ul>
            </fieldset>

            <AppField v-if="template && milestones.length" v-slot="{ id }" :label="t('projects.milestones.one')" optional>
                <select :id="id" v-model="milestone" class="field-input">
                    <option value="">{{ t('projects.milestones.no_milestone') }}</option>
                    <option v-for="item in milestones" :key="item.id" :value="item.id">{{ item.title }}</option>
                </select>
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('projects.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="from-template" :loading="saving" :disabled="!template || !chosen.length">
                {{ t('projects.from_template.add', { count: formatNumber(chosen.length) }) }}
            </AppButton>
        </template>
    </AppDialog>
</template>
