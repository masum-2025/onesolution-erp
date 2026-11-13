<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { AlertTriangle, ArrowLeft, IdCard, Printer } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import { useResource } from '@/lib/useResource';
import { newOpId } from '@/lib/billing';
import { formatNumber } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { textIn } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { examsApi } from '../api';
import { useExamsSetup } from '../setup';

/**
 * Admit cards of an exam, given to a whole section at once and sent to the
 * print screen. Students whose fees are owed (rule) are held and listed; a
 * card already given is kept unless "replace" is on.
 */
const route = useRoute();
const router = useRouter();
const api = examsApi(currentOrganization().id);
const setup = useExamsSetup();
const record = useResource(() => api.admitCards(route.params.id));
const data = computed(() => record.data.value?.data ?? null);
const designs = computed(() => data.value?.designs ?? []);

const templateId = ref('');
const sectionId = ref('');
const replace = ref(false);
const saving = ref(false);
const result = ref(null);

const ready = computed(() => templateId.value && sectionId.value);
const sectionLabel = (section) => `${setup.levelName(section.level_id)} · ${t('education_exams.admit_cards.section_value', { name: section.name, count: formatNumber(section.students) })}`;
const printQuery = (ids) => ({ path: '/education/documents/print', query: { ids: ids.join(',') } });

async function give() {
    saving.value = true;
    result.value = null;
    try {
        const { data: made } = await api.giveAdmitCards(route.params.id, { template_id: templateId.value, section_id: sectionId.value, replace: replace.value, op_id: newOpId() });
        const ids = made.issued.map((item) => item.id);
        toast.success(t('education_exams.admit_cards.done', { new: formatNumber(made.issued.filter((item) => item.new).length), old: formatNumber(made.issued.filter((item) => !item.new).length) }));
        // Held students are shown first; with none held, go straight to printing.
        if (ids.length && !made.held.length) router.push(printQuery(ids));
        else result.value = { ids, held: made.held };
    } catch (error) {
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <PageFrame guide="education_exams.guide.admit_cards" :title="t('education_exams.admit_cards.title')" :description="t('education_exams.admit_cards.text')" :resource="record"
        :empty="{ when: data && !designs.length, icon: IdCard, title: t('education_exams.admit_cards.no_design'), text: t('education_exams.admit_cards.no_design_text') }" width="md">
        <template #before>
            <RouterLink :to="{ name: 'exams-exam', params: { id: route.params.id } }" class="inline-flex items-center gap-1.5 text-[13px] font-medium text-muted hover:text-fg">
                <ArrowLeft class="size-4 rtl:rotate-180" aria-hidden="true" />{{ t('education_exams.routine.back') }}
            </RouterLink>
        </template>

        <div v-if="data && !designs.length" class="mt-4">
            <AppButton :to="'/education/documents/designs'" :icon="IdCard">{{ t('education_exams.admit_cards.open_designs') }}</AppButton>
        </div>

        <form v-else-if="data" class="card space-y-4 p-5" novalidate @submit.prevent="ready && give()">
            <AppField v-slot="{ id }" :label="t('education_exams.admit_cards.design')">
                <select :id="id" v-model="templateId" class="field-input">
                    <option value="" disabled>{{ t('education_exams.admit_cards.design_pick') }}</option>
                    <option v-for="design in designs" :key="design.id" :value="design.id">{{ textIn(design.name) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_exams.admit_cards.section')">
                <select :id="id" v-model="sectionId" class="field-input">
                    <option value="" disabled>{{ t('education_exams.admit_cards.section_pick') }}</option>
                    <option v-for="section in data.sections" :key="section.id" :value="section.id">{{ sectionLabel(section) }}</option>
                </select>
            </AppField>
            <label class="flex items-start gap-3 rounded-lg bg-subtle/60 px-4 py-3">
                <input v-model="replace" type="checkbox" class="mt-0.5 size-4" />
                <span>
                    <span class="block text-[13.5px] font-medium text-fg">{{ t('education_exams.admit_cards.replace') }}</span>
                    <span class="block text-[12.5px] text-muted">{{ t('education_exams.admit_cards.replace_hint') }}</span>
                </span>
            </label>
            <AppButton variant="primary" type="submit" :icon="Printer" :loading="saving" :disabled="!ready">{{ t('education_exams.admit_cards.give') }}</AppButton>
        </form>

        <section v-if="result" class="card mt-5 space-y-3 p-5" role="status">
            <div v-if="result.held.length" class="flex items-start gap-3">
                <AlertTriangle class="mt-0.5 size-5 shrink-0 text-warn" aria-hidden="true" />
                <div>
                    <p class="text-[14px] font-semibold text-fg">{{ t('education_exams.admit_cards.held_title', { count: formatNumber(result.held.length) }) }}</p>
                    <p class="text-[13px] text-muted">{{ t('education_exams.admit_cards.held_text') }}</p>
                    <ul class="mt-2 list-disc ps-5 text-[13.5px] text-fg">
                        <li v-for="student in result.held" :key="student.student_id">{{ student.name }}</li>
                    </ul>
                </div>
            </div>
            <AppButton v-if="result.ids.length" variant="primary" :icon="Printer" :to="printQuery(result.ids)">{{ t('education_exams.admit_cards.print_given') }}</AppButton>
        </section>
    </PageFrame>
</template>
