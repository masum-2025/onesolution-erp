<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, FileText, Printer } from 'lucide-vue-next';
import { AppButton, PageFrame, PaperFooter, PaperHead } from '@/ui';
import { useResource } from '@/lib/useResource';
import { code128Modules } from '@/lib/barcode';
import { formatDate } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { loadNamespaces, t, tIn } from '@/lib/i18n';
import { textIn } from '@/lib/texts';
import { opdApi } from '../api';

/**
 * The prescription on its own A5 paper: the doctor (name, degrees, BMDC
 * number), the patient, findings and diagnosis, ℞ medicines with dose, days
 * and when to take them, tests, advice and the follow-up date. Headings and
 * "when to take" print in the rule's language: Bangla, English or both.
 */
const opd = opdApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const view = useResource(() => opd.prescription(route.params.id));
const paper = computed(() => view.data.value?.data ?? null);
const organization = computed(() => currentOrganization()?.name ?? '');
const languages = computed(() => (paper.value?.language === 'both' ? ['bn', 'en'] : [paper.value?.language ?? 'bn']));
const ready = ref(false);
watch(languages, async (list) => {
    await Promise.all(list.map((locale) => loadNamespaces(['outpatient'], locale)));
    ready.value = true;
}, { immediate: true });
// A heading or word in the prescription's language(s): "উপদেশ / Advice".
const say = (key) => languages.value.map((locale) => tIn(locale, key)).join(' / ');
const findingKeys = computed(() => Object.keys(paper.value?.findings ?? {}).filter((key) => paper.value.findings[key]));
const printPaper = () => window.print();
// The prescription's code as a barcode: the pharmacy counter scans it to sell from it.
const code = computed(() => (paper.value?.id ? String(paper.value.id).toUpperCase() : ''));
const barcode = computed(() => {
    const modules = code.value ? code128Modules(code.value) : null;
    if (!modules) return null;
    const bars = [];
    for (let index = 0; index < modules.length; index++) {
        if (modules[index] !== '1') continue;
        let width = 1;
        while (modules[index + width] === '1') width++;
        bars.push({ x: index + 10, width });
        index += width - 1;
    }
    return { width: modules.length + 20, bars };
});
</script>

