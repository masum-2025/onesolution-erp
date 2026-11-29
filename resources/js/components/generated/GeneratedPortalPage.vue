<script setup>
import { computed, reactive, watch } from 'vue';
import { Inbox } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { api } from '@/lib/http';
import { useResource } from '@/lib/useResource';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { displayValue } from '@/lib/generatedFields';

/**
 * A person's own record in the company's portal (B2B2C), for a generated
 * module (make:erp-module, VB-2b): the record's details, then each kind of
 * child record the blueprint shows (e.g. a member's dues), in pages. Read
 * only; the server sends only the records linked to the person and only the
 * listed fields. Everything it shows comes from the module's schema.js and
 * its texts.
 */
const props = defineProps({
    schema: { type: Object, required: true },
    entity: { type: String, required: true },
    id: { type: String, required: true },
    // VB-5d-2: a no-code app's portal address, and the record it already read (with its schema).
    apiBase: { type: String, default: null },
    preloaded: { type: Object, default: null },
});
const ns = computed(() => props.schema.key);
const meta = computed(() => props.schema.entities.find((item) => item.name === props.entity));
const base = computed(() => props.apiBase ?? `/api/portal/${props.schema.slug}/${meta.value.path}/${props.id}`);

const resource = useResource(() => (props.preloaded ? Promise.resolve(props.preloaded) : api(base.value).then((response) => response.data)));
const data = computed(() => resource.data.value);

/** Each child kind: its schema, the shown fields (number and status first) and its own pages. */
const children = computed(() => (meta.value.portal?.children ?? []).map((child) => {
    const kind = props.schema.entities.find((item) => item.name === child.entity);
    const shown = child.details.map((name) => kind.fields.find((field) => field.name === name)).filter(Boolean);
    const states = kind.workflow?.states ?? [];
    return {
        ...child,
        kind,
        fields: [...(kind.numbered ? [{ name: 'number', column: 'number', type: 'text' }] : []), ...shown],
        status: kind.workflow ? { name: 'status', column: 'status', type: 'status' } : null,
        tones: Object.fromEntries(states.map((state, index) => [state, kind.workflow.locked.includes(state) ? 'ok' : index === 0 ? 'neutral' : 'brand'])),
    };
}));
const lists = reactive({});

async function load(child, page = 1) {
    const list = (lists[child.entity] ??= { items: [], page: 1, last: 1, total: 0, loading: false, error: null });
    list.loading = true;
    list.error = null;
    try {
        const response = await api(`${base.value}/${child.path}`, { query: { page } });
        Object.assign(list, { items: response.data, page: response.meta.page, last: response.meta.last_page, total: response.meta.total });
    } catch (error) {
        list.error = error;
    } finally {
        list.loading = false;
    }
}

// The child lists load once the record itself is found (a wrong link shows one error, not several).
watch(data, (found) => {
    if (found) children.value.forEach((child) => load(child));
}, { immediate: true });

const ctx = (child, record) => ({ t, ns: ns.value, entity: child.entity, currency: record.currency });
</script>

<template>
    <PageFrame :title="data?.subject.name ?? t(`${ns}.entities.${meta.name}.label`)" :description="data ? t('generated.portal_text', { org: data.organization }) : ''" width="md">
        <SkeletonRows v-if="resource.loading.value && !data" :rows="4" />
        <ErrorState v-else-if="resource.error.value" :error="resource.error.value" @retry="resource.reload()" />
        <template v-else-if="data">
            <section v-if="data.subject.details.length" class="card mb-4 p-5">
                <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-[13px] sm:grid-cols-3">
                    <div v-for="detail in data.subject.details" :key="detail.label" class="min-w-0">
                        <dt class="text-faint">{{ detail.label }}</dt>
                        <dd class="break-words">{{ detail.value ?? '—' }}</dd>
                    </div>
                </dl>
            </section>

            <section v-for="child in children" :key="child.entity" class="card mb-4">
                <h2 class="border-b border-line px-5 py-3 text-[15px] font-semibold">{{ t(`${ns}.entities.${child.entity}.plural`) }}</h2>
                <div v-if="!lists[child.entity] || (lists[child.entity].loading && !lists[child.entity].items.length)" class="p-4"><SkeletonRows :rows="3" /></div>
                <div v-else-if="lists[child.entity].error" class="p-4"><ErrorState :error="lists[child.entity].error" @retry="load(child, lists[child.entity].page)" /></div>
                <EmptyState v-else-if="!lists[child.entity].items.length" :icon="Inbox" :title="t('generated.empty', { name: t(`${ns}.entities.${child.entity}.plural`) })" :text="t('generated.portal_empty_text', { org: data.organization })" />
                <template v-else>
                    <ul class="divide-y divide-line">
                        <li v-for="record in lists[child.entity].items" :key="record.id" class="px-5 py-3">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <p class="min-w-0 break-words font-medium text-fg">{{ displayValue(child.fields[0], record[child.fields[0].column], ctx(child, record)) }}</p>
                                <StatusBadge v-if="child.status" :status="record.status" :tones="child.tones">{{ displayValue(child.status, record.status, ctx(child, record)) }}</StatusBadge>
                            </div>
                            <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-[13px] sm:grid-cols-[auto_1fr_auto_1fr]">
                                <template v-for="field in child.fields.slice(1)" :key="field.name">
                                    <dt class="text-muted">{{ t(`${ns}.fields.${child.entity}.${field.name}`) }}</dt>
                                    <dd class="min-w-0 break-words" :class="['integer', 'quantity', 'money'].includes(field.type) ? 'tabular' : ''">{{ displayValue(field, record[field.column], ctx(child, record)) }}</dd>
                                </template>
                            </dl>
                        </li>
                    </ul>
                    <footer v-if="lists[child.entity].last > 1" class="flex items-center justify-between border-t border-line px-4 py-2 text-[13px] text-muted">
                        <span>{{ t('generated.page', { page: formatNumber(lists[child.entity].page), pages: formatNumber(lists[child.entity].last), total: formatNumber(lists[child.entity].total) }) }}</span>
                        <span class="flex gap-2">
                            <AppButton size="sm" :disabled="lists[child.entity].page <= 1 || lists[child.entity].loading" @click="load(child, lists[child.entity].page - 1)">{{ t('generated.previous') }}</AppButton>
                            <AppButton size="sm" :disabled="lists[child.entity].page >= lists[child.entity].last || lists[child.entity].loading" @click="load(child, lists[child.entity].page + 1)">{{ t('generated.next') }}</AppButton>
                        </span>
                    </footer>
                </template>
            </section>
        </template>
    </PageFrame>
</template>
