<script setup>
import { computed, reactive, ref } from 'vue';
import { Pencil, Plus, TimerOff } from 'lucide-vue-next';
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
 * Why a line stands still: a short code, a name in each language and a
 * category for reports. A reason no longer used is switched off (past
 * stops keep it). Set up with factory_erp.manage; others only read.
 */
const CATEGORIES = ['machine', 'material', 'power', 'quality', 'planning', 'other'];
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const list = useResource(() => api.downtimeReasons());
const reasons = computed(() => list.data.value?.data ?? []);
const canManage = computed(() => setup.can('manage'));

const editing = ref(null);
const form = reactive({ code: '', name: {}, category: 'machine', is_active: true });
const errors = ref({});
const busy = ref(false);
function open(reason) {
    editing.value = reason ?? {};
    Object.assign(form, { code: reason?.code ?? '', name: { ...(reason?.names ?? {}) }, category: reason?.category ?? 'machine', is_active: reason?.is_active ?? true });
    errors.value = {};
}
const ready = computed(() => form.code.trim() && (form.name.en ?? '').trim().length >= 2);
async function save() {
    busy.value = true;
    errors.value = {};
    const name = Object.fromEntries(Object.entries(form.name).map(([locale, text]) => [locale, (text ?? '').trim() || null]));
    try {
        if (editing.value?.id) {
            await api.updateDowntimeReason(editing.value.id, { code: form.code.trim(), name, category: form.category, is_active: form.is_active, base_version: editing.value.version });
        } else {
            await api.createDowntimeReason({ code: form.code.trim(), name, category: form.category });
        }
        toast.success(t('factory_erp.reasons.saved'));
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
    <PageFrame guide="factory_erp.guide.downtime" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.reasons.title')" :description="t('factory_erp.reasons.text')" width="md">
        <template v-if="canManage" #actions>
            <AppButton variant="primary" :icon="Plus" @click="open(null)">{{ t('factory_erp.reasons.new') }}</AppButton>
        </template>
        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <section v-else-if="!reasons.length" class="card"><EmptyState :icon="TimerOff" :title="t('factory_erp.reasons.empty_title')" :text="t('factory_erp.reasons.empty_text')" /></section>
        <ul v-else class="card divide-y divide-line">
            <li v-for="reason in reasons" :key="reason.id" class="flex flex-wrap items-center gap-3 px-5 py-3">
                <span class="grid h-9 min-w-16 place-items-center rounded-xl bg-subtle px-2 font-mono text-[12px] font-bold text-fg" dir="ltr">{{ reason.code }}</span>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-[14px] font-medium text-fg">{{ reason.name }}</p>
                    <p class="text-[12px] text-muted">{{ t(`factory_erp.reasons.categories.${reason.category}`) }}</p>
                </div>
                <AppBadge :tone="reason.is_active ? 'ok' : 'neutral'" dot>{{ reason.is_active ? t('factory_erp.active') : t('factory_erp.off') }}</AppBadge>
                <AppButton v-if="canManage" size="sm" variant="ghost" :icon="Pencil" :aria-label="t('factory_erp.reasons.edit_of', { code: reason.code })" @click="open(reason)" />
            </li>
        </ul>

        <AppDialog :open="editing !== null" :icon="TimerOff" :title="editing?.id ? t('factory_erp.reasons.edit') : t('factory_erp.reasons.new')" :description="t('factory_erp.reasons.dialog_text')" @close="editing = null">
            <form class="grid gap-4" @submit.prevent="ready && save()">
                <AppField v-slot="{ id }" :label="t('factory_erp.reasons.code')" :error="errors.code?.[0] ?? null">
                    <input :id="id" v-model="form.code" class="field-input font-mono uppercase sm:w-48" dir="ltr" maxlength="30" placeholder="POWER" />
                </AppField>
                <TranslatedFields v-model="form.name" :label="t('factory_erp.reasons.name')" :errors="errors" required :maxlength="80" />
                <AppField v-slot="{ id }" :label="t('factory_erp.reasons.category')" :error="errors.category?.[0] ?? null">
                    <select :id="id" v-model="form.category" class="field-input sm:w-64">
                        <option v-for="category in CATEGORIES" :key="category" :value="category">{{ t(`factory_erp.reasons.categories.${category}`) }}</option>
                    </select>
                </AppField>
                <div v-if="editing?.id">
                    <AppSwitch v-model="form.is_active" :label="t('factory_erp.lines.in_use')" show-label />
                    <p class="mt-1 text-[12px] text-muted">{{ t('factory_erp.reasons.in_use_hint') }}</p>
                </div>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="editing = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
