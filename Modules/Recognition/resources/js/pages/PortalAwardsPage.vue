<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Award, UserX } from 'lucide-vue-next';
import { AppBadge, AppSwitch, EmptyState, ErrorState, PageFrame, SkeletonRows, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { portalAwardsApi } from '../api';

/**
 * In the client's portal: a student's (or, from a child's record, the
 * child's) or an employee's own awards. They choose whether each may show
 * on the school's website; taking it back takes it off at once. No cash.
 */
const route = useRoute();
const record = computed(() => route.params.record || null);
const view = useResource(() => portalAwardsApi.view(record.value));
watch(record, () => view.reload());
const data = computed(() => view.data.value?.data ?? null);
const busy = ref(null);

async function consent(item, agree) {
    busy.value = item.id;
    try {
        await portalAwardsApi.consent(item.id, { agree, base_version: item.version, ...(record.value ? { record: record.value } : {}) });
        toast.success(t(agree ? 'recognition.portal.agreed' : 'recognition.portal.withdrawn'));
        view.reload();
    } catch (error) {
        toast.error(error.message);
        view.reload();
    } finally {
        busy.value = null;
    }
}
</script>

<template>
    <PageFrame guide="recognition.guide.portal" :title="t('recognition.portal.title')" :description="data?.name ? t('recognition.portal.text', { name: data.name }) : t('recognition.portal.text_own')" width="md">
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="3" />
        <section v-else-if="view.error.value?.status === 404" class="card">
            <EmptyState :icon="UserX" :title="t('recognition.portal.nobody')" :text="view.error.value.message" />
        </section>
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <div v-else-if="data" class="card">
            <EmptyState v-if="!data.awards.length" :icon="Award" :title="t('recognition.portal.none_title')" :text="t('recognition.portal.none_text')" />
            <ul v-else class="divide-y divide-line">
                <li v-for="item in data.awards" :key="item.id" class="p-3">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <p class="font-medium text-fg">{{ item.title }}</p>
                            <p class="text-[12.5px] text-muted">{{ formatDate(item.awarded_on) }}<template v-if="item.award_type"> · {{ item.award_type }}</template><template v-if="item.gift"> · {{ item.gift }}</template></p>
                            <p v-if="item.reason" class="mt-1 text-[13px] text-fg-2">{{ item.reason }}</p>
                        </div>
                        <AppBadge v-if="item.on_website" tone="brand">{{ t('recognition.portal.on_website') }}</AppBadge>
                    </div>
                    <div class="mt-2">
                        <AppSwitch :model-value="item.consent" :busy="busy === item.id" :label="t('recognition.portal.consent')" show-label @update:model-value="(agree) => consent(item, agree)" />
                    </div>
                </li>
            </ul>
        </div>
    </PageFrame>
</template>
