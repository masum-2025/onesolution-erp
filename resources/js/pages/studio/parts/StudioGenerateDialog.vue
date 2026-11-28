<script setup>
import { computed, ref, watch } from 'vue';
import { AlertTriangle, CheckCircle2, Copy, Hammer } from 'lucide-vue-next';
import { AppButton, AppDialog, ErrorState, SkeletonRows, toast } from '@/ui';
import { api } from '@/lib/http';
import { t } from '@/lib/i18n';

/**
 * "Make code" (VB-3c): first the files code generation would write, add or
 * remove (nothing written yet), then on confirm the code itself, every file
 * or none, on a developer's computer only. The server asks for a recent
 * second sign-in step; the app asks for it on its own.
 */
const props = defineProps({ open: Boolean, id: { type: String, required: true }, blueprintKey: { type: String, required: true } });
const emit = defineEmits(['close', 'generated']);

const plan = ref(null);
const loading = ref(false);
const error = ref(null);
const busy = ref(false);
const result = ref(null);
const problems = ref([]);
const agreed = ref(false);

async function load() {
    loading.value = true;
    error.value = null;
    try {
        plan.value = (await api(`/api/partner/studio/blueprints/${props.id}/plan`)).data;
    } catch (caught) {
        error.value = caught;
    } finally {
        loading.value = false;
    }
}

watch(() => props.open, (open) => {
    if (!open) return;
    result.value = null;
    plan.value = null;
    problems.value = [];
    agreed.value = false;
    load();
}, { immediate: true });

const blocked = computed(() => plan.value?.problems?.length || plan.value?.clashes?.length);
const canRun = computed(() => plan.value && plan.value.can_generate && !blocked.value && agreed.value && !busy.value);
const groups = computed(() => {
    const p = plan.value ?? {};
    return [
        { key: 'generated', files: p.generated ?? [] },
        { key: 'owned', files: p.owned ?? [] },
        { key: 'removed', files: p.removed ?? [] },
        { key: 'clashes', files: p.clashes ?? [], bad: true },
    ].filter((group) => group.files.length);
});
const command = computed(() => `php artisan make:erp-module ${props.blueprintKey}.blueprint.json${plan.value?.mode === 'update' ? ' --update' : ''}`);

async function run() {
    busy.value = true;
    problems.value = [];
    try {
        const response = await api(`/api/partner/studio/blueprints/${props.id}/generate`, { method: 'POST' });
        result.value = response.data;
        toast.success(response.message);
        emit('generated');
    } catch (caught) {
        problems.value = caught.data?.problems ?? [];
        toast.error(caught.message);
    } finally {
        busy.value = false;
    }
}

async function copyNext() {
    try {
        await navigator.clipboard.writeText(result.value.next.join('\n'));
        toast.success(t('studio.generate.copied'));
    } catch {
        toast.error(t('studio.generate.copy_failed'));
    }
}
</script>

<template>
    <AppDialog :open="open" :title="t('studio.generate.title')" :description="t('studio.generate.text')" :icon="Hammer" size="lg" @close="emit('close')">
        <SkeletonRows v-if="loading" :rows="4" />
        <ErrorState v-else-if="error" :error="error" compact @retry="load" />

        <!-- Done: what was written and what to run next. -->
        <div v-else-if="result" class="grid gap-3 text-[13px]" role="status">
            <p class="flex items-center gap-2 font-medium"><CheckCircle2 class="size-4 text-ok" aria-hidden="true" />{{ t('studio.generate.done', { count: result.written.length + result.added.length }) }}</p>
            <ul v-if="result.warnings.length" class="grid gap-1 text-warn">
                <li v-for="warning in result.warnings" :key="warning" dir="ltr">{{ warning }}</li>
            </ul>
            <div class="grid gap-1.5">
                <h3 class="font-medium">{{ t('studio.generate.next') }}</h3>
                <pre dir="ltr" class="overflow-x-auto rounded-lg bg-subtle p-3 text-[12px]">{{ result.next.join('\n') }}</pre>
                <AppButton size="sm" variant="ghost" :icon="Copy" class="justify-self-start" @click="copyNext">{{ t('studio.generate.copy') }}</AppButton>
            </div>
        </div>

        <div v-else-if="plan" class="grid gap-4 text-[13px]">
            <!-- On a server: no code is made here. -->
            <div v-if="!plan.can_generate" class="rounded-xl border border-warn/40 bg-warn-soft p-3">
                <p class="font-medium">{{ t('studio.generate.off_title') }}</p>
                <p class="mt-1">{{ t('studio.generate.off_text') }}</p>
                <pre dir="ltr" class="mt-2 overflow-x-auto rounded-lg bg-surface p-2 text-[12px]">{{ command }}</pre>
            </div>

            <div v-if="plan.problems?.length" class="rounded-xl border border-bad/40 p-3">
                <p class="flex items-center gap-2 font-medium"><AlertTriangle class="size-4 text-bad" aria-hidden="true" />{{ t('studio.generate.has_problems', { count: plan.problems.length }) }}</p>
                <ul class="mt-2 grid gap-1" dir="ltr">
                    <li v-for="(problem, index) in plan.problems" :key="index"><code v-if="problem.path" class="me-1 text-[11.5px]">{{ problem.path }}</code>{{ problem.message }}</li>
                </ul>
            </div>

            <template v-else>
                <p>{{ t(`studio.generate.mode.${plan.mode}`) }}</p>
                <details v-for="group in groups" :key="group.key" class="rounded-xl border p-3" :class="group.bad ? 'border-bad/40' : 'border-line'" :open="group.bad || group.files.length <= 8">
                    <summary class="cursor-pointer font-medium" :class="group.bad ? 'text-bad' : ''">{{ t(`studio.generate.files.${group.key}`, { count: group.files.length }) }}</summary>
                    <ul class="mt-2 grid max-h-48 gap-0.5 overflow-y-auto text-[12px]" dir="ltr">
                        <li v-for="file in group.files" :key="file"><code>{{ file }}</code></li>
                    </ul>
                </details>
                <p v-if="plan.clashes?.length" class="text-bad">{{ t('studio.generate.clashes_text') }}</p>
                <p v-if="plan.migration" class="text-[12.5px]">{{ t('studio.generate.migration') }} <code dir="ltr">{{ plan.migration }}</code></p>
                <ul v-if="plan.warnings?.length" class="grid gap-1 text-warn" dir="ltr">
                    <li v-for="warning in plan.warnings" :key="warning">{{ warning }}</li>
                </ul>
                <label v-if="plan.can_generate && !blocked" class="flex items-start gap-2">
                    <input v-model="agreed" type="checkbox" class="mt-0.5" />
                    <span>{{ t('studio.generate.agree') }}</span>
                </label>
            </template>

            <div v-if="problems.length" class="rounded-xl border border-bad/40 p-3" role="alert">
                <p class="font-medium text-bad">{{ t('studio.generate.refused') }}</p>
                <ul class="mt-2 grid gap-1" dir="ltr">
                    <li v-for="(problem, index) in problems" :key="index"><code v-if="problem.path" class="me-1 text-[11.5px]">{{ problem.path }}</code>{{ problem.message }}</li>
                </ul>
            </div>
        </div>

        <template #footer>
            <AppButton @click="emit('close')">{{ result ? t('studio.generate.close') : t('studio.cancel') }}</AppButton>
            <AppButton v-if="!result" variant="primary" :icon="Hammer" :loading="busy" :disabled="!canRun" @click="run">{{ t('studio.generate.go') }}</AppButton>
        </template>
    </AppDialog>
</template>
