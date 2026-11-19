<script setup>
import { computed, ref } from 'vue';
import { Layers, TriangleAlert } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';

/**
 * The work-in-progress board: every order in production with the pieces
 * waiting at each of its stages (came in from the stage before, not done
 * yet), and bundles lying at a stage longer than the rule allows. The
 * fullest stage of an order is marked, so a bottleneck shows at a glance.
 */
const api = factoryApi(currentOrganization().id);
const board = useResource(() => api.wip());
const orders = computed(() => board.data.value?.data ?? []);
const onlyIdle = ref(false);
const shown = computed(() => (onlyIdle.value ? orders.value.filter((order) => order.stages.some((stage) => stage.idle_bundles > 0)) : orders.value));
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });
const totalWip = (order) => order.stages.reduce((sum, stage) => sum + stage.wip, 0);
const idleOf = (order) => order.stages.reduce((sum, stage) => sum + stage.idle_bundles, 0);
const busiest = (order) => Math.max(0, ...order.stages.map((stage) => stage.wip));

const exported = computed(() => ({
    module: 'factory_erp',
    page: 'factory_erp.wip',
    columns: [
        { key: 'number', label: t('factory_erp.export.number') },
        { key: 'style_code', label: t('factory_erp.wip.style') },
        { key: 'ship_on', label: t('factory_erp.wip.ship_on'), type: 'date' },
        { key: 'wip', label: t('factory_erp.wip.total'), type: 'number', value: totalWip },
        { key: 'idle', label: t('factory_erp.wip.idle_bundles'), type: 'number', value: idleOf },
        { key: 'stages', label: t('factory_erp.wip.stages'), value: (order) => order.stages.map((stage) => `${stage.name} ${stage.wip}`).join(' · ') },
    ],
    rows: shown.value,
}));
</script>

<template>
    <PageFrame guide="factory_erp.guide.wip" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.wip.title')" :description="t('factory_erp.wip.text')" width="full" :export="exported">
        <template #actions>
            <label class="flex items-center gap-2 text-[13px] text-fg">
                <input v-model="onlyIdle" type="checkbox" class="h-4 w-4 accent-[var(--brand)]" />
                {{ t('factory_erp.wip.only_idle') }}
            </label>
        </template>

        <SkeletonRows v-if="board.loading.value && !board.data.value" :rows="5" />
        <ErrorState v-else-if="board.error.value" :error="board.error.value" @retry="board.reload()" />
        <section v-else-if="!shown.length" class="card">
            <EmptyState :icon="Layers" :title="onlyIdle ? t('factory_erp.wip.no_idle') : t('factory_erp.wip.empty_title')" :text="onlyIdle ? '' : t('factory_erp.wip.empty_text')" />
        </section>
        <div v-else class="grid gap-3">
            <article v-for="order in shown" :key="order.id" class="card p-4">
                <header class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <RouterLink class="text-[15px] font-semibold text-brand hover:underline" :to="{ name: 'fac-order', params: { id: order.id }, query: { tab: 'stages' } }">{{ order.number }}</RouterLink>
                    <span class="min-w-0 flex-1 truncate text-[13px] text-muted">{{ order.style_code }} · {{ order.style_name }}</span>
                    <span class="text-[12.5px] text-muted">{{ t('factory_erp.wip.ships', { date: day(order.ship_on) }) }}</span>
                    <AppBadge v-if="idleOf(order)" tone="warn" dot>{{ t('factory_erp.wip.idle_n', { n: formatNumber(idleOf(order)) }) }}</AppBadge>
                </header>
                <p v-if="!order.stages.length" class="mt-2 text-[13px] text-muted">{{ t('factory_erp.wip.no_stages') }}</p>
                <ol v-else class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
                    <li
                        v-for="stage in order.stages"
                        :key="stage.id"
                        class="rounded-xl border p-3"
                        :class="stage.wip > 0 && stage.wip === busiest(order) ? 'border-warn bg-warn-soft' : 'border-line bg-subtle'"
                    >
                        <p class="truncate text-[12px] font-medium text-muted">{{ stage.name }}</p>
                        <p class="tabular text-[18px] font-bold text-fg">{{ formatNumber(stage.wip) }}</p>
                        <p class="tabular text-[11.5px] text-muted">{{ t('factory_erp.wip.done_of', { done: formatNumber(stage.good), in: formatNumber(stage.in) }) }}</p>
                        <p v-if="stage.idle_bundles" class="mt-1 flex items-center gap-1 text-[11.5px] font-medium text-warn">
                            <TriangleAlert class="h-3.5 w-3.5" aria-hidden="true" />{{ t('factory_erp.wip.idle_n', { n: formatNumber(stage.idle_bundles) }) }}
                        </p>
                    </li>
                </ol>
            </article>
        </div>
    </PageFrame>
</template>
