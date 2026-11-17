<script setup>
import { computed, ref } from 'vue';
import { ListPlus, Plus, Tags } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { useAssetsSetup } from '../setup';
import { nameOf } from '../lib';
import CategoryDialog from '../components/CategoryDialog.vue';

/**
 * The company's kinds of asset (a settings page): each with how it loses
 * value and the account its cost goes to. "Add the usual ones" adds the
 * kinds the rule lists that are missing.
 */
const api = assetsApi(currentOrganization().id);
const setup = useAssetsSetup();
const view = useResource(() => api.categories());
const rows = computed(() => view.data.value?.data ?? []);
const canManage = computed(() => view.data.value?.meta?.can_manage === true);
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
        toast.success(added ? t('fixed_assets.categories.usual_added', { n: formatNumber(added) }) : t('fixed_assets.categories.usual_none'));
        view.reload();
        setup.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        adding.value = false;
    }
}
const terms = (item) => (item.method === 'straight_line' ? t('fixed_assets.assets.terms_line', { months: item.life_months }) : t('fixed_assets.assets.terms_falling', { percent: item.rate_bp / 100 }));
</script>

<template>
    <PageFrame guide="fixed_assets.guide.categories" :guide-settings="{ name: 'module-settings', params: { module: 'fixed_assets' } }" :title="t('fixed_assets.categories.title')" :description="t('fixed_assets.categories.text')" width="lg" :resource="view" :empty="{ when: !rows.length, icon: Tags, title: t('fixed_assets.categories.empty_title'), text: t('fixed_assets.categories.empty_text') }">
        <template v-if="canManage" #actions>
            <AppButton :icon="ListPlus" :loading="adding" @click="addUsual">{{ t('fixed_assets.categories.add_usual') }}</AppButton>
            <AppButton variant="primary" :icon="Plus" @click="editing = null">{{ t('fixed_assets.categories.new') }}</AppButton>
        </template>
        <ul class="card divide-y divide-line">
            <li v-for="item in rows" :key="item.id" class="flex flex-wrap items-center justify-between gap-2 p-3">
                <div>
                    <p class="font-medium text-fg">{{ nameOf(item.name) }} <span class="text-[12px] text-muted tabular">{{ item.code }}</span></p>
                    <p class="text-[13px] text-fg-2">{{ terms(item) }} · {{ t(`fixed_assets.cost_key.${item.cost_key.split('.')[1]}`) }}</p>
                </div>
                <div class="flex items-center gap-2">
                    <AppBadge v-if="!item.is_active" tone="neutral">{{ t('fixed_assets.categories.off') }}</AppBadge>
                    <AppButton v-if="canManage" size="sm" @click="editing = item">{{ t('fixed_assets.actions.edit') }}</AppButton>
                </div>
            </li>
        </ul>
        <!-- In "top": shown even while the list is empty. -->
        <template #top>
            <CategoryDialog :open="editing !== undefined" :category="editing ?? null" @close="editing = undefined" @saved="changed" @conflict="changed" />
        </template>
    </PageFrame>
</template>
