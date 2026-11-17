<script setup>
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Printer, QrCode } from 'lucide-vue-next';
import { AppButton, PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { nameOf } from '../lib';

/**
 * Asset tags on their own paper: a QR (read back by the register's scan),
 * the tag number, the name and the company, 50 × 30 mm each, tiled on A4
 * stickers or one a page on a label printer.
 */
const api = assetsApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const ids = computed(() => String(route.query.ids ?? '').split(',').filter(Boolean));
const view = useResource(() => api.labels(ids.value));
const labels = computed(() => view.data.value?.data ?? []);
const printLabels = () => window.print();
</script>

<template>
    <PageFrame :title="t('fixed_assets.labels.title')" :description="t('fixed_assets.labels.text')" :resource="view" :empty="{ when: !labels.length, icon: QrCode, title: t('fixed_assets.labels.none') }" width="lg" own-paper>
        <template #before>
            <AppButton variant="ghost" size="sm" :icon="ArrowLeft" class="print:hidden" @click="router.back()">{{ t('fixed_assets.labels.back') }}</AppButton>
        </template>
        <template v-if="labels.length" #actions>
            <AppButton variant="primary" :icon="Printer" @click="printLabels">{{ t('fixed_assets.labels.print') }}</AppButton>
        </template>
        <div class="flex flex-wrap justify-center gap-3 print:gap-[2mm]">
            <div v-for="label in labels" :key="label.id" class="asset-tag flex h-[30mm] w-[50mm] gap-[2mm] overflow-hidden rounded bg-white p-[2mm] text-black ring-1 ring-line print:rounded-none print:ring-black/40">
                <img :src="label.qr_image" alt="" class="size-[26mm] shrink-0" />
                <div class="flex min-w-0 flex-col justify-between">
                    <p class="font-mono text-[9pt] font-bold leading-tight" dir="ltr">{{ label.tag_no }}</p>
                    <p class="line-clamp-2 text-[7.5pt] leading-tight">{{ nameOf(label.name) }}</p>
                    <p v-if="label.serial_no" class="truncate text-[6.5pt] leading-tight" dir="ltr">{{ label.serial_no }}</p>
                    <p class="truncate text-[6.5pt] leading-tight">{{ label.company }}</p>
                </div>
            </div>
        </div>
    </PageFrame>
</template>

<style scoped>
@media print {
    @page { margin: 8mm; }
    .asset-tag { break-inside: avoid; }
}
</style>
