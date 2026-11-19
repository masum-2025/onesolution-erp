<script setup>
import { computed, reactive, ref } from 'vue';
import { Pencil, Plus, ShieldAlert } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSwitch from '@/components/AppSwitch.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import TranslatedFields from '@/components/TranslatedFields.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';

/**
 * The company's kinds of defect QC counts: a short code and a name in each
 * language. A kind no longer used is switched off (past counts keep it).
 * Set up with factory_erp.manage; others only read.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const list = useResource(() => api.defectTypes());
const types = computed(() => list.data.value?.data ?? []);
const canManage = computed(() => setup.can('manage'));

const editing = ref(null);
const form = reactive({ code: '', name: {}, applies_to: 'all', severity: 'major', is_active: true });
const severityTone = { critical: 'bad', major: 'warn', minor: 'neutral' };
const errors = ref({});
const busy = ref(false);
function open(type) {
    editing.value = type ?? {};
    Object.assign(form, { code: type?.code ?? '', name: { ...(type?.names ?? {}) }, applies_to: type?.applies_to ?? 'all', severity: type?.severity ?? 'major', is_active: type?.is_active ?? true });
    errors.value = {};
}
const ready = computed(() => form.code.trim() && (form.name.en ?? '').trim().length >= 2);
async function save() {
    busy.value = true;
    errors.value = {};
    const name = Object.fromEntries(Object.entries(form.name).map(([locale, text]) => [locale, (text ?? '').trim() || null]));
    try {
        if (editing.value?.id) await api.updateDefectType(editing.value.id, { code: form.code.trim(), name, applies_to: form.applies_to, severity: form.severity, is_active: form.is_active, base_version: editing.value.version });
        else await api.createDefectType({ code: form.code.trim(), name, applies_to: form.applies_to, severity: form.severity });
        toast.success(t('factory_erp.defects.saved'));
        editing.value = null;
        list.reload();
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('factory_erp.conflict'));
            editing.value = null;
            list.reload();
            return;
        }
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <PageFrame guide="factory_erp.guide.defects" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.defects.title')" :description="t('factory_erp.defects.text')" width="md">
        <template v-if="canManage" #actions>
            <AppButton variant="primary" :icon="Plus" @click="open(null)">{{ t('factory_erp.defects.new') }}</AppButton>
        </template>
        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <section v-else-if="!types.length" class="card"><EmptyState :icon="ShieldAlert" :title="t('factory_erp.defects.empty_title')" /></section>
        <ul v-else class="card divide-y divide-line">
            <li v-for="type in types" :key="type.id" class="flex items-center gap-3 px-5 py-3">
                <span class="grid h-9 min-w-16 place-items-center rounded-xl bg-subtle px-2 font-mono text-[12px] font-bold text-fg" dir="ltr">{{ type.code }}</span>
                <p class="min-w-0 flex-1 truncate text-[14px] font-medium text-fg">{{ type.name }}</p>
                <span class="hidden text-[12px] text-muted sm:inline">{{ t(`factory_erp.defects.applies.${type.applies_to}`) }}</span>
                <AppBadge :tone="severityTone[type.severity] ?? 'neutral'">{{ t(`factory_erp.defects.severity.${type.severity}`) }}</AppBadge>
                <AppBadge :tone="type.is_active ? 'ok' : 'neutral'" dot>{{ type.is_active ? t('factory_erp.active') : t('factory_erp.off') }}</AppBadge>
                <AppButton v-if="canManage" size="sm" variant="ghost" :icon="Pencil" :aria-label="t('factory_erp.defects.edit_of', { code: type.code })" @click="open(type)" />
            </li>
        </ul>

        <AppDialog :open="editing !== null" :icon="ShieldAlert" :title="editing?.id ? t('factory_erp.defects.edit') : t('factory_erp.defects.new')" :description="t('factory_erp.defects.dialog_text')" @close="editing = null">
            <form class="grid gap-4" @submit.prevent="ready && save()">
                <AppField v-slot="{ id }" :label="t('factory_erp.defects.code')" :error="errors.code?.[0] ?? null">
                    <input :id="id" v-model="form.code" class="field-input font-mono uppercase sm:w-48" dir="ltr" maxlength="20" placeholder="SKIP" />
                </AppField>
                <TranslatedFields v-model="form.name" :label="t('factory_erp.defects.name')" :errors="errors" required :maxlength="80" />
                <AppField v-slot="{ id }" :label="t('factory_erp.defects.applies_to')" :hint="t('factory_erp.defects.applies_hint')" :error="errors.applies_to?.[0] ?? null">
                    <select :id="id" v-model="form.applies_to" class="field-input sm:w-64">
                        <option v-for="key in ['all', 'sewing', 'incoming']" :key="key" :value="key">{{ t(`factory_erp.defects.applies.${key}`) }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.defects.severity_label')" :hint="t('factory_erp.defects.severity_hint')" :error="errors.severity?.[0] ?? null">
                    <select :id="id" v-model="form.severity" class="field-input sm:w-64">
                        <option v-for="key in ['critical', 'major', 'minor']" :key="key" :value="key">{{ t(`factory_erp.defects.severity.${key}`) }}</option>
                    </select>
                </AppField>
                <div v-if="editing?.id">
                    <AppSwitch v-model="form.is_active" :label="t('factory_erp.lines.in_use')" show-label />
                    <p class="mt-1 text-[12px] text-muted">{{ t('factory_erp.defects.in_use_hint') }}</p>
                </div>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="editing = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
