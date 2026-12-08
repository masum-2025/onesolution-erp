<script setup>
import { computed } from 'vue';
import { Copy, Lock, RotateCw, TriangleAlert, WifiOff } from 'lucide-vue-next';
import AppButton from './AppButton.vue';
import { copyText } from '@/lib/clipboard';
import { t } from '@/lib/i18n';
import { currentOrganization } from '@/lib/session';

const props = defineProps({
    error: { type: Object, default: null },
    compact: Boolean,
});

defineEmits(['retry']);

const offline = computed(() => props.error?.code === 'network');

// A refused page (SHOW-4): the server says what is missing; a request can be copied for the administrator.
const REFUSED = ['permission_missing', 'permission_separated', 'outside_unit'];
const refused = computed(() => REFUSED.includes(props.error?.code));
const missing = computed(() => (props.error?.code === 'permission_missing' ? (props.error.data?.missing ?? []) : []));
const icon = computed(() => (offline.value ? WifiOff : refused.value ? Lock : TriangleAlert));
const title = computed(() => t(offline.value ? 'core.states.offline_title' : refused.value ? 'core.states.refused_title' : 'core.states.error_title'));

function copyRequest() {
    const permissions = missing.value.map((item) => `"${item.label}" (${item.module})`).join(` ${t('core.states.refused_or')} `);
    return copyText(t('core.states.refused_request', { permissions, organization: currentOrganization()?.name ?? '' }));
}
</script>

<template>
    <div class="flex flex-col items-center text-center" :class="compact ? 'px-4 py-8' : 'px-6 py-14'" role="alert">
        <div class="mb-4 grid size-12 place-items-center rounded-2xl bg-bad-soft text-bad" aria-hidden="true">
            <component :is="icon" class="size-5" />
        </div>
        <h3 class="text-[15px] font-semibold text-fg">{{ title }}</h3>
        <p class="mt-1.5 max-w-sm text-[13px] leading-relaxed text-muted">{{ error?.message ?? t('core.errors.server') }}</p>
        <div class="mt-5 flex flex-wrap justify-center gap-2">
            <AppButton v-if="missing.length" :icon="Copy" @click="copyRequest">{{ t('core.states.refused_copy') }}</AppButton>
            <AppButton :icon="RotateCw" @click="$emit('retry')">{{ t('core.actions.retry') }}</AppButton>
        </div>
    </div>
</template>
