<script setup>
import { computed, ref } from 'vue';
import { ExternalLink, Lock, Plus, PlayCircle, TriangleAlert, XCircle } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { api } from '@/lib/http';
import { useResource } from '@/lib/useResource';
import { confirmAction } from '@/lib/dialogs';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/**
 * Partner console (SHOW-5f): the platform's live demos, shown on every partner's website
 * and opened on its own app address. Only the platform's owners choose and close them.
 */
const demos = useResource(() => api('/api/partner/demos'));
const canEdit = computed(() => demos.data.value?.can_manage === true);
// The platform's own clients, asked for only when its owner opens the dialog.
const clients = ref([]);
const list = computed(() => demos.data.value?.data ?? []);
// Clients already shown as a live demo are not offered again.
const free = computed(() => clients.value.filter((client) => !list.value.some((demo) => demo.is_active && demo.client.id === client.id)));

const adding = ref(false);
const chosen = ref('');
const error = ref('');
const saving = ref(false);

async function openAdd() {
    chosen.value = '';
    error.value = '';
    adding.value = true;
    try {
        const response = await api('/api/partner/organizations', { query: { per_page: 100 } });
        clients.value = response.data.filter((org) => org.parent_id === null);
    } catch (failure) {
        error.value = failure.message;
    }
}

async function choose() {
    if (!chosen.value) {
        error.value = t('partner.demos.choose_client');
        return;
    }
    saving.value = true;
    error.value = '';
    try {
        const response = await api('/api/partner/demos', { method: 'POST', body: { organization_id: chosen.value } });
        toast.success(response.message);
        adding.value = false;
        demos.reload();
    } catch (failure) {
        error.value = failure.field('organization_id') ?? failure.message;
    } finally {
        saving.value = false;
    }
}

async function close(demo) {
    const answer = await confirmAction({
        title: t('partner.demos.remove_title', { name: demo.client.name }),
        message: t('partner.demos.remove_text'),
        reason: 'required',
        danger: true,
        confirmLabel: t('partner.demos.remove'),
    });
    if (!answer) return;
    try {
        const response = await api(`/api/partner/demos/${demo.id}`, { method: 'DELETE', body: { reason: answer.reason } });
        toast.success(response.message);
        demos.reload();
    } catch (failure) {
        toast.error(failure.message);
    }
}
</script>

<template>
    <PageFrame guide="partner.guide.demos" :title="t('partner.demos.title')" :description="t('partner.demos.text')" width="full">
        <template #actions>
            <AppButton v-if="canEdit" variant="primary" :icon="Plus" @click="openAdd">{{ t('partner.demos.add') }}</AppButton>
        </template>

        <p v-if="demos.data.value && !canEdit" class="mb-4 flex items-center gap-2 rounded-xl bg-subtle p-3.5 text-[13px] text-fg-2">
            <Lock class="size-4 shrink-0 text-muted" aria-hidden="true" />{{ t('partner.demos.read_only') }}
        </p>
        <p v-if="demos.data.value && !demos.data.value.app_address" class="mb-4 flex items-start gap-2 rounded-xl border border-warn/25 bg-warn-soft/60 p-3.5 text-[13px] text-fg-2">
            <TriangleAlert class="mt-0.5 size-4 shrink-0 text-warn" aria-hidden="true" />
            <span>{{ t('partner.demos.no_address') }} <RouterLink to="/partner/domains" class="font-medium text-brand-text hover:underline">{{ t('core.nav.partner_domains') }} →</RouterLink></span>
        </p>

        <section class="card">
            <SkeletonRows v-if="demos.loading.value && !demos.data.value" :rows="3" avatar />
            <ErrorState v-else-if="demos.error.value" compact :error="demos.error.value" @retry="demos.reload()" />
            <EmptyState v-else-if="!list.length" :icon="PlayCircle" :title="t('partner.demos.empty_title')" :text="t('partner.demos.empty_text')" compact>
                <AppButton v-if="canEdit" variant="primary" :icon="Plus" @click="openAdd">{{ t('partner.demos.add') }}</AppButton>
            </EmptyState>

            <ul v-else class="divide-y divide-line">
                <li v-for="demo in list" :key="demo.id" class="flex flex-wrap items-center gap-3 px-4 py-4 sm:px-5">
                    <PlayCircle class="size-5 shrink-0 text-muted" aria-hidden="true" />
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-[14px] font-medium text-fg">{{ demo.client.name }}</span>
                        <span class="block truncate text-[12.5px] text-muted">
                            {{ demo.product_name }}<template v-if="demo.url"> · <span class="font-mono" dir="ltr">{{ demo.url }}</span></template>
                        </span>
                    </span>
                    <AppBadge :tone="demo.is_active ? 'ok' : 'neutral'" dot>{{ demo.is_active ? t('partner.demos.live') : t('partner.demos.closed') }}</AppBadge>
                    <a v-if="demo.url" :href="demo.url" target="_blank" rel="noopener" class="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-[9px] border border-line-strong bg-surface px-2.5 text-[13px] font-medium text-fg shadow-xs hover:bg-subtle">
                        <ExternalLink class="size-4" aria-hidden="true" />{{ t('partner.demos.open') }}
                    </a>
                    <AppButton v-if="canEdit && demo.is_active" size="sm" variant="danger-soft" :icon="XCircle" :aria-label="`${t('partner.demos.remove')} ${demo.client.name}`" @click="close(demo)" />
                </li>
            </ul>
        </section>

        <AppDialog :open="adding" :title="t('partner.demos.add_title')" :icon="PlayCircle" @close="adding = false">
            <form id="demo-form" class="space-y-4" novalidate @submit.prevent="choose">
                <AppField :label="t('partner.demos.client')" :hint="t('partner.demos.client_hint')" :error="error">
                    <template #default="{ id, invalid, describedby }">
                        <select :id="id" v-model="chosen" data-autofocus class="field-input" :aria-invalid="invalid || undefined" :aria-describedby="describedby">
                            <option value="" disabled>{{ t('partner.demos.choose_client') }}</option>
                            <option v-for="client in free" :key="client.id" :value="client.id">{{ client.display_name }}</option>
                        </select>
                    </template>
                </AppField>
                <p class="flex items-start gap-2 rounded-xl border border-warn/25 bg-warn-soft/60 p-3.5 text-[12.5px] text-fg-2">
                    <TriangleAlert class="mt-0.5 size-4 shrink-0 text-warn" aria-hidden="true" />{{ t('partner.demos.warning') }}
                </p>
            </form>
            <template #footer>
                <AppButton @click="adding = false">{{ t('core.actions.cancel') }}</AppButton>
                <AppButton type="submit" form="demo-form" variant="primary" :loading="saving">{{ t('partner.demos.make') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
