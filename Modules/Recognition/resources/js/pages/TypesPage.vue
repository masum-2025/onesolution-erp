<script setup>
import { computed, ref } from 'vue';
import { Award, ListPlus, Plus } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { recognitionApi } from '../api';
import { useRecognitionSetup } from '../setup';
import { nameOf } from '../lib';
import TypeDialog from '../components/TypeDialog.vue';

/**
 * The company's kinds of award (a settings page). "Add the usual ones"
 * adds best student, full attendance, teacher of the month and the rest
 * that are missing. A kind no longer used is switched off, never deleted.
 */
const api = recognitionApi(currentOrganization().id);
const setup = useRecognitionSetup();
const view = useResource(() => api.types());
const rows = computed(() => view.data.value?.data ?? []);
const editing = ref(undefined);
const adding = ref(false);

function changed() {
    editing.value = undefined;
    view.reload();
    setup.reload();
}
async function addUsual() {
    adding.value = true;
    try {
        const added = (await api.addDefaults()).meta.added;
        toast.success(added ? t('recognition.types.usual_added', { n: formatNumber(added) }) : t('recognition.types.usual_none'));
        view.reload();
        setup.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        adding.value = false;
    }
}
</script>

<template>
    <PageFrame guide="recognition.guide.types" :guide-settings="{ name: 'module-settings', params: { module: 'recognition' } }" :title="t('recognition.types.title')" :description="t('recognition.types.text')" width="lg" :resource="view" :empty="{ when: !rows.length, icon: Award, title: t('recognition.types.empty_title'), text: t('recognition.types.empty_text') }">
        <template v-if="setup.can('manage')" #actions>
            <AppButton :icon="ListPlus" :loading="adding" @click="addUsual">{{ t('recognition.types.add_usual') }}</AppButton>
            <AppButton variant="primary" :icon="Plus" @click="editing = null">{{ t('recognition.types.new') }}</AppButton>
        </template>
        <ul class="card divide-y divide-line">
            <li v-for="item in rows" :key="item.id" class="flex flex-wrap items-center justify-between gap-2 p-3">
                <div>
                    <p class="font-medium text-fg">{{ nameOf(item.name) }} <span class="text-[12px] text-muted tabular" dir="ltr">{{ item.code }}</span></p>
                    <p v-if="nameOf(item.description)" class="text-[13px] text-fg-2">{{ nameOf(item.description) }}</p>
                </div>
                <div class="flex items-center gap-2">
                    <AppBadge v-if="!item.is_active" tone="neutral">{{ t('recognition.types.off') }}</AppBadge>
                    <AppButton v-if="setup.can('manage')" size="sm" @click="editing = item">{{ t('recognition.actions.edit') }}</AppButton>
                </div>
            </li>
        </ul>
        <!-- In "top": shown even while the list is empty. -->
        <template #top>
            <TypeDialog :open="editing !== undefined" :type="editing ?? null" @close="editing = undefined" @saved="changed" @conflict="changed" />
        </template>
    </PageFrame>
</template>
