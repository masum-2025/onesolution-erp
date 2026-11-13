<script setup>
import AppButton from '@/components/AppButton.vue';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';

/** Previous / next under a list, with "page 2 of 5". Shown only when there is more than one page. */
defineProps({ page: { type: Number, required: true }, pages: { type: Number, default: 1 } });
const emit = defineEmits(['go']);
</script>

<template>
    <nav v-if="pages > 1" class="flex items-center justify-between pt-2" :aria-label="t('education_lectures.page.pages')">
        <AppButton size="sm" variant="ghost" :disabled="page <= 1" @click="emit('go', page - 1)">{{ t('education_lectures.page.previous') }}</AppButton>
        <span class="tabular text-[12.5px] text-muted">{{ t('education_lectures.page.page', { page: formatNumber(page), pages: formatNumber(pages) }) }}</span>
        <AppButton size="sm" variant="ghost" :disabled="page >= pages" @click="emit('go', page + 1)">{{ t('education_lectures.page.next') }}</AppButton>
    </nav>
</template>
