<script setup>
import { computed, ref } from 'vue';
import { BadgeCheck, Ban, HandCoins, Plus } from 'lucide-vue-next';
import { DateInput, MoneyInput, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';

/**
 * Cash incentive claims on realised export document sets: the base and the
 * claim worked out by the server at the company's rule percent; filed,
 * then received (what the bank paid) or rejected (why).
 */
const api = factoryApi(currentOrganization().id);
const status = ref('all');
const statusOptions = computed(() => ['all', 'filed', 'received', 'rejected'].map((value) => ({ value, label: t(`factory_erp.incentives.filters.${value}`) })));
const view = useResource(() => api.incentives(status.value === 'all' ? {} : { status: status.value }));
const claims = computed(() => view.data.value?.data ?? []);
const meta = computed(() => view.data.value?.meta ?? {});
const canFile = computed(() => meta.value.can?.commercial === true);
const percent = computed(() => Number(meta.value.percent ?? 0));
const day = (date) => (date ? formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' }) : '—');
const money = (minor, currency) => formatMoney({ amount: minor, currency });
const tones = { filed: 'info', received: 'ok', rejected: 'bad' };
const busy = ref(false);
async function run(call, done) {
    busy.value = true;
    try {
        await call();
        toast.success(done);
        view.reload();
        return true;
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('factory_erp.conflict'));
            view.reload();
            return false;
        }
        toast.error(Object.values(error.errors ?? {})[0]?.[0] ?? error.message);
        return false;
    } finally {
        busy.value = false;
    }
}

// Filing: tick realised sets not yet claimed.
const filing = ref(false);
const picked = ref([]);
const filedOn = ref('');
const note = ref('');
function startFiling() {
    picked.value = (meta.value.claimable ?? []).map((row) => row.id);
    filedOn.value = meta.value.today ?? '';
    note.value = '';
    filing.value = true;
}
const base = computed(() => (meta.value.claimable ?? []).filter((row) => picked.value.includes(row.id)).reduce((sum, row) => sum + row.base_minor, 0));
const claim = computed(() => Math.round((base.value * Math.round(percent.value * 100)) / 10000));
async function file() {
    if (await run(() => api.fileIncentive({ export_doc_ids: picked.value, filed_on: filedOn.value, note: note.value.trim() || null }), t('factory_erp.incentives.filed_done'))) filing.value = false;
}

// Received or rejected.
const acting = ref(null); // { claim, kind }
const form = ref({});
function act(item, kind) {
    form.value = { received_on: meta.value.today ?? '', received_minor: item.claimed_minor, bank_ref: '', reason: '' };
    acting.value = { claim: item, kind };
}
const actReady = computed(() => (acting.value?.kind === 'receive' ? form.value.received_on && form.value.received_minor !== null && form.value.received_minor >= 0 : form.value.reason.trim().length >= 3));
async function finish() {
    const { claim: item, kind } = acting.value;
    const body = kind === 'receive'
        ? { received_on: form.value.received_on, received_minor: form.value.received_minor, bank_ref: form.value.bank_ref.trim() || null, base_version: item.version }
        : { reason: form.value.reason.trim(), base_version: item.version };
    if (await run(() => api.incentiveStep(item.id, kind, body), t(`factory_erp.incentives.${kind}_done`))) acting.value = null;
}

const exported = computed(() => ({
    module: 'factory_erp',
    page: 'factory_erp.incentives',
    columns: [
        { key: 'number', label: t('factory_erp.incentives.number') },
        { key: 'filed_on', label: t('factory_erp.incentives.filed_on'), type: 'date' },
        { key: 'sets', label: t('factory_erp.incentives.sets'), value: (item) => item.docs.map((row) => meta.value.sets?.[row.export_doc_id] ?? '').join(', ') },
        { key: 'base_minor', label: t('factory_erp.incentives.base'), type: 'money' },
        { key: 'claimed_minor', label: t('factory_erp.incentives.claimed'), type: 'money' },
        { key: 'received_minor', label: t('factory_erp.incentives.received'), type: 'money' },
        { key: 'status', label: t('factory_erp.export.status'), value: (item) => t(`factory_erp.incentives.statuses.${item.status}`) },
    ],
    rows: claims.value,
}));
</script>

