<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';
import { ArrowLeft, Check, Rocket, Archive, X, Code2 } from 'lucide-vue-next';
import { PageFrame, AppButton, AppDialog, AppField, AppSegmented } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import { api } from '@/lib/http';
import { useResource } from '@/lib/useResource';
import { formatDateTime } from '@/lib/format';
import { i18n, t } from '@/lib/i18n';
import { toast } from '@/lib/toast';
import { labelOf } from '@/lib/studio';
import { session } from '@/lib/session';

/**
 * Published no-code apps (VB-5a): every version sent from the Studio, with
 * its status. Maker-checker: the one who sent a version may withdraw it but
 * never approve it; approving and retiring ask for a fresh second sign-in step.
 * VB-6c: the house also sees what other partners send (the backstop: it
 * approves for a partner with one owner and can retire any app).
 * VB-6d: the house makes an app into a code module ("Make code") on a
 * developer's computer; it then becomes read-only where it is installed.
 */
const isHouse = computed(() => session.me?.context?.is_house === true);
const status = ref('');
const scope = ref('own');
const list = useResource(() => api('/api/partner/studio/publications', { query: { ...(status.value ? { status: status.value } : {}), ...(scope.value === 'partners' ? { scope: 'partners' } : {}) } }));
watch([status, scope], () => list.reload());
const scopes = computed(() => ['own', 'partners'].map((value) => ({ value, label: t(`studio.publications.scope.${value}`) })));
const rows = computed(() => list.data.value?.data ?? []);
const TONES = { pending: 'warn', approved: 'ok', rejected: 'bad', retired: 'neutral' };
const filters = computed(() => ['', 'pending', 'approved', 'rejected', 'retired'].map((value) => ({ value, label: t(`studio.publications.status.${value || 'all'}`) })));

const busy = ref('');
const dialog = reactive({ open: false, kind: 'reject', row: null, note: '', error: '' });

async function approve(row) {
    busy.value = row.id;
    try {
        const response = await api(`/api/partner/studio/publications/${row.id}/approve`, { method: 'POST' });
        toast.success(response.message);
        list.reload();
    } catch (error) {
        toast.error(error.message);
        if (error.status === 409) list.reload();
    } finally {
        busy.value = '';
    }
}

function ask(kind, row) {
    Object.assign(dialog, { open: true, kind, row, note: '', error: '' });
}

async function decide() {
    busy.value = dialog.row.id;
    dialog.error = '';
    try {
        const response = await api(`/api/partner/studio/publications/${dialog.row.id}/${dialog.kind}`, { method: 'POST', body: { note: dialog.note } });
        toast.success(response.message);
        dialog.open = false;
        list.reload();
    } catch (error) {
        dialog.error = error.errors?.note?.[0] ?? '';
        toast.error(error.message);
    } finally {
        busy.value = '';
    }
}

// VB-6d: promote to code. The plan is read first; writing asks for a fresh second sign-in step.
const promote = reactive({ open: false, row: null, loading: false, plan: null, result: null, error: '' });

async function askPromote(row) {
    Object.assign(promote, { open: true, row, loading: true, plan: null, result: null, error: '' });
    try {
        promote.plan = (await api(`/api/partner/studio/publications/${row.id}/promote-plan`)).data;
    } catch (error) {
        promote.error = error.message;
    } finally {
        promote.loading = false;
    }
}

async function doPromote() {
    busy.value = promote.row.id;
    try {
        const response = await api(`/api/partner/studio/publications/${promote.row.id}/promote`, { method: 'POST' });
        promote.result = response.data;
        toast.success(response.message);
        list.reload();
    } catch (error) {
        if (error.data?.problems) promote.plan = { ...promote.plan, problems: error.data.problems };
        toast.error(error.message);
    } finally {
        busy.value = '';
    }
}

