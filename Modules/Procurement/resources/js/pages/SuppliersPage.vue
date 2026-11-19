<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { BadgeCheck, Pencil, Search, Truck } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatNumber } from '@/lib/format';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { procurementApi } from '../api';

/**
 * Suppliers: Accounting's vendors with how they delivered (on time, rejected)
 * and procurement's profile. A buyer keeps categories and notes; only an
 * approver puts a supplier on or off the approved list (asked to confirm).
 * New suppliers are added as vendors in Accounting.
 */
const procurement = procurementApi(currentOrganization().id);
const search = ref('');
const list = useResource(() => procurement.suppliers(search.value.trim() ? { search: search.value.trim() } : {}));
let timer = null;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(() => list.reload(), 300);
});
const rows = computed(() => list.data.value?.data ?? []);
const percent = (value) => (value === null || value === undefined ? '—' : `${formatNumber(value)}%`);

async function toggleApproved(row) {
    const confirmed = await confirmAction({
        title: t(row.approved ? 'procurement.suppliers.unapprove_title' : 'procurement.suppliers.approve_title', { name: row.name }),
        message: t(row.approved ? 'procurement.suppliers.unapprove_text' : 'procurement.suppliers.approve_text'),
        confirmLabel: t(row.approved ? 'procurement.suppliers.unapprove' : 'procurement.suppliers.approve'),
        danger: row.approved,
    });
    if (!confirmed) return;
    try {
        await procurement.saveSupplier(row.id, { approved: !row.approved, ...(row.profile_version ? { base_version: row.profile_version } : {}) });
        toast.success(t('procurement.common.saved'));
        list.reload();
    } catch (error) {
        toast.error(error.message);
    }
}

const editing = ref(null);
const profile = reactive({ categories: '', notes: '' });
const saving = ref(false);
function startEdit(row) {
    editing.value = row;
    Object.assign(profile, { categories: (row.categories ?? []).join(', '), notes: row.notes ?? '' });
}
async function saveProfile() {
    saving.value = true;
    try {
        const categories = profile.categories.split(',').map((value) => value.trim()).filter(Boolean);
        await procurement.saveSupplier(editing.value.id, { categories, notes: profile.notes.trim() || null, ...(editing.value.profile_version ? { base_version: editing.value.profile_version } : {}) });
        toast.success(t('procurement.common.saved'));
        editing.value = null;
        list.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        saving.value = false;
    }
}

const exported = computed(() => ({
    module: 'procurement',
    page: 'procurement.suppliers',
    columns: [
        { key: 'name', label: t('procurement.fields.supplier') },
        { key: 'code', label: t('procurement.suppliers.code') },
        { key: 'approved', label: t('procurement.suppliers.approved'), value: (row) => (row.approved ? t('procurement.common.yes') : t('procurement.common.no')) },
        { key: 'orders', label: t('procurement.suppliers.orders') },
        { key: 'on_time_percent', label: t('procurement.suppliers.on_time') },
        { key: 'rejected_percent', label: t('procurement.suppliers.rejected') },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="procurement.guide.suppliers" :guide-settings="{ name: 'module-settings', params: { module: 'procurement' } }" :title="t('procurement.suppliers.title')" :description="t('procurement.suppliers.text')" width="full" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: Truck, title: t('procurement.suppliers.empty'), text: t('procurement.suppliers.empty_text') }">
        <template #top>
            <div class="relative mb-4 w-full sm:w-80 print:hidden">
                <Search class="pointer-events-none absolute inset-y-0 start-3 my-auto size-4 text-muted" aria-hidden="true" />
                <input v-model="search" class="field-input ps-9" :placeholder="t('procurement.suppliers.search')" :aria-label="t('procurement.suppliers.search')" />
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                    <span class="min-w-0 flex-1">
                        <span class="flex items-center gap-2 text-[14px] font-medium">{{ row.name }}
                            <AppBadge v-if="row.approved" tone="ok"><BadgeCheck class="size-3.5" aria-hidden="true" />{{ t('procurement.suppliers.approved') }}</AppBadge>
                            <AppBadge v-if="!row.is_active" tone="neutral">{{ t('procurement.suppliers.inactive') }}</AppBadge>
                        </span>
                        <span class="block text-[12.5px] text-muted">
                            {{ t('procurement.suppliers.record', { orders: formatNumber(row.orders), on_time: percent(row.on_time_percent), rejected: percent(row.rejected_percent) }) }}
                            <template v-if="row.categories?.length"> · {{ row.categories.join(', ') }}</template>
                        </span>
                        <span v-if="row.notes" class="block text-[12.5px] text-muted">{{ row.notes }}</span>
                    </span>
                    <AppButton v-if="can('procurement.manage')" size="sm" variant="ghost" :icon="Pencil" @click="startEdit(row)">{{ t('procurement.common.edit') }}</AppButton>
                    <AppButton v-if="can('procurement.approve')" size="sm" :variant="row.approved ? 'ghost' : 'secondary'" :icon="BadgeCheck" @click="toggleApproved(row)">
                        {{ t(row.approved ? 'procurement.suppliers.unapprove' : 'procurement.suppliers.approve') }}
                    </AppButton>
                </li>
            </ul>
        </section>

        <AppDialog :open="!!editing" :title="editing?.name ?? ''" :description="t('procurement.suppliers.edit_text')" :icon="Pencil" @close="editing = null">
            <form id="procurement-supplier" class="grid gap-4" novalidate @submit.prevent="saveProfile">
                <AppField v-slot="{ id }" :label="t('procurement.suppliers.categories')" optional>
                    <input :id="id" v-model="profile.categories" class="field-input" :placeholder="t('procurement.suppliers.categories_hint')" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('procurement.suppliers.notes')" optional>
                    <textarea :id="id" v-model="profile.notes" class="field-input min-h-24" maxlength="1000" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="editing = null">{{ t('procurement.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="procurement-supplier" :loading="saving">{{ t('procurement.common.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
