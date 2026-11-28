<script setup>
import { computed, watch } from 'vue';
import { ArrowRight, Network } from 'lucide-vue-next';
import { EmptyState, ErrorState, SkeletonRows } from '@/ui';
import { api } from '@/lib/http';
import { useResource } from '@/lib/useResource';
import { i18n, t } from '@/lib/i18n';
import { labelOf, mapColumns } from '@/lib/studio';

/**
 * The module map (VB-3c): the modules this one needs (and theirs), this
 * module, and the modules that need it, each with the events it sends.
 * Read from the saved blueprint, so unsaved changes ask for a save first.
 */
const props = defineProps({ id: { type: String, required: true }, version: { type: Number, required: true }, dirty: Boolean });
const map = useResource(() => api(`/api/partner/studio/blueprints/${props.id}/map`));
watch(() => props.version, () => map.reload());

const columns = computed(() => mapColumns(map.data.value?.data));
const groups = computed(() => [
    { key: 'needs', title: t('studio.map.needs'), hint: t('studio.map.needs_hint'), nodes: columns.value.needs },
    { key: 'self', title: t('studio.map.this'), hint: '', nodes: columns.value.self ? [columns.value.self] : [] },
    { key: 'used_by', title: t('studio.map.used_by'), hint: t('studio.map.used_by_hint'), nodes: columns.value.usedBy },
]);
const name = (node) => labelOf(node.name, i18n.locale) || node.key;
</script>

<template>
    <section class="grid gap-4">
        <p v-if="dirty" class="card border-warn/40 p-4 text-[13px]" role="status">{{ t('studio.map.save_first') }}</p>
        <SkeletonRows v-if="map.loading.value && !map.data.value" :rows="3" />
        <ErrorState v-else-if="map.error.value" :error="map.error.value" @retry="map.reload()" />
        <EmptyState v-else-if="!columns.self" :icon="Network" :title="t('studio.map.empty')" />
        <div v-else class="grid items-start gap-3 md:grid-cols-[1fr_auto_1fr_auto_1fr]">
            <template v-for="(group, index) in groups" :key="group.key">
                <div v-if="index > 0" class="hidden self-center text-muted md:block" aria-hidden="true"><ArrowRight class="size-5 rtl:-scale-x-100" /></div>
                <div class="grid gap-2">
                    <h3 class="text-[13.5px] font-semibold">{{ group.title }}</h3>
                    <p v-if="group.hint" class="text-[12px] text-muted">{{ group.hint }}</p>
                    <p v-if="!group.nodes.length" class="rounded-xl border border-dashed border-line p-3 text-[12.5px] text-muted">{{ t('studio.map.none') }}</p>
                    <article v-for="node in group.nodes" :key="node.key" class="card grid gap-1.5 p-3 text-[13px]"
                             :class="[node.is_this ? 'border-brand ring-1 ring-brand/30' : '', node.missing ? 'border-bad/50' : '']">
                        <div class="flex items-baseline gap-2">
                            <span class="font-medium">{{ name(node) }}</span>
                            <code dir="ltr" class="ms-auto text-[11px] text-muted">{{ node.key }}</code>
                        </div>
                        <p v-if="node.missing" class="text-[12px] text-bad">{{ t('studio.map.missing') }}</p>
                        <p v-if="node.needs.length && !node.is_this" class="text-[12px] text-muted">{{ t('studio.map.its_needs', { list: node.needs.join(', ') }) }}</p>
                        <div v-if="node.events.length" class="grid gap-0.5">
                            <span class="text-[11.5px] text-muted">{{ t('studio.map.events') }}</span>
                            <code v-for="event in node.events" :key="event" dir="ltr" class="truncate text-[11px]" :title="event">{{ event.split('\\').pop() }}</code>
                        </div>
                    </article>
                </div>
            </template>
        </div>
    </section>
</template>
