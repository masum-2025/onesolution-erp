<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, PackageCheck, ShoppingCart } from 'lucide-vue-next';
import { AppButton, AppField, DateInput, PageFrame, localToday, newOpId, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { procurementApi } from '../api';
import { decimalsOf, firstError, formatQuantity, milliToText, toMilliOrZero, unitNameOf } from '../lib';

/**
 * Goods coming in against a purchase order, made for a phone at the store
 * door: per line what is still to come, what came in and what was
 * rejected (batch and expiry where the item tracks batches). One op id
 * for this delivery: pressing again after a lost signal never receives
 * twice. What is accepted goes into stock at the order's price.
 */
const procurement = procurementApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const record = useResource(() => procurement.get('orders', route.params.id));
const order = computed(() => record.data.value?.data ?? null);
const lookups = useResource(() => procurement.lookups());
const look = computed(() => lookups.data.value?.data ?? null);
const tracks = (itemId) => (look.value?.items ?? []).find((row) => row.id === itemId)?.track_batches;

const form = reactive({ received_on: localToday(), delivery_note: '', lines: {} });
const errors = ref({});
const saving = ref(false);
const opId = newOpId();

watch(order, (value) => {
    for (const line of value?.lines ?? []) {
        form.lines[line.id] ??= { quantity: milliToText(line.open_milli), rejected: '', batch_number: '', expires_on: '' };
    }
}, { immediate: true });

async function save() {
    const lines = [];
    const bad = {};
    order.value.lines.forEach((line, index) => {
        const row = form.lines[line.id];
        const decimals = decimalsOf(look.value, line.item_id);
        const quantity = toMilliOrZero(row.quantity, decimals);
        const rejected = toMilliOrZero(row.rejected, decimals);
        if (quantity === null || rejected === null) {
            bad[`line.${line.id}`] = [t('procurement.lines.errors.quantity', { decimals })];
            return;
        }
        if (quantity === 0 && rejected === 0) return;
        if (quantity > 0 && tracks(line.item_id) && !row.batch_number.trim()) {
            bad[`line.${line.id}`] = [t('procurement.receive.batch_needed')];
            return;
        }
        lines.push({ order_line_id: line.id, quantity_milli: quantity, rejected_milli: rejected, batch_number: row.batch_number.trim() || null, expires_on: row.expires_on || null, index });
    });
    if (!lines.length && !Object.keys(bad).length) bad.lines = [t('procurement.receive.nothing')];
    if (Object.keys(bad).length) {
        errors.value = bad;
        return;
    }
    saving.value = true;
    errors.value = {};
    try {
        await procurement.receive(order.value.id, {
            base_version: order.value.version, op_id: opId, received_on: form.received_on, delivery_note: form.delivery_note.trim() || null,
            lines: lines.map(({ index, ...line }) => line),
        });
        toast.success(t('procurement.receive.done'));
        router.replace({ name: 'procurement-order', params: { id: order.value.id } });
    } catch (error) {
        // Server line errors name the position sent; show them on that order line.
        const mapped = {};
        for (const [key, messages] of Object.entries(error.errors ?? {})) {
            const match = key.match(/^lines\.(\d+)\./);
            mapped[match ? `line.${lines[Number(match[1])]?.order_line_id}` : key] = messages;
        }
        errors.value = mapped;
        if (error.code === 'version_conflict') record.reload();
        if (!Object.keys(mapped).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <PageFrame guide="procurement.guide.receive" :guide-settings="{ name: 'module-settings', params: { module: 'procurement' } }" :title="t('procurement.receive.title', { number: order?.number ?? '' })" :description="order?.supplier ?? ''" :resource="record" :skeleton-rows="5" width="md"
               :not-found="{ icon: ShoppingCart, title: t('procurement.order.not_found') }">
        <template #before>
            <AppButton variant="ghost" size="sm" :to="{ name: 'procurement-order', params: { id: route.params.id } }" :icon="ArrowLeft" class="mb-3">{{ t('procurement.order.title') }} {{ order?.number ?? '' }}</AppButton>
        </template>

        <p v-if="order && !order.can.receive" class="rounded-xl bg-subtle px-4 py-3 text-[13px] text-muted" role="status">{{ t('procurement.receive.not_now') }}</p>
        <form v-else-if="order" id="procurement-receive" novalidate @submit.prevent="save">
            <section class="card mb-4 grid grid-cols-1 gap-4 p-4 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('procurement.receive.date')" :error="errors.received_on?.[0]"><DateInput :id="id" v-model="form.received_on" /></AppField>
                <AppField v-slot="{ id }" :label="t('procurement.receive.delivery_note')" :error="errors.delivery_note?.[0]" optional>
                    <input :id="id" v-model="form.delivery_note" class="field-input" maxlength="80" :placeholder="t('procurement.receive.delivery_note_hint')" />
                </AppField>
            </section>
            <p v-if="errors.lines" class="mb-3 rounded-xl bg-bad-soft px-4 py-3 text-[13px] text-bad" role="alert">{{ errors.lines[0] }}</p>
            <ul class="grid gap-3">
                <li v-for="line in order.lines" :key="line.id" class="card p-4">
                    <p class="text-[15px] font-medium">{{ line.item ?? '—' }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ line.sku }}</span></p>
                    <p class="mb-3 text-[12.5px] text-muted">{{ t('procurement.receive.still_to_come', { open: formatQuantity(line.open_milli), ordered: formatQuantity(line.quantity_milli), unit: unitNameOf(look, line.item_id) }) }}</p>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="grid gap-1 text-[12.5px] text-muted">{{ t('procurement.receive.came_in') }}
                            <input v-model="form.lines[line.id].quantity" inputmode="decimal" class="field-input tabular h-12 text-end text-[17px] text-fg" dir="ltr" />
                        </label>
                        <label class="grid gap-1 text-[12.5px] text-muted">{{ t('procurement.receive.rejected') }}
                            <input v-model="form.lines[line.id].rejected" inputmode="decimal" class="field-input tabular h-12 text-end text-[17px] text-fg" dir="ltr" placeholder="0" />
                        </label>
                        <template v-if="tracks(line.item_id)">
                            <input v-model="form.lines[line.id].batch_number" class="field-input font-mono" dir="ltr" maxlength="60" :placeholder="t('procurement.receive.batch')" :aria-label="t('procurement.receive.batch')" />
                            <DateInput v-model="form.lines[line.id].expires_on" :aria-label="t('procurement.receive.expires')" />
                        </template>
                    </div>
                    <p v-if="firstError(errors, `line.${line.id}`)" class="mt-2 text-[12.5px] text-bad" role="alert">{{ firstError(errors, `line.${line.id}`) }}</p>
                </li>
            </ul>
            <div class="sticky bottom-0 mt-4 bg-surface py-3">
                <AppButton type="submit" form="procurement-receive" variant="primary" size="lg" class="w-full" :icon="PackageCheck" :loading="saving">{{ t('procurement.receive.save') }}</AppButton>
            </div>
        </form>
    </PageFrame>
</template>