const exported = computed(() => ({
    module: 'partner',
    page: 'partner.studio.publications',
    columns: [
        ...(scope.value === 'partners' ? [{ key: 'partner', label: t('studio.publications.partner') }] : []),
        { key: 'key', label: t('studio.list.key') },
        { key: 'name', label: t('studio.list.name'), value: (row) => labelOf(row.name, i18n.locale) },
        { key: 'version', label: t('studio.list.version'), type: 'number' },
        { key: 'status', label: t('studio.publications.status_label'), value: (row) => t(`studio.publications.status.${row.status}`) },
        { key: 'submitted_by', label: t('studio.publications.sent_by') },
        { key: 'decided_by', label: t('studio.publications.decided_by') },
        { key: 'created_at', label: t('studio.publications.sent_at'), value: (row) => formatDateTime(row.created_at) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="studio.guide.publications" :title="t('studio.publications.title')" :description="t('studio.publications.text')" :resource="list"
               :empty="{ when: !rows.length, icon: Rocket, title: t('studio.publications.empty_title'), text: t('studio.publications.empty_text') }" :export="exported">
        <template #before>
            <RouterLink to="/partner/studio" class="mb-3 inline-flex items-center gap-1.5 text-[12.5px] text-muted hover:text-fg">
                <ArrowLeft class="size-3.5 rtl:rotate-180" aria-hidden="true" />{{ t('studio.publications.back') }}
            </RouterLink>
        </template>
        <template #top>
            <div class="mb-4 flex flex-wrap items-center gap-3">
                <AppSegmented v-if="isHouse" v-model="scope" :options="scopes" :label="t('studio.publications.scope_label')" size="sm" />
                <AppSegmented v-model="status" :options="filters" :label="t('studio.publications.status_label')" size="sm" />
            </div>
            <p v-if="!isHouse" class="mb-4 text-[12.5px] text-muted">{{ t('studio.publications.one_owner') }}</p>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id" class="flex flex-wrap items-start gap-3 px-5 py-4">
                    <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-brand-soft text-brand-text"><Rocket class="size-4" aria-hidden="true" /></span>
                    <div class="min-w-0 flex-1">
                        <p class="flex flex-wrap items-center gap-2 text-[13.5px] font-medium text-fg">
                            {{ labelOf(row.name, i18n.locale) || row.key }}
                            <code dir="ltr" class="rounded bg-subtle px-1.5 py-0.5 text-[11.5px] text-muted">{{ row.key }} v{{ row.version }}</code>
                            <AppBadge v-if="row.partner" tone="brand">{{ row.partner }}</AppBadge>
                            <AppBadge :tone="TONES[row.status]">{{ t(`studio.publications.status.${row.status}`) }}</AppBadge>
                            <AppBadge v-if="row.promoted" tone="brand">{{ t('studio.publications.promoted') }}</AppBadge>
                        </p>
                        <p class="mt-0.5 text-[12.5px] text-muted">
                            {{ t('studio.publications.sent', { who: row.submitted_by || '—', when: formatDateTime(row.created_at), entities: row.entities }) }}
                            <template v-if="row.decided_at"> · {{ t(`studio.publications.decided.${row.status === 'retired' ? 'approved' : row.status}`, { who: row.decided_by || '—', when: formatDateTime(row.decided_at) }) }}</template>
                            <template v-if="row.retired_at"> · {{ t('studio.publications.retired', { who: row.retired_by || '—', when: formatDateTime(row.retired_at) }) }}</template>
                        </p>
                        <p v-if="row.note" class="mt-1 text-[12.5px] text-fg">{{ t('studio.publications.note', { note: row.note }) }}</p>
                        <p v-if="row.decision_note" class="mt-1 text-[12.5px] text-bad">{{ t('studio.publications.reason', { note: row.decision_note }) }}</p>
                        <p v-if="row.status === 'pending' && row.mine" class="mt-1 text-[12.5px] text-muted">{{ t('studio.publications.wait_other') }}</p>
                    </div>
                    <div class="flex shrink-0 flex-wrap gap-2">
                        <template v-if="row.status === 'pending'">
                            <AppButton v-if="row.can_approve" size="sm" variant="primary" :icon="Check" :loading="busy === row.id" @click="approve(row)">{{ t('studio.publications.approve') }}</AppButton>
                            <AppButton size="sm" variant="danger-soft" :icon="X" :disabled="busy === row.id" @click="ask('reject', row)">{{ row.mine ? t('studio.publications.withdraw') : t('studio.publications.reject') }}</AppButton>
                        </template>
                        <AppButton v-else-if="row.status === 'approved' && !row.promoted" size="sm" :icon="Archive" :disabled="busy === row.id" @click="ask('retire', row)">{{ t('studio.publications.retire') }}</AppButton>
                        <AppButton v-if="row.can_promote" size="sm" :icon="Code2" :disabled="busy === row.id" @click="askPromote(row)">{{ t('studio.publications.promote') }}</AppButton>
                    </div>
                </li>
            </ul>
        </section>

        <AppDialog :open="dialog.open" :title="t(`studio.publications.${dialog.kind}_title`)" :description="t(`studio.publications.${dialog.kind}_text`)" @close="dialog.open = false">
            <form class="grid gap-4" @submit.prevent="decide">
                <AppField :label="t('studio.publications.why')" :error="dialog.error" v-slot="{ id }">
                    <textarea :id="id" v-model.trim="dialog.note" class="field-input min-h-24" minlength="3" maxlength="500" required />
                </AppField>
                <div class="flex justify-end gap-2">
                    <AppButton @click="dialog.open = false">{{ t('studio.cancel') }}</AppButton>
                    <AppButton type="submit" variant="danger" :loading="!!busy" :disabled="dialog.note.length < 3">{{ t(`studio.publications.${dialog.kind}`) }}</AppButton>
                </div>
            </form>
        </AppDialog>

        <AppDialog :open="promote.open" :title="t('studio.publications.promote_title')" :description="t('studio.publications.promote_text')" @close="promote.open = false">
            <div class="grid gap-4 text-[12.5px]">
                <p v-if="promote.loading" class="text-muted">{{ t('studio.publications.promote_loading') }}</p>
                <p v-else-if="promote.error" class="text-bad" role="alert">{{ promote.error }}</p>
                <template v-else-if="promote.result">
                    <p class="text-fg">{{ t('studio.publications.promote_done', { count: promote.result.written.length }) }}</p>
                    <ol class="list-decimal space-y-1 ps-5" dir="ltr"><li v-for="step in promote.result.next" :key="step"><code>{{ step }}</code></li></ol>
                    <p v-for="warning in promote.result.warnings" :key="warning" class="text-warn">{{ warning }}</p>
                </template>
                <template v-else-if="promote.plan">
                    <div v-if="promote.plan.problems.length" class="rounded-xl border border-bad/25 bg-bad-soft p-3" role="alert">
                        <p class="mb-1 font-medium text-fg">{{ t('studio.publications.promote_problems') }}</p>
                        <ul class="list-disc space-y-0.5 ps-5"><li v-for="(problem, index) in promote.plan.problems" :key="index"><code v-if="problem.path" dir="ltr">{{ problem.path }}</code> {{ problem.message }}</li></ul>
                    </div>
                    <template v-else>
                        <p class="text-fg">{{ t('studio.publications.promote_files', { count: promote.plan.files.length, key: promote.plan.key }) }}</p>
                        <p class="text-muted">{{ t('studio.publications.promote_after') }}</p>
                    </template>
                </template>
                <div class="flex justify-end gap-2">
                    <AppButton @click="promote.open = false">{{ promote.result ? t('studio.publications.close') : t('studio.cancel') }}</AppButton>
                    <AppButton v-if="!promote.result && promote.plan && !promote.plan.problems.length" variant="primary" :icon="Code2" :loading="!!busy" @click="doPromote">{{ t('studio.publications.promote') }}</AppButton>
                </div>
            </div>
        </AppDialog>
    </PageFrame>
</template>
