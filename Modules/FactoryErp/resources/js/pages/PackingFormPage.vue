<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Eye, PackagePlus, Plus, Trash2 } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import AppTabs from '@/components/AppTabs.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { newOpId } from '@/lib/billing';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { cubicMetres, kilograms, variantLabel } from '../lib';

/**
 * Make a packing list (or change a draft): pick the order, how to pack
 * (solid: one variant per carton; ratio: the same mix in every carton;
 * assorted: boxes by hand), the box and net grams per piece. "Preview"
 * shows the cartons the server would make; nothing is saved until
 * "Save draft". The server works out every number again.
 */
const api = factoryApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const editId = computed(() => (typeof route.params.id === 'string' ? route.params.id : null));

const view = useResource(async () => {
    if (editId.value) {
        const { data: list } = await api.packingList(editId.value);
        const start = await api.packingStart(list.order_id);
        return { data: { list, orders: [], start: start.data } };
    }
    const [confirmed, running] = await Promise.all([api.orders({ status: 'confirmed' }), api.orders({ status: 'in_production' })]);
    return { data: { list: null, orders: [...(running.data ?? []), ...(confirmed.data ?? [])], start: null } };
});
const existing = computed(() => view.data.value?.data?.list ?? null);
const orders = computed(() => view.data.value?.data?.orders ?? []);

const form = reactive({ order_id: '', method: 'solid', carton_type_id: '', net_grams_each: '', note: '', cartons: '' });
const start = ref(null);
const solid = ref([]);
const ratio = ref([]);
const boxes = ref([]);
const preview = ref(null);
const errors = ref({});
const busy = ref(false);
const opId = newOpId();

// What is left of each variant: the start's, or (a draft) the list's own, which leaves itself out.
const left = computed(() => existing.value?.left ?? Object.fromEntries((start.value?.variants ?? []).map((row) => [row.variant_key, row.left])));
const variants = computed(() => (start.value?.variants ?? []).map((row) => row.variant_key));
const box = computed(() => (start.value?.carton_types ?? []).find((type) => type.id === form.carton_type_id) ?? null);

function fillPlan() {
    const per = box.value?.max_pieces ?? '';
    solid.value = variants.value.map((key) => ({ variant_key: key, quantity: left.value[key] || '', per_carton: per }));
    ratio.value = variants.value.map((key) => ({ variant_key: key, pieces: '' }));
    boxes.value = [{ count: 1, lines: variants.value.map((key) => ({ variant_key: key, pieces: '' })) }];
    preview.value = null;
}

async function loadOrder(orderId) {
    start.value = null;
    preview.value = null;
    if (!orderId) return;
    try {
        start.value = (await api.packingStart(orderId)).data;
        fillPlan();
    } catch (error) {
        toast.error(error.message);
    }
}
watch(() => form.order_id, (id) => {
    if (!existing.value) loadOrder(id);
});
watch(() => view.data.value, (value) => {
    const list = value?.data?.list;
    if (!list) return;
    start.value = value.data.start;
    Object.assign(form, { order_id: list.order_id, method: list.method, carton_type_id: list.carton_type_id ?? '', net_grams_each: list.net_grams_each || '', note: list.note ?? '' });
    fillPlan();
});
watch(() => form.method, () => (preview.value = null));

const methods = computed(() => ['solid', 'ratio', 'assorted'].map((key) => ({ key, label: t(`factory_erp.packing.methods.${key}`) })));
const whole = (value) => Number.parseInt(value, 10);
const positive = (value) => Number.isInteger(whole(value)) && whole(value) > 0;

const body = computed(() => {
    const base = { method: form.method, carton_type_id: form.carton_type_id || null, net_grams_each: positive(form.net_grams_each) ? whole(form.net_grams_each) : 0, note: form.note.trim() || null };
    if (form.method === 'solid') {
        return { ...base, lines: solid.value.filter((row) => positive(row.quantity) && positive(row.per_carton)).map((row) => ({ variant_key: row.variant_key, quantity: whole(row.quantity), per_carton: whole(row.per_carton) })) };
    }
    if (form.method === 'ratio') {
        return {
            ...base,
            ratio: ratio.value.filter((row) => positive(row.pieces)).map((row) => ({ variant_key: row.variant_key, pieces: whole(row.pieces) })),
            ...(positive(form.cartons) ? { cartons: whole(form.cartons) } : {}),
        };
    }
    return {
        ...base,
        boxes: boxes.value.filter((item) => positive(item.count)).map((item) => ({
            count: whole(item.count),
            lines: item.lines.filter((row) => positive(row.pieces)).map((row) => ({ variant_key: row.variant_key, pieces: whole(row.pieces) })),
        })).filter((item) => item.lines.length),
    };
});
const ready = computed(() => form.order_id && start.value && ((body.value.lines ?? body.value.ratio ?? body.value.boxes)?.length ?? 0) > 0);
watch(body, () => (preview.value = null), { deep: true });

