<script setup>
import { computed, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Scale } from 'lucide-vue-next';
import { AppButton, AppField, DateInput, PageFrame, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { procurementApi } from '../api';
import LinesEditor from '../components/LinesEditor.vue';
import { decimalsOf, formatQuantity, toMilli } from '../lib';

/**
 * A new request for quotation: from an approved requisition (its lines still
 * to order are taken as they are) or with its own lines; a due date for the
 * quotes and a note.
 */
const procurement = procurementApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const requisitionId = computed(() => route.query.requisition ?? '');
const lookups = useResource(() => procurement.lookups());
const look = computed(() => lookups.data.value?.data ?? null);
const source = useResource(() => (requisitionId.value ? procurement.get('requisitions', requisitionId.value) : Promise.resolve({ data: null })));
const requisition = computed(() => source.data.value?.data ?? null);

const form = reactive({ due_date: '', note: '', lines: [{ item_id: '', quantity: '', unit_price_minor: null, note: '' }] });
const errors = ref({});
const saving = ref(false);

async function save() {
    const body = { due_date: form.due_date || null, note: form.note.trim() || null };
    if (requisition.value) {
        body.requisition_id = requisition.value.id;
    } else {
        const lines = [];
        const bad = {};
        form.lines.forEach((line, index) => {
            if (!line.item_id && !String(line.quantity).trim()) return;
            const quantity = line.item_id ? toMilli(line.quantity, decimalsOf(look.value, line.item_id)) : null;
            if (quantity === null) bad[`lines.${index}`] = [t(line.item_id ? 'procurement.lines.errors.quantity' : 'procurement.lines.errors.item', { decimals: decimalsOf(look.value, line.item_id) })];
            else lines.push({ item_id: line.item_id, quantity_milli: quantity });
        });
        if (!lines.length) bad.lines = [t('procurement.lines.errors.none')];
        if (Object.keys(bad).length) {
            errors.value = bad;
            return;
        }
        body.lines = lines;
    }
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await procurement.create('rfqs', body);
        toast.success(t('procurement.common.saved'));
        router.replace({ name: 'procurement-rfq', params: { id: data.id } });
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <PageFrame guide="procurement.guide.rfq_new" :guide-settings="{ name: 'module-settings', params: { module: 'procurement' } }" :title="t('procurement.rfqs.new')" :description="t('procurement.rfq.new_text')" :resource="source" width="xl">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'procurement-rfqs' }" :icon="ArrowLeft" class="mb-3">{{ t('procurement.rfqs.title') }}</AppButton>
        </template>

        <form id="procurement-rfq" novalidate @submit.prevent="save">
            <section class="card mb-5 grid grid-cols-1 gap-4 p-5 sm:grid-cols-3">
                <AppField v-slot="{ id }" :label="t('procurement.fields.due_date')" :error="errors.due_date?.[0]" optional>
                    <DateInput :id="id" v-model="form.due_date" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('procurement.fields.note')" :error="errors.note?.[0]" optional class="sm:col-span-2">
                    <input :id="id" v-model="form.note" class="field-input" maxlength="500" />
                </AppField>
            </section>

            <section v-if="requisition" class="card mb-5">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('procurement.rfq.from_requisition', { number: requisition.number }) }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="line in requisition.lines.filter((row) => row.open_milli > 0)" :key="line.id" class="flex items-center gap-4 px-5 py-3 text-[13.5px]">
                        <span class="min-w-0 flex-1 font-medium">{{ line.item ?? '—' }} <span class="font-mono text-[11.5px] text-muted" dir="ltr">{{ line.sku }}</span></span>
                        <span class="tabular">{{ formatQuantity(line.open_milli) }}</span>
                    </li>
                </ul>
                <p v-if="errors.lines" class="px-5 pb-3 text-[12.5px] text-bad" role="alert">{{ errors.lines[0] }}</p>
                <div class="flex justify-end border-t border-line px-5 py-3">
                    <AppButton type="submit" form="procurement-rfq" variant="primary" :icon="Scale" :loading="saving">{{ t('procurement.rfq.create') }}</AppButton>
                </div>
            </section>
            <LinesEditor v-else :lines="form.lines" :lookups="look" :errors="errors">
                <template #footer>
                    <AppButton type="submit" form="procurement-rfq" variant="primary" :icon="Scale" :loading="saving">{{ t('procurement.rfq.create') }}</AppButton>
                </template>
            </LinesEditor>
        </form>
    </PageFrame>
</template>
