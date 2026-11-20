<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, Ban, CheckCircle2, PackageX, PauseCircle, ShieldAlert } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { formatMilli } from '../lib';
import { useFactorySetup } from '../setup';
import CapaHint from '../components/qc/CapaHint.vue';
import { decisionTone, per100 } from '../incoming';

/**
 * One incoming inspection: the lot, each roll's points (4-point) or the
 * sample's defects, the result, and the decision. QC rejects or holds a
 * failed lot; only a factory manager accepts it or lets it be used with a
 * deviation (the server checks again). A wrong inspection is voided with a
 * reason; its rolls are no longer flagged in the cutting room.
 */
const api = factoryApi(currentOrganization().id);
const route = useRoute();
const setup = useFactorySetup();
const view = useResource(() => api.incoming(route.params.id));
const row = computed(() => view.data.value?.data ?? null);
const meta = computed(() => view.data.value?.meta ?? null);
const typeName = (id) => meta.value?.defect_types.find((type) => type.id === id)?.name ?? '—';
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });
const units = computed(() => row.value?.basis === 'sq_m' ? { width: t('factory_erp.incoming.cm'), length: t('factory_erp.incoming.metres') } : { width: t('factory_erp.incoming.inches'), length: t('factory_erp.incoming.yards') });
const live = computed(() => row.value && !row.value.voided_at);

