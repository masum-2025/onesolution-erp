<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, FileText, MoveRight, PackageSearch, PackageX, Pencil, QrCode, Trash2, Undo2, Upload, UserRoundPlus, Wrench } from 'lucide-vue-next';
import { AppBadge, AppButton, AppTabs, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney } from '@/lib/format';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { useAssetsSetup } from '../setup';
import { conditionTone, disposalTone, monthText, nameOf, sendOrKeep, statusTone, wornPercent } from '../lib';
import AssetDialog from '../components/AssetDialog.vue';
import DisposalDialog from '../components/DisposalDialog.vue';
import HandoverDialog from '../components/HandoverDialog.vue';
import MoveDialog from '../components/MoveDialog.vue';
import RepairDialog from '../components/RepairDialog.vue';

/**
 * One asset: what it is, where, who has it, what it cost and is worth now
 * (a bar of how much value it has lost), its bill or photo, and every step
 * of its life (hand-overs, moves, repairs, depreciation, disposal). The
 * buttons follow what the person may do and what the asset allows.
 */
const api = assetsApi(currentOrganization().id);
const setup = useAssetsSetup();
const route = useRoute();
const router = useRouter();
const view = useResource(() => api.asset(route.params.id));
const asset = computed(() => view.data.value?.data ?? null);
const can = computed(() => view.data.value?.meta?.can ?? {});
const history = computed(() => asset.value?.history ?? {});
const live = computed(() => asset.value && asset.value.status !== 'disposed');
const money = (amount) => formatMoney({ amount, currency: asset.value?.currency });
const worn = computed(() => wornPercent(asset.value));

const dialog = ref('');
const done = () => {
    dialog.value = '';
    view.reload();
};

const tab = ref('handovers');
const tabs = computed(() => [
    { key: 'handovers', label: t('fixed_assets.asset.tab_handovers'), count: history.value.assignments?.length ?? 0 },
    { key: 'moves', label: t('fixed_assets.asset.tab_moves'), count: history.value.moves?.length ?? 0 },
    { key: 'repairs', label: t('fixed_assets.asset.tab_repairs'), count: history.value.maintenance?.length ?? 0 },
    { key: 'depreciation', label: t('fixed_assets.asset.tab_depreciation'), count: history.value.depreciation?.length ?? 0 },
    { key: 'disposals', label: t('fixed_assets.asset.tab_disposals'), count: history.value.disposals?.length ?? 0 },
]);

const busy = ref('');
async function takeBack() {
    const yes = await confirmAction({ title: t('fixed_assets.handover.back_title'), message: t('fixed_assets.handover.back_text', { name: asset.value.holder?.name ?? '' }), confirmLabel: t('fixed_assets.handover.take_back') });
    if (!yes) return;
    busy.value = 'return';
    try {
        const sent = await sendOrKeep(() => api.receive(asset.value.id, { condition: asset.value.condition }), { action: 'return', tag: asset.value.tag_no, condition: asset.value.condition });
        toast.success(t(sent.sent ? 'fixed_assets.handover.taken_back' : 'fixed_assets.handover.kept'));
        view.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = '';
    }
}

async function remove() {
    const yes = await confirmAction({ title: t('fixed_assets.asset.remove_title'), message: t('fixed_assets.asset.remove_text', { tag: asset.value.tag_no }), confirmLabel: t('fixed_assets.actions.remove'), danger: true });
    if (!yes) return;
    try {
        await api.removeAsset(asset.value.id);
        toast.success(t('fixed_assets.asset.removed'));
        router.push({ name: 'fixed-assets' });
    } catch (error) {
        toast.error(error.message);
    }
}

const file = ref(null);
async function upload(event) {
    const picked = event.target.files?.[0];
    event.target.value = '';
    if (!picked) return;
    busy.value = 'document';
    try {
        await api.setDocument(asset.value.id, picked);
        toast.success(t('fixed_assets.asset.document_saved'));
        view.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = '';
    }
}
async function openDocument() {
    const tabWindow = window.open('', '_blank');
    if (tabWindow) tabWindow.opener = null;
    try {
        const url = (await api.documentLink(asset.value.id)).data.url;
        if (tabWindow) tabWindow.location.href = url;
        else window.location.href = url;
    } catch (error) {
        tabWindow?.close();
        toast.error(error.message);
    }
}
</script>

