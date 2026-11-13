<script setup>
import { computed, ref } from 'vue';
import { FileText, PenLine, Plus, Power, Trash2 } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { textIn } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { noticesApi } from '../api';
import { useNoticesSetup } from '../setup';
import TemplateDialog from '../components/TemplateDialog.vue';

/**
 * Wording templates of the company: add, change, switch off (a switched-off
 * template is not offered when writing) and delete (notices written from it
 * stay as they are). Changing them needs notices.templates.
 */
const api = noticesApi(currentOrganization().id);
const setup = useNoticesSetup();
const list = useResource(() => api.templates());
const rows = computed(() => list.data.value?.data ?? []);
const manage = computed(() => can('notices.templates'));

const editing = ref(null);
const dialogOpen = ref(false);
const openNew = () => { editing.value = null; dialogOpen.value = true; };
const openEdit = (template) => { editing.value = template; dialogOpen.value = true; };
async function refresh() {
    dialogOpen.value = false;
    await Promise.all([list.reload(), setup.reload()]);
}

const busy = ref('');
async function attempt(template, call, done) {
    busy.value = template.id;
    try {
        await call();
        toast.success(done);
        await refresh();
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('notices.conflict') : error.message);
        if (error.code === 'version_conflict') await refresh();
    } finally {
        busy.value = '';
    }
}
const toggle = (template) => attempt(template, () => api.saveTemplate({ is_active: !template.is_active, base_version: template.version }, template.id), t(template.is_active ? 'notices.templates.switched_off' : 'notices.templates.switched_on'));
async function remove(template) {
    const yes = await confirmAction({ title: t('notices.templates.remove_title'), message: t('notices.templates.remove_text', { name: textIn(template.name) }), confirmLabel: t('notices.templates.remove'), danger: true });
    if (yes) await attempt(template, () => api.removeTemplate(template.id, template.version), t('notices.templates.removed'));
}

const exported = computed(() => ({
    module: 'notices',
    page: 'notices.templates',
    columns: [{ key: 'name', label: t('notices.templates.name') }, { key: 'title', label: t('notices.fields.title') }, { key: 'status', label: t('notices.fields.status') }],
    rows: rows.value.map((template) => ({ name: textIn(template.name), title: textIn(template.title), status: t(template.is_active ? 'notices.templates.on' : 'notices.templates.off') })),
}));
</script>

<template>
    <PageFrame
        guide="notices.guide.templates"
        :guide-settings="{ name: 'module-settings', params: { module: 'notices' } }"
        :title="t('notices.templates.title')"
        :description="t('notices.templates.text')"
        :resource="list"
        :export="exported"
    >
        <template #actions>
            <AppButton v-if="manage" variant="primary" :icon="Plus" @click="openNew">{{ t('notices.templates.new') }}</AppButton>
        </template>

        <section v-if="!rows.length" class="card">
            <EmptyState :icon="FileText" :title="t('notices.templates.empty_title')" :text="t('notices.templates.empty_text')">
                <AppButton v-if="manage" variant="primary" :icon="Plus" @click="openNew">{{ t('notices.templates.new') }}</AppButton>
            </EmptyState>
        </section>
        <div v-else class="space-y-3">
            <section v-for="template in rows" :key="template.id" class="card p-4">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="text-[15px] font-semibold">{{ textIn(template.name) }}</h2>
                    <AppBadge :tone="template.is_active ? 'ok' : 'neutral'" dot>{{ t(template.is_active ? 'notices.templates.on' : 'notices.templates.off') }}</AppBadge>
                    <span v-if="manage" class="ms-auto flex flex-wrap gap-2 print:hidden">
                        <AppButton size="sm" :icon="PenLine" @click="openEdit(template)">{{ t('core.actions.edit') }}</AppButton>
                        <AppButton size="sm" :icon="Power" :loading="busy === template.id" @click="toggle(template)">{{ t(template.is_active ? 'notices.templates.switch_off' : 'notices.templates.switch_on') }}</AppButton>
                        <AppButton size="sm" variant="danger-soft" :icon="Trash2" @click="remove(template)">{{ t('notices.templates.remove') }}</AppButton>
                    </span>
                </div>
                <p class="mt-2 text-[13.5px] font-medium">{{ textIn(template.title) }}</p>
                <p class="mt-1 text-[13px] break-words whitespace-pre-line text-muted">{{ textIn(template.body) }}</p>
            </section>
        </div>

        <TemplateDialog :open="dialogOpen" :api="api" :template="editing" @close="dialogOpen = false" @saved="refresh" @conflict="refresh" />
    </PageFrame>
</template>
