<script setup>
import { computed, reactive, ref } from 'vue';
import { Map as MapIcon, Pencil, Plus, Trash2, UserPlus, Users } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, AppSwitch, PageFrame, TranslatedFields, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { dealerApi } from '../api';
import { firstError, treeOrder } from '../lib';

/**
 * The sales territory tree (zone → region → area → territory, or the
 * company's own levels): each territory one level below its parent. With
 * the manage permission: add, rename, move, switch off, and put staff on a
 * territory (they then see it and everything below it). Others read it.
 */
const dn = dealerApi(currentOrganization().id);
const manages = can('dealer_network.manage');
const territories = useResource(() => dn.territories());
const setup = useResource(() => dn.setup());
const assignments = useResource(() => (manages ? dn.assignments() : Promise.resolve({ data: { assignments: [], staff: [] } })));
const levels = computed(() => setup.data.value?.data?.levels ?? []);
const levelOf = (id) => levels.value.find((level) => level.id === id) ?? null;
const rows = computed(() => treeOrder(territories.data.value?.data ?? []));
const byTerritory = computed(() => {
    const out = {};
    for (const row of assignments.data.value?.data?.assignments ?? []) (out[row.territory_id] ??= []).push(row);
    return out;
});
const staff = computed(() => assignments.data.value?.data?.staff ?? []);
const busy = ref(null);
const errors = ref({});

