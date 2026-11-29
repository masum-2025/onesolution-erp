<script setup>
import { computed, ref } from 'vue';
import { AlertTriangle, ArrowUpCircle, Download, ExternalLink, Package, Power } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { i18n, t } from '@/lib/i18n';
import { toast } from '@/lib/toast';
import { nocodeApi } from '../api';

/**
 * The company's no-code apps (VB-5a): what the platform offers and what the
 * company installed. Installing takes the newest approved version; a newer
 * one comes only by "Upgrade"; switching off keeps every record. Changing
 * needs nocode.manage (the server checks it again).
 */
const api = nocodeApi(currentOrganization().id);
const list = useResource(() => api.apps());
const rows = computed(() => list.data.value?.data?.apps ?? []);
const manage = computed(() => !!list.data.value?.data?.can_manage);
const busy = ref('');

const name = (value) => (value ? value[i18n.locale] || value.en || '' : '');

async function attempt(row, call) {
    busy.value = row.key;
    try {
        const response = await call();
        toast.success(response.message);
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = '';
        list.reload();
    }
}

const install = (row) => attempt(row, () => api.install(row.key));

async function upgrade(row) {
    const ok = await confirmAction({ title: t('nocode.apps.upgrade_title'), message: t('nocode.apps.upgrade_text', { name: name(row.name), version: row.install.upgrade_to }), confirmLabel: t('nocode.apps.upgrade') });
    if (ok) attempt(row, () => api.upgrade(row.install.id, row.install.version));
}

async function toggle(row) {
    const on = !row.install.is_active;
    if (!on) {
        const ok = await confirmAction({ title: t('nocode.apps.off_title'), message: t('nocode.apps.off_text', { name: name(row.name) }), danger: true, confirmLabel: t('nocode.apps.off') });
        if (!ok) return;
    }
    attempt(row, () => api.switchTo(row.install.id, on, row.install.version));
}

const exported = computed(() => ({
    module: 'nocode',
    page: 'nocode.apps',
    columns: [
        { key: 'name', label: t('nocode.apps.name'), value: (row) => name(row.name) },
        { key: 'key', label: t('nocode.apps.key') },
        { key: 'version', label: t('nocode.apps.version'), type: 'number' },
        { key: 'installed', label: t('nocode.apps.installed_version'), value: (row) => row.install?.app_version ?? '' },
        { key: 'state', label: t('nocode.apps.state'), value: (row) => t(`nocode.apps.states.${!row.install ? 'none' : row.install.is_active ? 'on' : 'off'}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="nocode.guide.apps" :title="t('nocode.apps.title')" :description="t('nocode.apps.text')" :resource="list"
               :empty="{ when: !rows.length, icon: Package, title: t('nocode.apps.empty_title'), text: t('nocode.apps.empty_text') }" :export="exported">
        <section class="grid gap-3 sm:grid-cols-2">
            <article v-for="row in rows" :key="row.key" class="card flex flex-col gap-3 p-5">
                <header class="flex items-start gap-3">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-soft text-brand-text"><Package class="size-5" aria-hidden="true" /></span>
                    <div class="min-w-0 flex-1">
                        <h2 class="text-[14.5px] font-semibold text-fg">{{ name(row.name) || row.key }}</h2>
                        <p class="mt-0.5 flex flex-wrap items-center gap-1.5 text-[12px] text-muted">
                            <span>{{ t('nocode.apps.version_n', { version: row.install?.app_version ?? row.version }) }}</span>
                            <AppBadge v-if="row.install" :tone="row.install.is_active ? 'ok' : 'neutral'">{{ t(`nocode.apps.states.${row.install.is_active ? 'on' : 'off'}`) }}</AppBadge>
                            <AppBadge v-if="row.install?.upgrade_to" tone="brand">{{ t('nocode.apps.new_version', { version: row.install.upgrade_to }) }}</AppBadge>
                            <AppBadge v-if="!row.offered" tone="warn">{{ t('nocode.apps.retired') }}</AppBadge>
                        </p>
                    </div>
                </header>
                <p v-if="name(row.description)" class="text-[13px] text-muted">{{ name(row.description) }}</p>
                <p v-if="row.entities.length" class="text-[12.5px] text-fg">{{ t('nocode.apps.keeps', { list: row.entities.map(name).filter(Boolean).join(', ') }) }}</p>
                <p v-if="row.missing_modules.length" class="flex items-start gap-1.5 text-[12.5px] text-warn" role="note">
                    <AlertTriangle class="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />{{ t('nocode.apps.needs', { list: row.missing_modules.join(', ') }) }}
                </p>
                <footer v-if="manage || row.install?.is_active" class="mt-auto flex flex-wrap gap-2">
                    <AppButton v-if="row.install?.is_active" size="sm" variant="secondary" :icon="ExternalLink" :to="{ name: 'nocode-app', params: { app: row.key } }">{{ t('nocode.apps.open') }}</AppButton>
                    <template v-if="manage">
                        <AppButton v-if="!row.install" size="sm" variant="primary" :icon="Download" :loading="busy === row.key" :disabled="row.missing_modules.length > 0" @click="install(row)">{{ t('nocode.apps.install') }}</AppButton>
                        <template v-else>
                            <AppButton v-if="row.install.upgrade_to" size="sm" variant="primary" :icon="ArrowUpCircle" :loading="busy === row.key" @click="upgrade(row)">{{ t('nocode.apps.upgrade') }}</AppButton>
                            <AppButton size="sm" :variant="row.install.is_active ? 'danger-soft' : 'secondary'" :icon="Power" :disabled="busy === row.key" @click="toggle(row)">
                                {{ row.install.is_active ? t('nocode.apps.off') : t('nocode.apps.on') }}
                            </AppButton>
                        </template>
                    </template>
                </footer>
            </article>
        </section>
    </PageFrame>
</template>
