<script setup>
import { computed, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Package, UserX } from 'lucide-vue-next';
import { AppBadge, EmptyState, ErrorState, PageFrame, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { portalAssetsApi } from '../api';
import { conditionTone, nameOf } from '../lib';

/**
 * In the client's portal: what is lent to the student (a laptop, an
 * instrument) and when it should come back. A parent opening it from a
 * child's record sees the child's. No prices.
 */
const route = useRoute();
const record = computed(() => route.params.record || null);
const view = useResource(() => portalAssetsApi.view(record.value));
watch(record, () => view.reload());
const data = computed(() => view.data.value?.data ?? null);
</script>

<template>
    <PageFrame guide="fixed_assets.guide.portal" :title="t('fixed_assets.portal.title')" :description="data?.student ? t('fixed_assets.portal.text', { name: data.student.name }) : ''" width="md">
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="3" />
        <section v-else-if="view.error.value?.status === 404" class="card">
            <EmptyState :icon="UserX" :title="t('fixed_assets.portal.no_student')" :text="view.error.value.message" />
        </section>
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <div v-else-if="data" class="card">
            <EmptyState v-if="!data.assets.length" :icon="Package" :title="t('fixed_assets.portal.none_title')" :text="t('fixed_assets.portal.none_text')" />
            <ul v-else class="divide-y divide-line">
                <li v-for="item in data.assets" :key="item.tag_no" class="flex flex-wrap items-center justify-between gap-2 p-3">
                    <div>
                        <p class="font-medium text-fg">{{ nameOf(item.name) }}</p>
                        <p class="text-[12.5px] text-muted"><span class="tabular" dir="ltr">{{ item.tag_no }}</span><template v-if="item.assigned_on"> · {{ t('fixed_assets.portal.since', { date: formatDate(item.assigned_on) }) }}</template></p>
                    </div>
                    <div class="flex gap-1.5">
                        <AppBadge :tone="conditionTone(item.condition)">{{ t(`fixed_assets.condition.${item.condition}`) }}</AppBadge>
                        <AppBadge v-if="item.due_on" tone="outline">{{ t('fixed_assets.portal.back_by', { date: formatDate(item.due_on) }) }}</AppBadge>
                    </div>
                </li>
            </ul>
        </div>
    </PageFrame>
</template>
