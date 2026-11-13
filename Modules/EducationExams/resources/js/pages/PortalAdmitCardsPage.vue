<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { IdCard, Lock, Printer, SearchX } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import { useResource } from '@/lib/useResource';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { portalAdmitCardsApi } from '../api';
// Exams requires the Education module, so its document drawing is reused as is.
import DocumentCanvas from '../../../../Education/resources/js/components/DocumentCanvas.vue';

/**
 * A family's admit cards in the portal: each card drawn at its real size to
 * print and bring to the exam. Held for fees owed (rule): only that the
 * office can help.
 */
const route = useRoute();
const api = computed(() => portalAdmitCardsApi(route.params.record));
const view = useResource(() => api.value.show());
const data = computed(() => view.data.value?.data ?? null);
const cards = computed(() => data.value?.cards ?? []);

function printPage() {
    window.print();
}
</script>

<template>
    <PageFrame guide="education_exams.guide.portal_admit" :title="data ? t('education_exams.portal_admit.title_of', { name: data.student.name }) : ''" :description="data ? data.student.code : ''" :resource="view"
        :not-found="{ icon: SearchX, title: t('education_exams.portal_admit.not_found') }" :skeleton-rows="4" width="full">
        <template #actions>
            <AppButton v-if="cards.length && !data?.held" :icon="Printer" @click="printPage">{{ t('education_exams.portal_admit.print') }}</AppButton>
        </template>
        <template v-if="data">
            <section v-if="data.held" class="card flex items-start gap-3 px-5 py-4 print:hidden">
                <Lock class="mt-0.5 size-5 shrink-0 text-warn" aria-hidden="true" />
                <div>
                    <p class="text-[14px] font-semibold text-fg">{{ t('education_exams.portal_admit.held') }}</p>
                    <p class="text-[13px] text-muted">{{ t('education_exams.portal_admit.held_text') }}</p>
                </div>
            </section>
            <div v-else-if="!cards.length" class="card print:hidden"><EmptyState :icon="IdCard" :title="t('education_exams.portal_admit.empty')" :text="t('education_exams.portal_admit.empty_text')" /></div>
            <div v-else class="space-y-5">
                <p class="text-[12.5px] text-muted print:hidden">{{ t('education_exams.portal_admit.scroll_hint') }}</p>
                <section v-for="card in cards" :key="card.id" class="card break-after-page overflow-hidden">
                    <header class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-line px-5 py-3 print:hidden">
                        <span class="min-w-0 flex-1 text-[14px] font-semibold text-fg">{{ t('education_exams.portal_admit.exam_label', { name: textIn(card.exam?.name) }) }}</span>
                        <span class="tabular text-[12.5px] text-muted">{{ t('education_exams.portal_admit.number', { number: card.number }) }}</span>
                    </header>
                    <div class="overflow-x-auto p-4 print:overflow-visible print:p-0">
                        <div class="mx-auto w-max bg-white ring-1 ring-black/5 print:ring-0">
                            <DocumentCanvas :page-size="card.page_size" :layout="card.layout" :values="card.values" :asset-links="card.asset_links" :photo-url="card.photo_url" :qr="card.qr" />
                        </div>
                    </div>
                </section>
            </div>
        </template>
    </PageFrame>
</template>
