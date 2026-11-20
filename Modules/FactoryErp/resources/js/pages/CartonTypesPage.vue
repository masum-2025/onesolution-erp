<script setup>
import { computed, reactive, ref } from 'vue';
import { Box, Pencil, Plus } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSwitch from '@/components/AppSwitch.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { cubicMetres, kilograms } from '../lib';

/**
 * The company's boxes for packing: a code, a name, the outer size in mm,
 * the empty box's weight and at most how many pieces fit. A box no longer
 * used is switched off (old packing lists keep it). Set up with
 * factory_erp.manage; others only read.
 */
const api = factoryApi(currentOrganization().id);
const list = useResource(() => api.cartonTypes());
const types = computed(() => list.data.value?.data ?? []);
const canManage = computed(() => list.data.value?.meta?.can_manage === true);

const editing = ref(null);
const form = reactive({ code: '', name: '', length_mm: '', width_mm: '', height_mm: '', tare_grams: '', max_pieces: '', is_active: true });
const errors = ref({});
const busy = ref(false);
function open(type) {
    editing.value = type ?? {};
    Object.assign(form, {
        code: type?.code ?? '', name: type?.name ?? '', length_mm: type?.length_mm ?? '', width_mm: type?.width_mm ?? '', height_mm: type?.height_mm ?? '',
        tare_grams: type?.tare_grams ?? '', max_pieces: type?.max_pieces ?? '', is_active: type?.is_active ?? true,
    });
    errors.value = {};
}
const whole = (value) => Number.parseInt(value, 10);
const ready = computed(() => form.code.trim() && form.name.trim().length >= 2 && whole(form.length_mm) > 0 && whole(form.width_mm) > 0 && whole(form.height_mm) > 0);
async function save() {
    busy.value = true;
    errors.value = {};
    const body = {
        code: form.code.trim(), name: form.name.trim(), length_mm: whole(form.length_mm), width_mm: whole(form.width_mm), height_mm: whole(form.height_mm),
        tare_grams: whole(form.tare_grams) > 0 ? whole(form.tare_grams) : 0, max_pieces: whole(form.max_pieces) > 0 ? whole(form.max_pieces) : null,
    };
    try {
        if (editing.value?.id) {
            await api.updateCartonType(editing.value.id, { ...body, is_active: form.is_active, base_version: editing.value.version });
        } else {
            await api.createCartonType(body);
        }
        toast.success(t('factory_erp.cartons.saved'));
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
    <PageFrame guide="factory_erp.guide.packing" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.cartons.title')" :description="t('factory_erp.cartons.text')" width="md">
        <template v-if="canManage" #actions>
            <AppButton variant="primary" :icon="Plus" @click="open(null)">{{ t('factory_erp.cartons.new') }}</AppButton>
        </template>
        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="4" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <section v-else-if="!types.length" class="card"><EmptyState :icon="Box" :title="t('factory_erp.cartons.empty_title')" :text="t('factory_erp.cartons.empty_text')" /></section>
        <ul v-else class="card divide-y divide-line">
            <li v-for="type in types" :key="type.id" class="flex flex-wrap items-center gap-3 px-5 py-3">
                <span class="grid h-9 min-w-16 place-items-center rounded-xl bg-subtle px-2 font-mono text-[12px] font-bold text-fg" dir="ltr">{{ type.code }}</span>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-[14px] font-medium text-fg">{{ type.name }}</p>
                    <p class="text-[12px] text-muted">
                        {{ t('factory_erp.cartons.line', { size: `${type.length_mm}×${type.width_mm}×${type.height_mm}`, cbm: formatNumber(cubicMetres(type.volume_cm3)), kg: formatNumber(kilograms(type.tare_grams)) }) }}
                        <template v-if="type.max_pieces"> · {{ t('factory_erp.cartons.max', { pieces: formatNumber(type.max_pieces) }) }}</template>
                    </p>
                </div>
                <AppBadge :tone="type.is_active ? 'ok' : 'neutral'" dot>{{ type.is_active ? t('factory_erp.active') : t('factory_erp.off') }}</AppBadge>
                <AppButton v-if="canManage" size="sm" variant="ghost" :icon="Pencil" :aria-label="t('factory_erp.cartons.edit_of', { code: type.code })" @click="open(type)" />
            </li>
        </ul>

        <AppDialog :open="editing !== null" :icon="Box" :title="editing?.id ? t('factory_erp.cartons.edit') : t('factory_erp.cartons.new')" :description="t('factory_erp.cartons.dialog_text')" @close="editing = null">
            <form class="grid gap-4" @submit.prevent="ready && save()">
                <div class="grid gap-4 sm:grid-cols-[10rem_1fr]">
                    <AppField v-slot="{ id }" :label="t('factory_erp.cartons.code')" :error="errors.code?.[0] ?? null">
                        <input :id="id" v-model="form.code" class="field-input font-mono uppercase" dir="ltr" maxlength="20" placeholder="CTN-A" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.cartons.name')" :error="errors.name?.[0] ?? null">
                        <input :id="id" v-model="form.name" class="field-input" maxlength="80" />
                    </AppField>
                </div>
                <div class="grid grid-cols-3 gap-3">
                    <AppField v-slot="{ id }" :label="t('factory_erp.cartons.length')" :error="errors.length_mm?.[0] ?? null"><input :id="id" v-model="form.length_mm" class="field-input" type="number" inputmode="numeric" min="1" /></AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.cartons.width')" :error="errors.width_mm?.[0] ?? null"><input :id="id" v-model="form.width_mm" class="field-input" type="number" inputmode="numeric" min="1" /></AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.cartons.height')" :error="errors.height_mm?.[0] ?? null"><input :id="id" v-model="form.height_mm" class="field-input" type="number" inputmode="numeric" min="1" /></AppField>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('factory_erp.cartons.tare')" :hint="t('factory_erp.cartons.tare_hint')" :error="errors.tare_grams?.[0] ?? null">
                        <input :id="id" v-model="form.tare_grams" class="field-input" type="number" inputmode="numeric" min="0" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.cartons.max_pieces')" :hint="t('factory_erp.cartons.max_hint')" :error="errors.max_pieces?.[0] ?? null">
                        <input :id="id" v-model="form.max_pieces" class="field-input" type="number" inputmode="numeric" min="1" />
                    </AppField>
                </div>
                <div v-if="editing?.id">
                    <AppSwitch v-model="form.is_active" :label="t('factory_erp.lines.in_use')" show-label />
                    <p class="mt-1 text-[12px] text-muted">{{ t('factory_erp.cartons.in_use_hint') }}</p>
                </div>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="editing = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="save">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