<template>
    <PageFrame guide="fixed_assets.guide.asset" :guide-settings="{ name: 'module-settings', params: { module: 'fixed_assets' } }" :title="asset ? nameOf(asset.name) : ''" :description="asset ? `${asset.tag_no} · ${nameOf(asset.category?.name)}` : ''" :resource="view" :not-found="{ icon: PackageSearch, title: t('fixed_assets.asset.not_found') }" width="lg">
        <template #before>
            <AppButton variant="ghost" size="sm" :icon="ArrowLeft" class="print:hidden" @click="router.push({ name: 'fixed-assets' })">{{ t('fixed_assets.asset.back') }}</AppButton>
        </template>
        <template v-if="asset" #actions>
            <AppButton :icon="QrCode" @click="router.push({ name: 'fixed-assets-labels', query: { ids: asset.id } })">{{ t('fixed_assets.asset.print_tag') }}</AppButton>
            <AppButton v-if="live && can.manage" :icon="Pencil" @click="dialog = 'edit'">{{ t('fixed_assets.actions.edit') }}</AppButton>
        </template>

        <template v-if="asset">
            <div class="mb-4 flex flex-wrap gap-1.5">
                <AppBadge :tone="statusTone(asset.status)">{{ t(`fixed_assets.status.${asset.status}`) }}</AppBadge>
                <AppBadge :tone="conditionTone(asset.condition)">{{ t(`fixed_assets.condition.${asset.condition}`) }}</AppBadge>
                <AppBadge v-if="asset.in_books" tone="outline">{{ t('fixed_assets.asset.in_books') }}</AppBadge>
            </div>

            <div class="grid gap-4 lg:grid-cols-2">
                <section class="card space-y-3 p-4">
                    <h2 class="text-[15px] font-semibold text-fg">{{ t('fixed_assets.asset.where_who') }}</h2>
                    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 text-[13.5px]">
                        <dt class="text-muted">{{ t('fixed_assets.fields.unit') }}</dt><dd>{{ setup.unitName(asset.unit_id) || '—' }}</dd>
                        <dt class="text-muted">{{ t('fixed_assets.fields.location') }}</dt><dd>{{ asset.location || '—' }}</dd>
                        <dt class="text-muted">{{ t('fixed_assets.fields.holder') }}</dt><dd>{{ asset.holder ? `${asset.holder.name} (${t(`fixed_assets.holder.${asset.holder.type}`)})` : t('fixed_assets.asset.nobody') }}</dd>
                        <dt class="text-muted">{{ t('fixed_assets.fields.serial') }}</dt><dd class="tabular">{{ asset.serial_no || '—' }}</dd>
                        <dt class="text-muted">{{ t('fixed_assets.fields.supplier') }}</dt><dd>{{ asset.supplier || '—' }}</dd>
                        <dt class="text-muted">{{ t('fixed_assets.fields.warranty_until') }}</dt><dd>{{ asset.warranty_until ? formatDate(asset.warranty_until) : '—' }}</dd>
                    </dl>
                    <div v-if="live" class="flex flex-wrap gap-2 print:hidden">
                        <AppButton v-if="can.assign && !asset.holder" variant="primary" :icon="UserRoundPlus" @click="dialog = 'handover'">{{ t('fixed_assets.handover.give') }}</AppButton>
                        <AppButton v-if="can.assign && asset.holder" variant="primary" :icon="Undo2" :loading="busy === 'return'" @click="takeBack">{{ t('fixed_assets.handover.take_back') }}</AppButton>
                        <AppButton v-if="can.manage" :icon="MoveRight" @click="dialog = 'move'">{{ t('fixed_assets.move.button') }}</AppButton>
                        <AppButton v-if="can.manage" :icon="Wrench" @click="dialog = 'repair'">{{ t('fixed_assets.repair.button') }}</AppButton>
                    </div>
                </section>

                <section class="card space-y-3 p-4">
                    <h2 class="text-[15px] font-semibold text-fg">{{ t('fixed_assets.asset.value') }}</h2>
                    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 text-[13.5px]">
                        <dt class="text-muted">{{ t('fixed_assets.fields.acquired_on') }}</dt><dd>{{ formatDate(asset.acquired_on) }} · {{ t(`fixed_assets.paid_by.${asset.paid_by}`) }}</dd>
                        <dt class="text-muted">{{ t('fixed_assets.fields.cost') }}</dt><dd class="tabular">{{ money(asset.cost_minor) }}</dd>
                        <dt class="text-muted">{{ t('fixed_assets.fields.accumulated') }}</dt><dd class="tabular">{{ money(asset.accumulated_minor) }}</dd>
                        <dt class="text-muted">{{ t('fixed_assets.fields.book_value') }}</dt><dd class="font-semibold tabular">{{ money(asset.book_value_minor) }}</dd>
                        <dt class="text-muted">{{ t('fixed_assets.fields.method') }}</dt>
                        <dd>{{ asset.method === 'straight_line' ? t('fixed_assets.assets.terms_line', { months: asset.life_months }) : t('fixed_assets.assets.terms_falling', { percent: asset.rate_bp / 100 }) }}</dd>
                        <dt class="text-muted">{{ t('fixed_assets.asset.posted_to') }}</dt><dd>{{ asset.depreciated_to ? formatDate(asset.depreciated_to) : t('fixed_assets.asset.not_yet') }}</dd>
                    </dl>
                    <div>
                        <div class="h-2 overflow-hidden rounded-full bg-surface-2" role="meter" :aria-valuenow="worn" aria-valuemin="0" aria-valuemax="100" :aria-label="t('fixed_assets.asset.worn', { percent: worn })">
                            <div class="h-full rounded-full bg-brand" :style="{ inlineSize: `${worn}%` }" />
                        </div>
                        <p class="mt-1 text-[12px] text-muted">{{ t('fixed_assets.asset.worn', { percent: worn }) }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2 print:hidden">
                        <AppButton v-if="asset.has_document" :icon="FileText" @click="openDocument">{{ t('fixed_assets.asset.open_document') }}</AppButton>
                        <template v-if="live && can.manage">
                            <AppButton :icon="Upload" :loading="busy === 'document'" @click="file.click()">{{ t(asset.has_document ? 'fixed_assets.asset.replace_document' : 'fixed_assets.asset.add_document') }}</AppButton>
                            <input ref="file" type="file" class="hidden" accept="application/pdf,image/jpeg,image/png,image/webp" @change="upload" />
                        </template>
                        <AppButton v-if="live && can.dispose" variant="danger-soft" :icon="PackageX" @click="dialog = 'dispose'">{{ t('fixed_assets.dispose.button') }}</AppButton>
                        <AppButton v-if="live && can.manage && !asset.in_books && !(history.assignments ?? []).length" variant="ghost" :icon="Trash2" @click="remove">{{ t('fixed_assets.actions.remove') }}</AppButton>
                    </div>
                </section>
            </div>

            <p v-if="asset.note" class="card mt-4 p-4 text-[13.5px] text-fg-2">{{ asset.note }}</p>

            <section class="card mt-4 p-4">
                <AppTabs v-model="tab" :tabs="tabs" :label="t('fixed_assets.asset.history')" />
                <ul v-if="tab === 'handovers'" class="mt-3 divide-y divide-line text-[13.5px]">
                    <li v-for="row in history.assignments" :key="row.id" class="flex flex-wrap justify-between gap-2 py-2">
                        <span>{{ row.holder.name }} <span class="text-muted">· {{ t(`fixed_assets.holder.${row.holder.type}`) }}</span></span>
                        <span class="text-fg-2">
                            {{ formatDate(row.assigned_on) }} → {{ row.returned_on ? formatDate(row.returned_on) : t('fixed_assets.asset.still_out') }}
                            <AppBadge v-if="row.condition_in" class="ms-1" :tone="conditionTone(row.condition_in)">{{ t(`fixed_assets.condition.${row.condition_in}`) }}</AppBadge>
                        </span>
                    </li>
                    <li v-if="!history.assignments?.length" class="py-2 text-muted">{{ t('fixed_assets.asset.none_yet') }}</li>
                </ul>
                <ul v-else-if="tab === 'moves'" class="mt-3 divide-y divide-line text-[13.5px]">
                    <li v-for="row in history.moves" :key="row.id" class="flex flex-wrap justify-between gap-2 py-2">
                        <span>{{ [setup.unitName(row.from_unit_id), row.from_location].filter(Boolean).join(' · ') || '—' }} → {{ [setup.unitName(row.to_unit_id), row.to_location].filter(Boolean).join(' · ') }}</span>
                        <span class="text-fg-2">{{ formatDate(row.moved_on) }}</span>
                    </li>
                    <li v-if="!history.moves?.length" class="py-2 text-muted">{{ t('fixed_assets.asset.none_yet') }}</li>
                </ul>
                <ul v-else-if="tab === 'repairs'" class="mt-3 divide-y divide-line text-[13.5px]">
                    <li v-for="row in history.maintenance" :key="row.id" class="flex flex-wrap justify-between gap-2 py-2">
                        <span>{{ t(`fixed_assets.repair_kind.${row.kind}`) }}: {{ row.description }} <span v-if="row.vendor" class="text-muted">· {{ row.vendor }}</span></span>
                        <span class="text-fg-2 tabular">{{ formatDate(row.done_on) }} · {{ formatMoney({ amount: row.cost_minor, currency: row.currency }) }}</span>
                    </li>
                    <li v-if="!history.maintenance?.length" class="py-2 text-muted">{{ t('fixed_assets.asset.none_yet') }}</li>
                </ul>
                <ul v-else-if="tab === 'depreciation'" class="mt-3 divide-y divide-line text-[13.5px]">
                    <li v-for="row in history.depreciation" :key="row.period" class="flex justify-between gap-2 py-2">
                        <span>{{ monthText(row.period) }}</span>
                        <span class="tabular text-fg-2">{{ money(row.amount_minor) }} · {{ t('fixed_assets.asset.lost_so_far', { amount: money(row.accumulated_minor) }) }}</span>
                    </li>
                    <li v-if="!history.depreciation?.length" class="py-2 text-muted">{{ t('fixed_assets.asset.none_yet') }}</li>
                </ul>
                <ul v-else class="mt-3 divide-y divide-line text-[13.5px]">
                    <li v-for="row in history.disposals" :key="row.id" class="flex flex-wrap justify-between gap-2 py-2">
                        <span>{{ t(`fixed_assets.disposal_kind.${row.kind}`) }}: {{ row.reason }}</span>
                        <span><AppBadge :tone="disposalTone(row.status)">{{ t(`fixed_assets.disposal_status.${row.status}`) }}</AppBadge></span>
                    </li>
                    <li v-if="!history.disposals?.length" class="py-2 text-muted">{{ t('fixed_assets.asset.none_yet') }}</li>
                </ul>
            </section>

            <AssetDialog :open="dialog === 'edit'" :asset="asset" @close="dialog = ''" @saved="done" @conflict="done" />
            <HandoverDialog :open="dialog === 'handover'" :asset="asset" @close="dialog = ''" @saved="done" />
            <MoveDialog :open="dialog === 'move'" :asset="asset" @close="dialog = ''" @saved="done" />
            <RepairDialog :open="dialog === 'repair'" :asset="asset" @close="dialog = ''" @saved="done" />
            <DisposalDialog :open="dialog === 'dispose'" :asset="asset" @close="dialog = ''" @saved="done" />
        </template>
    </PageFrame>
</template>
