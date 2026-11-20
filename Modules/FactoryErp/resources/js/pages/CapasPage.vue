<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ClipboardCheck, Plus } from 'lucide-vue-next';
import { DateInput, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { newOpId } from '@/lib/billing';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { capaTone } from '../lib';

/**
 * Corrective and preventive actions (CAPA): open ones first, overdue ones
 * marked; a new one with factory_erp.qc (filled in when it comes from a
 * failed check). Each opens to its detail: cause, fix, done, closed by a
 * manager who is not the owner.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const route = useRoute();
const router = useRouter();
const status = ref(typeof route.query.status === 'string' ? route.query.status : 'open');
const tabs = computed(() => ['open', 'overdue', 'done', 'closed', 'cancelled', 'all'].map((key) => ({ key, label: t(`factory_erp.capas.tabs.${key}`) })));
const list = useResource(() => api.capas(status.value === 'all' ? {} : { status: status.value }));
watch(status, () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? null);
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });

// New CAPA: from a failed check (query from the check's screen) or by hand.
const creating = ref(false);
const form = reactive({ title: '', problem: '', owner_id: '', due_on: '', source_kind: 'manual', source_id: '' });
const errors = ref({});
const busy = ref(false);
function openNew(prefill = {}) {
    Object.assign(form, { title: prefill.title ?? '', problem: prefill.problem ?? '', owner_id: '', due_on: '', source_kind: prefill.source_kind ?? 'manual', source_id: prefill.source_id ?? '' });
    errors.value = {};
    creating.value = true;
}
watch(() => route.query.new, (value) => {
    if (value === '1' && setup.can('qc')) {
        const { source_kind: kind, source_id: id, title, problem } = route.query;
        openNew({ source_kind: typeof kind === 'string' ? kind : 'manual', source_id: typeof id === 'string' ? id : '', title, problem });
        router.replace({ query: {} });
    }
}, { immediate: true });
const ready = computed(() => form.title.trim().length >= 3 && form.problem.trim().length >= 3 && form.owner_id);
async function create() {
    busy.value = true;
    errors.value = {};
    try {
        const body = {
            title: form.title.trim(), problem: form.problem.trim(), owner_id: form.owner_id, op_id: newOpId(),
            ...(form.due_on ? { due_on: form.due_on } : {}),
            ...(form.source_kind !== 'manual' && form.source_id ? { source_kind: form.source_kind, source_id: form.source_id } : {}),
        };
        const { data } = await api.createCapa(body);
        toast.success(t('factory_erp.capas.opened', { number: data.number }));
        router.push({ name: 'fac-capa', params: { id: data.id } });
    } catch (error) {
        if (error.code === 'capa_exists' && error.data?.capa_id) {
            toast.error(error.message);
            router.push({ name: 'fac-capa', params: { id: error.data.capa_id } });
            return;
        }
        errors.value = error.errors ?? {};
        toast.error(error.message);
    } finally {
        busy.value = false;
    }
}

const exported = computed(() => ({
    module: 'factory_erp',
    page: 'factory_erp.capas',
    columns: [
        { key: 'number', label: t('factory_erp.export.number') },
        { key: 'title', label: t('factory_erp.capas.title_field') },
        { key: 'source_kind', label: t('factory_erp.capas.source'), value: (row) => t(`factory_erp.capas.sources.${row.source_kind}`) },
        { key: 'owner_name', label: t('factory_erp.capas.owner') },
        { key: 'due_on', label: t('factory_erp.capas.due_on'), type: 'date' },
        { key: 'status', label: t('factory_erp.capas.status'), value: (row) => t(`factory_erp.capas.statuses.${row.overdue ? 'overdue' : row.status}`) },
        { key: 'root_cause', label: t('factory_erp.capas.root_cause') },
        { key: 'corrective', label: t('factory_erp.capas.corrective') },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="factory_erp.guide.capas" :guide-settings="{ name: 'module-settings', params: { module: 'factory_erp' } }" :title="t('factory_erp.capas.title')" :description="t('factory_erp.capas.text')" width="full" :export="exported">
        <template v-if="setup.can('qc')" #actions>
            <AppButton variant="primary" :icon="Plus" @click="openNew()">{{ t('factory_erp.capas.new') }}</AppButton>
        </template>
        <AppTabs v-model="status" :tabs="tabs" :label="t('factory_erp.capas.title')" class="mb-4" />
        <p v-if="meta?.overdue && status !== 'overdue'" class="mb-3 text-[13px] text-bad">{{ t('factory_erp.capas.overdue_count', { count: formatNumber(meta.overdue) }) }}</p>
        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <section v-else-if="!rows.length" class="card"><EmptyState :icon="ClipboardCheck" :title="t('factory_erp.capas.empty_title')" :text="t('factory_erp.capas.empty_text')" /></section>
        <ul v-else class="card divide-y divide-line">
            <li v-for="row in rows" :key="row.id">
                <RouterLink :to="{ name: 'fac-capa', params: { id: row.id } }" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 hover:bg-subtle">
                    <span class="font-mono text-[13px] font-semibold text-brand" dir="ltr">{{ row.number }}</span>
                    <span class="min-w-0 flex-1 truncate text-[13.5px] font-medium text-fg">{{ row.title }}</span>
                    <span class="text-[12.5px] text-muted">{{ t(`factory_erp.capas.sources.${row.source_kind}`) }}</span>
                    <span class="text-[12.5px] text-muted">{{ row.owner_name ?? '—' }}</span>
                    <span class="text-[12.5px]" :class="row.overdue ? 'font-semibold text-bad' : 'text-muted'">{{ t('factory_erp.capas.due', { date: day(row.due_on) }) }}</span>
                    <AppBadge :tone="capaTone(row)" dot>{{ t(`factory_erp.capas.statuses.${row.overdue ? 'overdue' : row.status}`) }}</AppBadge>
                </RouterLink>
            </li>
        </ul>

        <AppDialog :open="creating" :icon="ClipboardCheck" :title="t('factory_erp.capas.new')" :description="form.source_kind === 'manual' ? t('factory_erp.capas.new_text') : t('factory_erp.capas.new_from', { source: t(`factory_erp.capas.sources.${form.source_kind}`) })" @close="creating = false">
            <form class="grid gap-4" @submit.prevent="ready && create()">
                <AppField v-slot="{ id }" :label="t('factory_erp.capas.title_field')" :error="errors.title?.[0] ?? null">
                    <input :id="id" v-model="form.title" class="field-input" maxlength="160" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.capas.problem')" :error="errors.problem?.[0] ?? null">
                    <textarea :id="id" v-model="form.problem" class="field-input min-h-24" maxlength="2000" />
                </AppField>
                <div class="grid gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('factory_erp.capas.owner')" :error="errors.owner_id?.[0] ?? null">
                        <select :id="id" v-model="form.owner_id" class="field-input">
                            <option value="" disabled>{{ t('factory_erp.capas.pick_owner') }}</option>
                            <option v-for="person in meta?.people ?? []" :key="person.id" :value="person.id">{{ person.name }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.capas.due_on')" :hint="t('factory_erp.capas.due_hint', { days: formatNumber(meta?.due_days ?? 7) })" :error="errors.due_on?.[0] ?? null">
                        <DateInput :id="id" v-model="form.due_on" not-past />
                    </AppField>
                </div>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="creating = false">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton variant="primary" :loading="busy" :disabled="!ready" @click="create">{{ t('factory_erp.capas.open_capa') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
