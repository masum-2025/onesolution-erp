<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Check, PackageX, X } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, AppSegmented, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { fetchPages } from '@/lib/pageExport';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney } from '@/lib/format';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { disposalTone, nameOf } from '../lib';

/**
 * Selling and writing off: requests waiting first. Who approves sees the
 * book value and the gain or loss, and approves or refuses with a note;
 * never their own request (the server checks it again).
 */
const api = assetsApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const status = computed({
    get: () => (typeof route.query.status === 'string' ? route.query.status : 'pending'),
    set: (value) => router.replace({ query: { ...route.query, status: value === 'pending' ? undefined : value, page: undefined } }),
});
const page = computed(() => Number(route.query.page ?? 1) || 1);
const query = () => ({ status: status.value === 'all' ? undefined : status.value, page: page.value });
const list = useResource(() => api.disposals(query()));
watch(() => [route.query.status, route.query.page], () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
const money = (amount, currency) => formatMoney({ amount: Math.abs(amount ?? 0), currency });
const gainOf = (row) => row.gain_minor ?? (row.proceeds_minor - (row.asset?.book_value_minor ?? 0));

const deciding = ref(null);
const decision = ref('approve');
const note = ref('');
const noteError = ref('');
const saving = ref(false);
function decide(row, kind) {
    deciding.value = row;
    decision.value = kind;
    note.value = '';
    noteError.value = '';
}
async function send() {
    if (decision.value === 'reject' && note.value.trim().length < 3) {
        noteError.value = t('fixed_assets.disposals.note_needed');
        return;
    }
    saving.value = true;
    try {
        if (decision.value === 'approve') await api.approve(deciding.value.id, note.value.trim());
        else await api.reject(deciding.value.id, note.value.trim());
        toast.success(t(decision.value === 'approve' ? 'fixed_assets.disposals.approved' : 'fixed_assets.disposals.rejected'));
        deciding.value = null;
        list.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}

const exported = computed(() => ({
    module: 'fixed_assets',
    page: 'fixed_assets.disposals',
    columns: [
        { key: 'tag', label: t('fixed_assets.fields.tag'), value: (row) => row.asset?.tag_no ?? '' },
        { key: 'name', label: t('fixed_assets.fields.name'), value: (row) => nameOf(row.asset?.name) },
        { key: 'kind', label: t('fixed_assets.fields.disposal_kind'), value: (row) => t(`fixed_assets.disposal_kind.${row.kind}`) },
        { key: 'disposed_on', label: t('fixed_assets.fields.disposed_on'), type: 'date' },
        { key: 'proceeds_minor', label: t('fixed_assets.fields.proceeds'), type: 'money' },
        { key: 'gain_minor', label: t('fixed_assets.disposals.gain_or_loss'), type: 'money' },
        { key: 'status', label: t('fixed_assets.fields.status'), value: (row) => t(`fixed_assets.disposal_status.${row.status}`) },
        { key: 'reason', label: t('fixed_assets.fields.reason') },
    ],
    fetchAll: (maxRows) => fetchPages((number) => api.disposals({ ...query(), page: number }), maxRows),
}));
</script>

<template>
    <PageFrame guide="fixed_assets.guide.disposals" :guide-settings="{ name: 'module-settings', params: { module: 'fixed_assets' } }" :title="t('fixed_assets.disposals.title')" :description="t('fixed_assets.disposals.text')" width="lg" :export="exported">
        <AppSegmented v-model="status" class="mb-4 print:hidden" :options="['pending', 'approved', 'rejected', 'all'].map((value) => ({ value, label: t(`fixed_assets.disposals.show_${value}`) }))" :label="t('fixed_assets.disposals.show')" />

        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="4" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="PackageX" :title="t(status === 'pending' ? 'fixed_assets.disposals.none_waiting' : 'fixed_assets.disposals.empty_title')" :text="t('fixed_assets.disposals.empty_text')" />
        </div>
        <template v-else>
            <ul class="space-y-3">
                <li v-for="row in rows" :key="row.id" class="card p-4">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <RouterLink :to="{ name: 'fixed-assets-asset', params: { id: row.asset_id } }" class="font-medium text-fg hover:text-brand">{{ nameOf(row.asset?.name) }}</RouterLink>
                            <span class="ms-1 text-[12px] text-muted tabular" dir="ltr">{{ row.asset?.tag_no }}</span>
                            <p class="text-[13px] text-fg-2">{{ t(`fixed_assets.disposal_kind.${row.kind}`) }} · {{ formatDate(row.disposed_on) }} · {{ row.reason }}</p>
                        </div>
                        <AppBadge :tone="disposalTone(row.status)">{{ t(`fixed_assets.disposal_status.${row.status}`) }}</AppBadge>
                    </div>
                    <p class="mt-2 text-[13px] text-fg-2">
                        {{ t('fixed_assets.disposals.received', { amount: money(row.proceeds_minor, row.currency) }) }}
                        · {{ t('fixed_assets.dispose.book_value', { amount: money(row.book_value_minor ?? row.asset?.book_value_minor, row.currency) }) }}
                        · <strong :class="gainOf(row) < 0 ? 'text-bad' : 'text-ok'">{{ t(gainOf(row) < 0 ? 'fixed_assets.dispose.loss' : 'fixed_assets.dispose.gain', { amount: money(gainOf(row), row.currency) }) }}</strong>
                    </p>
                    <p v-if="row.decision_note" class="mt-1 text-[12.5px] text-muted">{{ t('fixed_assets.disposals.note_was', { note: row.decision_note }) }}</p>
                    <div v-if="row.can_decide" class="mt-3 flex gap-2 print:hidden">
                        <AppButton variant="primary" size="sm" :icon="Check" @click="decide(row, 'approve')">{{ t('fixed_assets.disposals.approve') }}</AppButton>
                        <AppButton size="sm" :icon="X" @click="decide(row, 'reject')">{{ t('fixed_assets.disposals.reject') }}</AppButton>
                    </div>
                </li>
            </ul>
            <ListPager class="mt-4 print:hidden" :page="page" :pages="meta.last_page ?? 1" @go="(to) => router.replace({ query: { ...route.query, page: to > 1 ? to : undefined } })" />
        </template>

        <AppDialog :open="!!deciding" :tone="decision === 'approve' ? 'warn' : 'brand'" :title="t(decision === 'approve' ? 'fixed_assets.disposals.approve_title' : 'fixed_assets.disposals.reject_title', { tag: deciding?.asset?.tag_no ?? '' })" :description="t(decision === 'approve' ? 'fixed_assets.disposals.approve_text' : 'fixed_assets.disposals.reject_text')" @close="deciding = null">
            <form id="fixed-asset-decision" @submit.prevent="send">
                <AppField v-slot="{ id }" :label="t('fixed_assets.disposals.note')" :error="noteError" :optional="decision === 'approve'">
                    <textarea :id="id" v-model="note" class="field-input" rows="2" maxlength="500" />
                </AppField>
            </form>
            <template #footer>
                <AppButton @click="deciding = null">{{ t('fixed_assets.actions.cancel') }}</AppButton>
                <AppButton type="submit" form="fixed-asset-decision" :variant="decision === 'approve' ? 'danger' : 'primary'" :loading="saving">{{ t(decision === 'approve' ? 'fixed_assets.disposals.approve' : 'fixed_assets.disposals.reject') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
