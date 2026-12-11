<script setup>
import { computed, ref, watch } from 'vue';
import { Check } from 'lucide-vue-next';
import AppBadge from '@/components/AppBadge.vue';
import AppDrawer from '@/components/AppDrawer.vue';
import ErrorState from '@/components/ErrorState.vue';
import { api } from '@/lib/http';
import { formatNumber } from '@/lib/format';
import { useResource } from '@/lib/useResource';
import { t } from '@/lib/i18n';

// A module's info guide, loaded when opened. Its text is English only (lang="en"); shown as text, never HTML.
const props = defineProps({
    module: { type: Object, default: null }, // { key, name }; null: closed
    orgId: { type: String, required: true },
});
const emit = defineEmits(['close']);

const guide = useResource((key) => api(`/api/organizations/${props.orgId}/modules/${key}/guide`).then((response) => response.data), { immediate: false, keepData: false });
const data = computed(() => guide.data.value);
const title = ref(''); // stays while the drawer slides away

watch(
    () => props.module,
    (module) => {
        if (!module) return;
        title.value = module.name;
        guide.reload(module.key);
    },
    { immediate: true },
);
</script>

<template>
    <AppDrawer :open="!!module" sheet :title="title" width="sm:max-w-[480px]" @close="emit('close')">
        <div v-if="guide.loading.value" class="space-y-3 px-5 py-4" role="status" :aria-label="t('core.states.loading')">
            <div v-for="n in 6" :key="n" class="skeleton h-3.5" :class="n % 2 ? 'w-full' : 'w-3/4'" />
        </div>
        <ErrorState v-else-if="guide.error.value" :error="guide.error.value" @retry="guide.reload(module?.key)" />
        <div v-else-if="data" class="space-y-6 px-5 py-4 text-[14px] leading-relaxed text-fg" data-module-guide>
            <p lang="en">{{ data.summary }}</p>
            <p v-if="!data.has_guide" class="rounded-xl bg-subtle p-3.5 text-[13px] text-muted">{{ t('modules.info.missing') }}</p>

            <section v-if="data.does.length">
                <h3 class="mb-2 text-[13px] font-semibold">{{ t('modules.info.does') }}</h3>
                <ul class="space-y-2" lang="en">
                    <li v-for="text in data.does" :key="text" class="flex gap-2.5"><Check class="mt-1 size-4 shrink-0 text-brand-text" aria-hidden="true" /><span>{{ text }}</span></li>
                </ul>
            </section>

            <section v-if="data.start.length">
                <h3 class="mb-2 text-[13px] font-semibold">{{ t('modules.info.start') }}</h3>
                <ol class="space-y-3" lang="en">
                    <li v-for="(text, index) in data.start" :key="text" class="flex gap-3">
                        <span class="grid size-6 shrink-0 place-items-center rounded-full bg-brand-soft text-[12px] font-semibold text-brand-text" aria-hidden="true">{{ formatNumber(index + 1) }}</span>
                        <span class="pt-0.5">{{ text }}</span>
                    </li>
                </ol>
            </section>

            <section v-if="data.permissions.length">
                <h3 class="mb-2 text-[13px] font-semibold">{{ t('modules.info.permissions') }}</h3>
                <ul class="list-disc space-y-1 ps-5 text-[13.5px]" lang="en">
                    <li v-for="permission in data.permissions" :key="permission.key">{{ permission.label }}</li>
                </ul>
            </section>

            <section v-if="data.works_with.length">
                <h3 class="mb-2 text-[13px] font-semibold">{{ t('modules.info.works_with') }}</h3>
                <ul class="space-y-2 text-[13.5px]">
                    <li v-for="other in data.works_with" :key="other.key">
                        <span class="font-medium" lang="en">{{ other.name }}</span>
                        <AppBadge v-if="other.required" tone="outline" class="ms-1.5">{{ t('modules.info.required') }}</AppBadge>
                        <span v-if="other.text" class="block text-muted" lang="en">{{ other.text }}</span>
                    </li>
                </ul>
            </section>

            <section>
                <h3 class="mb-2 text-[13px] font-semibold">{{ t('modules.info.sectors') }}</h3>
                <p v-if="!data.sectors.length" class="text-[13.5px]">{{ t('modules.info.all_sectors') }}</p>
                <div v-else class="flex flex-wrap gap-1.5" lang="en"><AppBadge v-for="sector in data.sectors" :key="sector" tone="neutral">{{ sector }}</AppBadge></div>
            </section>
        </div>
    </AppDrawer>
</template>