<template>
    <PageFrame guide="factory_erp.guide.incentives" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.incentives.title')" :description="t('factory_erp.incentives.text')" width="full" :export="exported">
        <template v-if="canFile" #actions>
            <AppButton variant="primary" :icon="Plus" :disabled="!(meta.claimable ?? []).length" @click="startFiling">{{ t('factory_erp.incentives.new') }}</AppButton>
        </template>
        <p v-if="view.data.value" class="mb-4 rounded-lg bg-subtle px-4 py-2 text-[12.5px] text-muted print:hidden">
            {{ percent > 0 ? t('factory_erp.incentives.rule', { percent: formatNumber(percent) }) : t('factory_erp.incentives.rule_zero') }}
            <RouterLink :to="{ name: 'module-settings', params: { module: 'factory_erp' } }" class="text-brand hover:underline">{{ t('factory_erp.incentives.rule_link') }}</RouterLink>
        </p>
        <AppSegmented v-model="status" :options="statusOptions" class="mb-4 print:hidden" @update:model-value="view.reload()" />
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="5" />
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <section v-else-if="!claims.length" class="card"><EmptyState :icon="HandCoins" :title="t('factory_erp.incentives.empty_title')" :text="t('factory_erp.incentives.empty_text', { count: formatNumber((meta.claimable ?? []).length) })" /></section>
        <ul v-else class="card divide-y divide-line">
            <li v-for="item in claims" :key="item.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                <div class="min-w-0 flex-1">
                    <p class="font-mono text-[14px] font-semibold text-fg" dir="ltr">{{ item.number }}</p>
                    <p class="text-[12.5px] text-muted">
                        {{ t('factory_erp.incentives.line', { date: day(item.filed_on), sets: item.docs.map((row) => meta.sets?.[row.export_doc_id] ?? '').join(', '), percent: formatNumber(item.percent_bp / 100), base: money(item.base_minor, item.currency) }) }}
                    </p>
                    <p v-if="item.status === 'received'" class="text-[12.5px] text-muted">{{ t('factory_erp.incentives.received_line', { date: day(item.received_on), value: money(item.received_minor, item.currency) }) }}<template v-if="item.bank_ref"> · <span dir="ltr">{{ item.bank_ref }}</span></template></p>
                    <p v-if="item.status === 'rejected' && item.reject_reason" class="text-[12.5px] text-bad">{{ item.reject_reason }}</p>
                </div>
                <span class="tabular font-semibold">{{ money(item.claimed_minor, item.currency) }}</span>
                <AppBadge :tone="tones[item.status]" dot>{{ t(`factory_erp.incentives.statuses.${item.status}`) }}</AppBadge>
                <div v-if="canFile && item.status === 'filed'" class="flex gap-1">
                    <AppButton size="sm" variant="ghost" :icon="Ban" @click="act(item, 'reject')">{{ t('factory_erp.incentives.reject') }}</AppButton>
                    <AppButton size="sm" :icon="BadgeCheck" @click="act(item, 'receive')">{{ t('factory_erp.incentives.receive') }}</AppButton>
                </div>
            </li>
        </ul>

        <AppDialog :open="filing" size="lg" :icon="HandCoins" :title="t('factory_erp.incentives.new')" :description="t('factory_erp.incentives.new_text')" @close="filing = false">
            <fieldset>
                <legend class="mb-2 text-[13px] font-medium text-fg">{{ t('factory_erp.incentives.sets') }}</legend>
                <ul class="divide-y divide-line rounded-lg border border-line">
                    <li v-for="row in meta.claimable ?? []" :key="row.id">
                        <label class="flex items-center gap-3 px-3 py-2 text-[13px]">
                            <input v-model="picked" type="checkbox" class="size-4 accent-brand" :value="row.id" />
                            <span class="font-mono font-medium" dir="ltr">{{ row.number }}</span>
                            <span class="ms-auto tabular">{{ money(row.base_minor, meta.currency) }}</span>
                        </label>
                    </li>
                </ul>
            </fieldset>
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('factory_erp.incentives.filed_on')">
                    <DateInput :id="id" v-model="filedOn" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.realisations.note')">
                    <input :id="id" v-model="note" class="field-input" maxlength="500" />
                </AppField>
            </div>
            <p class="mt-3 rounded-lg bg-subtle px-4 py-2 text-[13px]">{{ t('factory_erp.incentives.preview', { base: money(base, meta.currency), percent: formatNumber(percent), claim: money(claim, meta.currency) }) }}</p>
            <template #footer>
                <AppButton variant="ghost" @click="filing = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!picked.length || !filedOn" @click="file">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="acting !== null" :icon="acting?.kind === 'reject' ? Ban : BadgeCheck" :title="acting ? t(`factory_erp.incentives.${acting.kind}_title`, { number: acting.claim.number }) : ''" :description="acting ? t(`factory_erp.incentives.${acting.kind}_text`, { value: money(acting.claim.claimed_minor, acting.claim.currency) }) : ''" @close="acting = null">
            <div v-if="acting?.kind === 'receive'" class="grid gap-3 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('factory_erp.incentives.received_on')">
                    <DateInput :id="id" v-model="form.received_on" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.incentives.received')">
                    <MoneyInput :id="id" v-model="form.received_minor" :currency="acting.claim.currency" />
                </AppField>
                <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('factory_erp.export_docs.bank_ref')">
                    <input :id="id" v-model="form.bank_ref" class="field-input font-mono" dir="ltr" maxlength="60" />
                </AppField>
            </div>
            <AppField v-else-if="acting" v-slot="{ id }" :label="t('factory_erp.realisations.reason')">
                <textarea :id="id" v-model="form.reason" rows="3" class="field-input" maxlength="500" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="acting = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton :variant="acting?.kind === 'reject' ? 'danger' : 'primary'" :loading="busy" :disabled="!actReady" @click="finish">{{ t('factory_erp.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