// The decision: what each person may press.
const choices = computed(() => {
    if (!live.value || !setup.can('qc')) return [];
    const manager = meta.value?.can_decide_failed === true;
    const failed = row.value.result === 'fail';
    return [
        { key: 'accept', icon: CheckCircle2, allowed: !failed || manager },
        { key: 'deviation', icon: ShieldAlert, allowed: failed && manager },
        { key: 'hold', icon: PauseCircle, allowed: true },
        { key: 'reject', icon: PackageX, allowed: true },
    ].filter((choice) => choice.allowed && choice.key !== row.value.decision);
});
const deciding = ref(null);
const note = ref('');
const busy = ref(false);
const needsNote = computed(() => deciding.value && deciding.value !== 'accept');
async function decide() {
    busy.value = true;
    try {
        view.data.value = { ...view.data.value, data: (await api.decideIncoming(row.value.id, { base_version: row.value.version, decision: deciding.value, ...(note.value.trim() ? { note: note.value.trim() } : {}) })).data };
        toast.success(t('factory_erp.incoming.decided', { decision: t(`factory_erp.incoming.decisions.${deciding.value}`) }));
        deciding.value = null;
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
const voiding = ref(false);
const reason = ref('');
async function voidIt() {
    busy.value = true;
    try {
        view.data.value = { ...view.data.value, data: (await api.voidIncoming(row.value.id, { base_version: row.value.version, reason: reason.value.trim() })).data };
        toast.success(t('factory_erp.incoming.voided_done'));
        voiding.value = false;
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <PageFrame :title="row ? t('factory_erp.incoming.title_of', { number: row.number }) : t('factory_erp.incoming.title')" :description="row ? `${row.item?.name ?? ''} · ${row.supplier?.name ?? t('factory_erp.incoming.no_supplier')}` : ''"
        :resource="view" width="lg" guide="factory_erp.guide.incoming" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }">
        <template v-if="row" #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'fac-incoming' }">{{ t('factory_erp.incoming.all') }}</AppButton>
            <AppBadge v-if="row.voided_at" tone="neutral">{{ t('factory_erp.incoming.voided') }}</AppBadge>
            <template v-else>
                <AppBadge :tone="row.result === 'pass' ? 'ok' : 'bad'" dot>{{ t(`factory_erp.incoming.results.${row.result}`) }}</AppBadge>
                <AppBadge :tone="decisionTone(row.decision)">{{ row.decision ? t(`factory_erp.incoming.decisions.${row.decision}`) : t('factory_erp.incoming.waiting') }}</AppBadge>
            </template>
        </template>
        <template v-if="row">
            <CapaHint v-if="meta?.capa" class="mb-5" :hint="meta.capa"
                :source="{ kind: 'incoming', id: row.id, title: t('factory_erp.capas.suggest_incoming', { number: row.number, item: row.item?.name ?? '' }),
                    problem: t('factory_erp.capas.suggest_incoming_problem', { defects: row.defects, sample: row.sample, supplier: row.supplier?.name ?? t('factory_erp.incoming.no_supplier') }) }" />
            <section class="card p-5">
                <dl class="grid gap-x-6 gap-y-3 text-[13px] sm:grid-cols-3">
                    <div><dt class="text-muted">{{ t('factory_erp.incoming.method') }}</dt><dd class="font-medium text-fg">{{ t(`factory_erp.incoming.methods.${row.method}`) }}</dd></div>
                    <div><dt class="text-muted">{{ t('factory_erp.incoming.inspected_on') }}</dt><dd class="font-medium text-fg">{{ day(row.inspected_on) }}</dd></div>
                    <div><dt class="text-muted">{{ t('factory_erp.incoming.item') }}</dt><dd class="font-medium text-fg"><span class="font-mono text-muted" dir="ltr">{{ row.item?.sku }}</span> {{ row.item?.name ?? '—' }}</dd></div>
                    <div><dt class="text-muted">{{ t('factory_erp.incoming.receipt') }}</dt><dd class="font-medium text-fg" dir="ltr">{{ row.receipt_number ?? '—' }}</dd></div>
                    <div><dt class="text-muted">{{ t('factory_erp.incoming.lot_no') }}</dt><dd class="font-medium text-fg">{{ row.lot_no ?? '—' }}</dd></div>
                    <div><dt class="text-muted">{{ t(row.method === 'four_point' ? 'factory_erp.incoming.rolls_checked' : 'factory_erp.incoming.sample_checked') }}</dt>
                        <dd class="tabular font-medium text-fg">{{ t('factory_erp.incoming.of_lot', { sample: formatNumber(row.sample), lot: formatNumber(row.lot_size) }) }}</dd></div>
                    <div v-if="row.method === 'four_point'"><dt class="text-muted">{{ t('factory_erp.incoming.per_100') }}</dt>
                        <dd class="tabular font-medium text-fg">{{ t('factory_erp.incoming.points_short', { value: per100(row.points_per_100_bp), max: row.points_max }) }} · {{ t(`factory_erp.incoming.basis.${row.basis}`) }}</dd></div>
                    <div v-else-if="row.method === 'aql'"><dt class="text-muted">{{ t('factory_erp.incoming.defects') }}</dt>
                        <dd class="tabular font-medium text-fg">{{ t('factory_erp.incoming.defects_accept', { defects: formatNumber(row.defects), accept: formatNumber(row.accept), aql: row.aql }) }}</dd></div>
                    <div v-else><dt class="text-muted">{{ t('factory_erp.incoming.defects') }}</dt><dd class="tabular font-medium text-fg">{{ formatNumber(row.defects) }}</dd></div>
                </dl>
                <p v-if="row.note" class="mt-3 text-[13px] text-muted">{{ row.note }}</p>
                <p v-if="row.decision_note" class="mt-2 text-[13px] text-fg">{{ t('factory_erp.incoming.decision_because', { reason: row.decision_note }) }}</p>
                <p v-if="row.voided_at" class="mt-2 text-[13px] text-bad">{{ t('factory_erp.downtime.voided_because', { reason: row.void_reason }) }}</p>
            </section>

            <section v-if="row.rolls?.length" class="card mt-4 overflow-x-auto">
                <table class="w-full text-[13px]">
                    <caption class="sr-only">{{ t('factory_erp.incoming.rolls') }}</caption>
                    <thead class="text-muted">
                        <tr>
                            <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('factory_erp.incoming.roll_no') }}</th>
                            <th scope="col" class="px-3 py-2 text-start font-medium">{{ t('factory_erp.incoming.shade') }}</th>
                            <th scope="col" class="px-3 py-2 text-end font-medium">{{ t('factory_erp.incoming.width_in', { unit: units.width }) }}</th>
                            <th scope="col" class="px-3 py-2 text-end font-medium">{{ t('factory_erp.incoming.length_in', { unit: units.length }) }}</th>
                            <th scope="col" class="px-3 py-2 text-end font-medium">{{ t('factory_erp.incoming.points') }}</th>
                            <th scope="col" class="px-3 py-2 text-end font-medium">{{ t('factory_erp.incoming.per_100') }}</th>
                            <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('factory_erp.incoming.defects') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="roll in row.rolls" :key="roll.id">
                            <td class="px-4 py-2 font-medium" dir="ltr">{{ roll.roll_no }}</td>
                            <td class="px-3 py-2">{{ roll.shade ?? '—' }}</td>
                            <td class="tabular px-3 py-2 text-end">{{ formatMilli(roll.width_milli) }}</td>
                            <td class="tabular px-3 py-2 text-end">{{ formatMilli(roll.length_milli) }}</td>
                            <td class="tabular px-3 py-2 text-end">{{ formatNumber(roll.points) }}</td>
                            <td class="px-3 py-2 text-end"><AppBadge :tone="roll.result === 'pass' ? 'ok' : 'bad'" dot>{{ per100(roll.points_per_100_bp) }}</AppBadge></td>
                            <td class="px-4 py-2 text-muted">{{ roll.by_type.map((found) => `${typeName(found.defect_type_id)} ${formatNumber(found.count)}`).join(' · ') || '—' }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section v-if="row.by_type?.length" class="card mt-4 p-5">
                <h2 class="mb-3 text-[14px] font-semibold text-fg">{{ t('factory_erp.incoming.by_type') }}</h2>
                <ul class="space-y-1.5 text-[13px]">
                    <li v-for="found in row.by_type" :key="found.defect_type_id" class="flex gap-3">
                        <span class="flex-1">{{ typeName(found.defect_type_id) }}</span>
                        <span class="tabular font-medium">{{ formatNumber(found.count) }}</span>
                        <span v-if="found.points !== null" class="tabular w-24 text-end text-muted">{{ t('factory_erp.incoming.points_n', { n: formatNumber(found.points) }) }}</span>
                    </li>
                </ul>
            </section>

            <section v-if="live && setup.can('qc')" class="card mt-4 flex flex-wrap items-center gap-2 p-4">
                <span class="me-auto text-[13px] text-muted">{{ row.result === 'fail' && !meta?.can_decide_failed ? t('factory_erp.incoming.failed_manager_hint') : t('factory_erp.incoming.decide_hint') }}</span>
                <AppButton v-for="choice in choices" :key="choice.key" :variant="choice.key === 'reject' ? 'danger-soft' : 'secondary'" :icon="choice.icon" @click="deciding = choice.key; note = ''">
                    {{ t(`factory_erp.incoming.do.${choice.key}`) }}
                </AppButton>
                <AppButton variant="danger-soft" :icon="Ban" @click="voiding = true; reason = ''">{{ t('factory_erp.incoming.void') }}</AppButton>
            </section>
        </template>

        <AppDialog :open="deciding !== null" :tone="deciding === 'reject' ? 'bad' : undefined" confirm :title="deciding ? t(`factory_erp.incoming.do.${deciding}`) : ''" :description="deciding ? t(`factory_erp.incoming.do_text.${deciding}`) : ''" @close="deciding = null">
            <AppField v-slot="{ id }" :label="t(needsNote ? 'factory_erp.incoming.reason' : 'factory_erp.downtime.note')">
                <input :id="id" v-model="note" class="field-input" maxlength="300" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="deciding = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton :variant="deciding === 'reject' ? 'danger' : 'primary'" :loading="busy" :disabled="needsNote && note.trim().length < 3" @click="decide">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>
        <AppDialog :open="voiding" tone="bad" confirm :icon="Ban" :title="t('factory_erp.incoming.void')" :description="t('factory_erp.incoming.void_text')" @close="voiding = false">
            <AppField v-slot="{ id }" :label="t('factory_erp.incoming.reason')">
                <input :id="id" v-model="reason" class="field-input" maxlength="300" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="voiding = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="danger" :loading="busy" :disabled="reason.trim().length < 3" @click="voidIt">{{ t('factory_erp.incoming.void') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