function failed(error) {
    errors.value = error.errors ?? {};
    toast.error(error.message);
}
async function showPreview() {
    busy.value = true;
    errors.value = {};
    try {
        preview.value = (await api.previewPacking({ order_id: form.order_id, ...body.value })).data;
    } catch (error) {
        failed(error);
    } finally {
        busy.value = false;
    }
}
async function save() {
    busy.value = true;
    errors.value = {};
    try {
        const { data } = existing.value
            ? await api.updatePacking(existing.value.id, { ...body.value, base_version: existing.value.version })
            : await api.createPacking({ order_id: form.order_id, ...body.value, op_id: opId });
        toast.success(t('factory_erp.packing.saved', { number: data.number }));
        router.push({ name: 'fac-packing-one', params: { id: data.id } });
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('factory_erp.conflict'));
            view.reload();
            return;
        }
        failed(error);
    } finally {
        busy.value = false;
    }
}
const shown = computed(() => (preview.value?.cartons ?? []).slice(0, 60));
const lineText = (lines) => Object.entries(lines).map(([key, pieces]) => `${variantLabel(key) || '—'} × ${formatNumber(pieces)}`).join(', ');
</script>

<template>
    <PageFrame guide="factory_erp.guide.packing" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="existing ? t('factory_erp.packing.edit_title', { number: existing.number }) : t('factory_erp.packing.new')" :description="t('factory_erp.packing.form_text')" :resource="view" width="lg">
        <section class="card grid gap-4 p-5">
            <AppField v-if="!existing" v-slot="{ id }" :label="t('factory_erp.packing.order')" :error="errors.order_id?.[0] ?? null">
                <select :id="id" v-model="form.order_id" class="field-input">
                    <option value="" disabled>{{ t('factory_erp.packing.pick_order') }}</option>
                    <option v-for="order in orders" :key="order.id" :value="order.id">{{ order.number }}{{ order.po_number ? ` · ${order.po_number}` : '' }}</option>
                </select>
            </AppField>
            <p v-if="!existing && !orders.length" class="text-[13px] text-muted">{{ t('factory_erp.packing.no_orders') }}</p>
            <template v-if="start">
                <div class="grid gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('factory_erp.packing.box')" :hint="start.carton_types.length ? null : t('factory_erp.packing.no_boxes')" :error="errors.carton_type_id?.[0] ?? null">
                        <select :id="id" v-model="form.carton_type_id" class="field-input">
                            <option value="">{{ t('factory_erp.packing.no_box') }}</option>
                            <option v-for="type in start.carton_types" :key="type.id" :value="type.id">
                                {{ type.code }} · {{ type.name }} ({{ type.length_mm }}×{{ type.width_mm }}×{{ type.height_mm }} mm)
                            </option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.packing.net_each')" :hint="t('factory_erp.packing.net_each_hint')" :error="errors.net_grams_each?.[0] ?? null">
                        <input :id="id" v-model="form.net_grams_each" class="field-input" type="number" inputmode="numeric" min="0" max="100000" />
                    </AppField>
                </div>
                <AppTabs v-model="form.method" :tabs="methods" :label="t('factory_erp.packing.method')" />
                <p class="text-[12.5px] text-muted">{{ t(`factory_erp.packing.method_hint.${form.method}`) }}</p>
                <p class="text-[12px] text-muted">
                    {{ t('factory_erp.packing.rules_now', { part: t(`factory_erp.packing.part.${start.rules.part_carton}`), over: formatNumber(start.rules.over_percent) }) }}
                </p>

                <!-- Solid: quantity and pieces per carton for each variant. -->
                <div v-if="form.method === 'solid'" class="grid gap-2">
                    <div v-for="row in solid" :key="row.variant_key" class="grid grid-cols-[1fr_6rem_6rem] items-end gap-2">
                        <p class="pb-2 text-[13.5px] font-medium text-fg">
                            {{ variantLabel(row.variant_key) || '—' }}
                            <span class="block text-[12px] font-normal text-muted">{{ t('factory_erp.packing.left', { pieces: formatNumber(left[row.variant_key] ?? 0) }) }}</span>
                        </p>
                        <AppField v-slot="{ id }" :label="t('factory_erp.packing.quantity')"><input :id="id" v-model="row.quantity" class="field-input" type="number" inputmode="numeric" min="0" /></AppField>
                        <AppField v-slot="{ id }" :label="t('factory_erp.packing.per_carton')"><input :id="id" v-model="row.per_carton" class="field-input" type="number" inputmode="numeric" min="1" /></AppField>
                    </div>
                </div>

                <!-- Ratio: the mix in each carton, and how many cartons. -->
                <div v-else-if="form.method === 'ratio'" class="grid gap-2">
                    <div v-for="row in ratio" :key="row.variant_key" class="grid grid-cols-[1fr_7rem] items-end gap-2">
                        <p class="pb-2 text-[13.5px] font-medium text-fg">
                            {{ variantLabel(row.variant_key) || '—' }}
                            <span class="block text-[12px] font-normal text-muted">{{ t('factory_erp.packing.left', { pieces: formatNumber(left[row.variant_key] ?? 0) }) }}</span>
                        </p>
                        <AppField v-slot="{ id }" :label="t('factory_erp.packing.in_carton')"><input :id="id" v-model="row.pieces" class="field-input" type="number" inputmode="numeric" min="0" /></AppField>
                    </div>
                    <AppField v-slot="{ id }" :label="t('factory_erp.packing.carton_count')" :hint="t('factory_erp.packing.carton_count_hint')" :error="errors.cartons?.[0] ?? null">
                        <input :id="id" v-model="form.cartons" class="field-input sm:w-40" type="number" inputmode="numeric" min="1" />
                    </AppField>
                </div>

                <!-- Assorted: boxes by hand, each repeated. -->
                <div v-else class="grid gap-3">
                    <div v-for="(item, index) in boxes" :key="index" class="rounded-xl border border-line p-3">
                        <div class="mb-2 flex items-end gap-2">
                            <AppField v-slot="{ id }" :label="t('factory_erp.packing.box_count')" class="w-32"><input :id="id" v-model="item.count" class="field-input" type="number" inputmode="numeric" min="1" /></AppField>
                            <span class="flex-1" />
                            <AppButton v-if="boxes.length > 1" size="sm" variant="ghost" :icon="Trash2" :aria-label="t('factory_erp.packing.remove_box')" @click="boxes.splice(index, 1)" />
                        </div>
                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                            <AppField v-for="row in item.lines" :key="row.variant_key" v-slot="{ id }" :label="variantLabel(row.variant_key) || '—'">
                                <input :id="id" v-model="row.pieces" class="field-input" type="number" inputmode="numeric" min="0" />
                            </AppField>
                        </div>
                    </div>
                    <AppButton variant="ghost" :icon="Plus" class="justify-self-start" @click="boxes.push({ count: 1, lines: variants.map((key) => ({ variant_key: key, pieces: '' })) })">{{ t('factory_erp.packing.add_box') }}</AppButton>
                </div>

                <AppField v-slot="{ id }" :label="t('factory_erp.packing.note')" :error="errors.note?.[0] ?? null">
                    <input :id="id" v-model="form.note" class="field-input" maxlength="500" />
                </AppField>
                <div class="flex flex-wrap justify-end gap-2">
                    <AppButton variant="ghost" :to="existing ? { name: 'fac-packing-one', params: { id: existing.id } } : { name: 'fac-packing' }">{{ t('factory_erp.cancel') }}</AppButton>
                    <AppButton variant="secondary" :icon="Eye" :loading="busy && !preview" :disabled="!ready" @click="showPreview">{{ t('factory_erp.packing.preview') }}</AppButton>
                    <AppButton variant="primary" :icon="PackagePlus" :loading="busy" :disabled="!ready || !preview" @click="save">{{ t('factory_erp.packing.save_draft') }}</AppButton>
                </div>
                <p v-if="ready && !preview" class="text-end text-[12px] text-muted">{{ t('factory_erp.packing.preview_first') }}</p>
            </template>
        </section>

        <section v-if="preview" class="card mt-4 p-5" aria-live="polite">
            <h2 class="text-[15px] font-semibold text-fg">{{ t('factory_erp.packing.preview_title') }}</h2>
            <p class="mt-1 text-[13px] text-muted">
                {{ t('factory_erp.packing.summary', {
                    cartons: formatNumber(preview.summary.cartons), pieces: formatNumber(preview.summary.pieces),
                    net: formatNumber(kilograms(preview.summary.net_grams)), gross: formatNumber(kilograms(preview.summary.gross_grams)), cbm: formatNumber(cubicMetres(preview.summary.volume_cm3)),
                }) }}
            </p>
            <p v-if="Object.keys(preview.rest).length" class="mt-2 text-[13px] text-warn">
                {{ t('factory_erp.packing.rest', { rest: lineText(preview.rest) }) }}
            </p>
            <ul class="mt-3 divide-y divide-line text-[13px]">
                <li v-for="carton in shown" :key="carton.carton_no" class="flex flex-wrap gap-x-4 py-1.5">
                    <span class="w-16 font-mono font-semibold" dir="ltr">#{{ carton.carton_no }}</span>
                    <span class="flex-1">{{ lineText(carton.lines) }}</span>
                    <span class="text-muted">{{ t('factory_erp.packing.kg', { kg: formatNumber(kilograms(carton.gross_grams)) }) }}</span>
                </li>
            </ul>
            <p v-if="preview.cartons.length > shown.length" class="mt-2 text-[12px] text-muted">{{ t('factory_erp.packing.more_cartons', { count: formatNumber(preview.cartons.length - shown.length) }) }}</p>
        </section>
    </PageFrame>
</template>