// A territory added or changed: its level (when added), its parent one level up, code and names.
const dialog = ref(null);
const form = reactive({ level_id: '', parent_id: '', code: '', name: {}, is_active: true });
const formLevel = computed(() => levelOf(form.level_id));
const parents = computed(() => {
    const depth = formLevel.value?.depth ?? 1;
    return rows.value.filter((row) => levelOf(row.level_id)?.depth === depth - 1 && row.is_active && row.id !== dialog.value?.territory?.id);
});
function open(territory = null, parent = null) {
    const childLevel = parent ? levels.value.find((level) => level.depth === (levelOf(parent.level_id)?.depth ?? 0) + 1) : levels.value[0];
    Object.assign(form, {
        level_id: territory?.level_id ?? childLevel?.id ?? '', parent_id: territory ? (territory.parent_id ?? '') : (parent?.id ?? ''),
        code: territory?.code ?? '', name: { ...(territory?.names ?? {}) }, is_active: territory?.is_active ?? true,
    });
    errors.value = {};
    dialog.value = { territory };
}
async function save() {
    const territory = dialog.value.territory;
    busy.value = 'territory';
    errors.value = {};
    const body = { code: form.code.trim(), name: form.name, parent_id: form.parent_id || null };
    try {
        if (territory) await dn.updateTerritory(territory.id, { ...body, is_active: form.is_active, base_version: territory.version });
        else await dn.createTerritory({ ...body, level_id: form.level_id });
        toast.success(t('dealer_network.common.saved'));
        dialog.value = null;
        territories.reload();
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

// Staff on a territory.
const assignDialog = ref(null);
const userId = ref('');
function openAssign(territory) {
    userId.value = '';
    errors.value = {};
    assignDialog.value = { territory };
}
async function assign() {
    busy.value = 'assign';
    errors.value = {};
    try {
        await dn.assign({ user_id: userId.value, territory_id: assignDialog.value.territory.id });
        toast.success(t('dealer_network.territories.assigned'));
        assignDialog.value = null;
        assignments.reload();
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
async function unassign(row, territory) {
    const confirmed = await confirmAction({ title: t('dealer_network.territories.unassign_title'), message: t('dealer_network.territories.unassign_text', { name: row.user_name, territory: territory.name }), confirmLabel: t('dealer_network.territories.unassign'), danger: true });
    if (!confirmed) return;
    busy.value = `unassign-${row.id}`;
    try {
        await dn.unassign(row.id);
        assignments.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
</script>

<template>
    <PageFrame guide="dealer_network.guide.territories" :title="t('dealer_network.territories.title')" :description="t('dealer_network.territories.text')" width="lg" :resource="territories"
               :empty="{ when: !rows.length, icon: MapIcon, title: t('dealer_network.territories.empty'), text: levels.length ? t('dealer_network.territories.empty_text') : t('dealer_network.territories.no_levels') }">
        <template #actions>
            <AppButton v-if="manages && levels.length" variant="primary" :icon="Plus" @click="open()">{{ t('dealer_network.territories.add_top', { level: levels[0].name }) }}</AppButton>
            <AppButton v-if="manages && !levels.length" variant="secondary" :to="{ name: 'dealer-network-setup' }">{{ t('dealer_network.territories.go_setup') }}</AppButton>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id" class="px-5 py-3" :class="row.is_active ? '' : 'opacity-60'" :style="{ paddingInlineStart: `${1.25 + row.depth * 1.5}rem` }">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ row.name }}</span>
                            <span class="block text-[12.5px] text-muted">{{ levelOf(row.level_id)?.name }} · <span class="font-mono" dir="ltr">{{ row.code }}</span></span>
                        </span>
                        <AppBadge v-if="!row.is_active" tone="neutral">{{ t('dealer_network.common.off') }}</AppBadge>
                        <template v-if="manages">
                            <AppButton v-if="row.is_active && levels.some((level) => level.depth === (levelOf(row.level_id)?.depth ?? 0) + 1)" size="sm" variant="ghost" :icon="Plus" @click="open(null, row)">{{ t('dealer_network.territories.add_below') }}</AppButton>
                            <AppButton size="sm" variant="ghost" :icon="UserPlus" @click="openAssign(row)">{{ t('dealer_network.territories.assign') }}</AppButton>
                            <AppButton size="icon-sm" variant="ghost" :icon="Pencil" :aria-label="t('dealer_network.common.edit')" @click="open(row)" />
                        </template>
                    </div>
                    <ul v-if="byTerritory[row.id]?.length" class="mt-2 flex flex-wrap gap-2">
                        <li v-for="person in byTerritory[row.id]" :key="person.id" class="inline-flex items-center gap-1 rounded-full bg-surface-2 py-1 ps-3 pe-1 text-[12.5px]">
                            <Users class="size-3.5 text-muted" aria-hidden="true" />{{ person.user_name }}
                            <AppButton size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('dealer_network.territories.unassign')" :loading="busy === `unassign-${person.id}`" @click="unassign(person, row)" />
                        </li>
                    </ul>
                </li>
            </ul>
        </section>

        <AppDialog :open="!!dialog" :title="dialog?.territory ? t('dealer_network.territories.edit') : t('dealer_network.territories.new')" :icon="MapIcon" @close="dialog = null">
            <form id="dealer-network-territory" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
                <AppField v-slot="{ id }" :label="t('dealer_network.fields.level')" :error="firstError(errors, 'level_id')">
                    <select :id="id" v-model="form.level_id" class="field-input" :disabled="!!dialog?.territory">
                        <option v-for="level in levels" :key="level.id" :value="level.id">{{ level.depth }}. {{ level.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('dealer_network.fields.code')" :error="firstError(errors, 'code')" :hint="t('dealer_network.territories.code_hint')">
                    <input :id="id" v-model="form.code" class="field-input font-mono uppercase" maxlength="30" dir="ltr" />
                </AppField>
                <AppField v-if="(formLevel?.depth ?? 1) > 1" v-slot="{ id }" :label="t('dealer_network.fields.parent')" :error="firstError(errors, 'parent_id')" class="sm:col-span-2">
                    <select :id="id" v-model="form.parent_id" class="field-input">
                        <option value="" disabled>{{ t('dealer_network.territories.choose_parent') }}</option>
                        <option v-for="row in parents" :key="row.id" :value="row.id">{{ row.name }} ({{ row.code }})</option>
                    </select>
                </AppField>
                <div class="sm:col-span-2">
                    <TranslatedFields v-model="form.name" :label="t('dealer_network.fields.name')" required :maxlength="80" :errors="errors" />
                </div>
                <div v-if="dialog?.territory" class="sm:col-span-2">
                    <AppSwitch v-model="form.is_active" :label="t('dealer_network.common.active')" />
                </div>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="dialog = null">{{ t('dealer_network.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="dealer-network-territory" :loading="busy === 'territory'">{{ t('dealer_network.common.save') }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="!!assignDialog" :title="t('dealer_network.territories.assign_title', { territory: assignDialog?.territory?.name ?? '' })" :description="t('dealer_network.territories.assign_text')" :icon="UserPlus" @close="assignDialog = null">
            <form id="dealer-network-assign" novalidate @submit.prevent="assign">
                <AppField v-slot="{ id }" :label="t('dealer_network.fields.staff')" :error="firstError(errors, 'user_id')">
                    <select :id="id" v-model="userId" class="field-input">
                        <option value="" disabled>{{ t('dealer_network.territories.choose_staff') }}</option>
                        <option v-for="person in staff" :key="person.id" :value="person.id">{{ person.name }}</option>
                    </select>
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="assignDialog = null">{{ t('dealer_network.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="dealer-network-assign" :loading="busy === 'assign'" :disabled="!userId">{{ t('dealer_network.territories.assign') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