<template>
    <PageFrame :title="paper ? t('outpatient.prescription.title', { name: paper.serial.patient?.name ?? '' }) : ''" :resource="view" width="md" own-paper
               :not-found="{ icon: FileText, title: t('outpatient.prescription.not_found') }">
        <template #before>
            <AppButton variant="ghost" size="sm" :icon="ArrowLeft" class="print:hidden" @click="router.push({ name: 'outpatient-consult', params: { id: route.params.id } })">{{ t('outpatient.prescription.back') }}</AppButton>
        </template>
        <template v-if="paper" #actions>
            <AppButton variant="primary" :icon="Printer" @click="printPaper">{{ t('outpatient.slip.print') }}</AppButton>
        </template>
        <article v-if="paper && ready" class="rx mx-auto min-h-[200mm] w-full max-w-[148mm] bg-white p-[8mm] text-[10pt] text-black ring-1 ring-line print:ring-0">
            <PaperHead center class="mb-2 border-b border-black/30 pb-2" :name="organization" />
            <header class="flex items-start justify-between gap-4 border-b-2 border-black pb-2">
                <div>
                    <p class="text-[13pt] font-bold">{{ textIn(paper.doctor.name) }}</p>
                    <p v-if="paper.doctor.degrees">{{ paper.doctor.degrees }}</p>
                    <p v-if="paper.doctor.specialty">{{ paper.doctor.specialty }}</p>
                    <p v-if="paper.doctor.registration_no">{{ say('outpatient.prescription.registration') }}: <span dir="ltr">{{ paper.doctor.registration_no }}</span></p>
                </div>
                <div class="text-end">
                    <p>{{ paper.serial.chamber?.name }}<template v-if="paper.serial.chamber?.room"> · {{ paper.serial.chamber.room }}</template></p>
                    <p>{{ formatDate(paper.serial.date) }}</p>
                </div>
            </header>
            <p class="mt-2 flex flex-wrap gap-x-4 border-b border-black/30 pb-2">
                <span><span class="font-semibold">{{ say('outpatient.prescription.patient') }}:</span> {{ paper.serial.patient?.name }}</span>
                <span dir="ltr">{{ paper.serial.patient?.mrn }}</span>
                <span>{{ say('outpatient.prescription.age') }}: {{ paper.serial.patient?.age ?? '—' }}</span>
                <span v-if="barcode" class="ms-auto text-center">
                    <svg class="block h-[8mm] w-[46mm]" :viewBox="`0 0 ${barcode.width} 40`" preserveAspectRatio="none" role="img" :aria-label="say('outpatient.prescription.code')">
                        <rect v-for="bar in barcode.bars" :key="bar.x" :x="bar.x" y="0" :width="bar.width" height="40" fill="#000" />
                    </svg>
                    <span class="block font-mono text-[6.5pt] tracking-tight" dir="ltr">{{ code }}</span>
                </span>
            </p>
            <div class="mt-3 grid grid-cols-[38%_1fr] gap-4">
                <div class="grid content-start gap-3 border-e border-black/30 pe-3">
                    <section v-if="paper.complaints"><p class="font-semibold">{{ say('outpatient.prescription.complaints') }}</p><p class="whitespace-pre-line">{{ paper.complaints }}</p></section>
                    <section v-if="findingKeys.length">
                        <p class="font-semibold">{{ say('outpatient.prescription.findings') }}</p>
                        <p v-for="key in findingKeys" :key="key">{{ say(`outpatient.finding.${key}`) }}: {{ paper.findings[key] }}</p>
                    </section>
                    <section v-if="paper.diagnosis"><p class="font-semibold">{{ say('outpatient.prescription.diagnosis') }}</p><p class="whitespace-pre-line">{{ paper.diagnosis }}</p></section>
                    <section v-if="paper.tests.length">
                        <p class="font-semibold">{{ say('outpatient.prescription.tests') }}</p>
                        <ul class="list-inside list-disc"><li v-for="(test, index) in paper.tests" :key="index">{{ test.test_text }}</li></ul>
                    </section>
                </div>
                <div class="grid content-start gap-3">
                    <p class="text-[20pt] font-bold leading-none" aria-hidden="true">℞</p>
                    <ol class="grid gap-2">
                        <li v-for="(item, index) in paper.medicines" :key="index">
                            <p class="font-semibold">{{ index + 1 }}. {{ item.medicine_text }}</p>
                            <p class="ps-4">
                                <span v-if="item.dose" dir="ltr">{{ item.dose }}</span><template v-if="item.timing"> · {{ say(`outpatient.timing.${item.timing}`) }}</template><template v-if="item.duration"> · {{ item.duration }}</template>
                            </p>
                            <p v-if="item.note" class="ps-4 text-[9pt]">{{ item.note }}</p>
                        </li>
                    </ol>
                    <section v-if="paper.advice" class="mt-2"><p class="font-semibold">{{ say('outpatient.prescription.advice') }}</p><p class="whitespace-pre-line">{{ paper.advice }}</p></section>
                    <p v-if="paper.follow_up_on" class="mt-2 font-semibold">{{ say('outpatient.prescription.follow_up') }}: {{ formatDate(paper.follow_up_on) }}</p>
                </div>
            </div>
            <footer class="mt-10 flex justify-end">
                <p class="border-t border-black px-6 pt-1 text-[9pt]">{{ say('outpatient.prescription.signature') }}</p>
            </footer>
            <PaperFooter />
        </article>
    </PageFrame>
</template>

<style scoped>
@media print {
    @page { size: A5; margin: 0; }
    .rx { max-width: none; min-height: 0; }
}
</style>
