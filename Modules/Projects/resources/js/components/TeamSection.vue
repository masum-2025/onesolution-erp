<script setup>
import { computed, ref, watch } from 'vue';
import { Trash2, UserPlus } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import { newOpId } from '@/lib/billing';
import { confirmAction } from '@/lib/dialogs';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { initials } from '../lib';

/**
 * A project's team (PJ-2): managers run its tasks and team, members work
 * on its tasks, viewers only read. Who may change it (meta.can.change)
 * adds people with a role, changes a role, and removes someone after a
 * question, with Undo. Someone with open tasks, and the project's own
 * manager, stay (the server says so too). Emits the team after each load
 * so the task pickers offer only its managers and members.
 */
const props = defineProps({
    projectId: { type: String, required: true },
    calls: { type: Object, required: true },
    // Changes when the project's tasks change: the open-task counts are read again.
    stamp: { type: String, default: '' },
});
const emit = defineEmits(['team']);

const ROLES = ['manager', 'member', 'viewer'];
const members = ref([]);
const choices = ref([]);
const canChange = ref(false);
const state = ref('loading'); // loading | ready | error
const busy = ref(false);
const adding = ref(false);
const form = ref({ user_id: '', role: 'member' });
const error = ref(null);

// Someone who only sees projects may join as a viewer only.
const chosen = computed(() => choices.value.find((person) => person.id === form.value.user_id) ?? null);
const rolesFor = computed(() => (chosen.value && !chosen.value.works ? ['viewer'] : ROLES));
watch(chosen, (person) => {
    if (person && !person.works) form.value.role = 'viewer';
});

async function load() {
    state.value = members.value.length ? state.value : 'loading';
    try {
        const result = await props.calls.team(props.projectId);
        members.value = result.data;
        choices.value = result.meta.choices;
        canChange.value = result.meta.can.change;
        state.value = 'ready';
        emit('team', members.value);
    } catch {
        state.value = 'error';
    }
}
watch(() => props.projectId, load, { immediate: true });
watch(() => props.stamp, (now, before) => before !== undefined && now !== before && load());

async function run(call) {
    if (busy.value) return null;
    busy.value = true;
    error.value = null;
    try {
        return await call();
    } catch (failure) {
        if (['version_conflict', 'member_not_found'].includes(failure.code)) await load();
        return failure;
    } finally {
        busy.value = false;
    }
}

async function add() {
    if (!form.value.user_id) return;
    const result = await run(() => props.calls.addMember(props.projectId, { ...form.value, op_id: newOpId() }));
    if (result instanceof Error) {
        error.value = result.message;
        return;
    }
    toast.success(t('projects.team.added', { name: result.data.name }));
    form.value = { user_id: '', role: 'member' };
    adding.value = false;
    await load();
}

async function changeRole(member, role) {
    if (role === member.role) return;
    const result = await run(() => props.calls.changeMember(props.projectId, member.id, role, member.version));
    if (result instanceof Error) {
        toast.error(result.message);
        await load();
        return;
    }
    toast.success(t('projects.team.changed', { name: member.name, role: t(`projects.team.roles.${role}`) }));
    await load();
}

async function remove(member) {
    const answer = await confirmAction({
        title: t('projects.team.remove_title', { name: member.name }),
        message: t('projects.team.remove_text'),
        confirmLabel: t('projects.team.remove'),
        danger: true,
    });
    if (!answer) return;
    const result = await run(() => props.calls.removeMember(props.projectId, member.id, member.version));
    if (result instanceof Error) {
        toast.error(result.message);
        return;
    }
    await load();
    toast.success(t('projects.team.removed', { name: member.name }), {
        action: { label: t('projects.team.undo'), run: () => restore(member) },
    });
}

// Undo: the same person again, with the same role.
async function restore(member) {
    const result = await run(() => props.calls.addMember(props.projectId, { user_id: member.user_id, role: member.role, op_id: newOpId() }));
    if (result instanceof Error) toast.error(result.message);
    await load();
}
</script>

<template>
    <section class="card mb-5 px-5 py-4" :aria-label="t('projects.team.title')">
        <div class="mb-3 flex items-center justify-between gap-3">
            <h2 class="text-[14.5px] font-semibold">
                {{ t('projects.team.title') }}
                <span v-if="members.length" class="tabular ms-1 text-[12.5px] font-normal text-muted">{{ formatNumber(members.length) }}</span>
            </h2>
            <AppButton v-if="canChange && !adding && state === 'ready'" size="sm" variant="secondary" :icon="UserPlus" @click="adding = true">{{ t('projects.team.add') }}</AppButton>
        </div>

        <p v-if="state === 'loading'" class="text-[13px] text-muted">{{ t('projects.team.loading') }}</p>
        <p v-else-if="state === 'error'" class="text-[13px] text-bad">
            {{ t('projects.team.error') }}
            <button type="button" class="ms-1 underline" @click="load">{{ t('projects.team.retry') }}</button>
        </p>
        <template v-else>
            <form v-if="adding" class="mb-3 grid gap-2 rounded-xl border border-line bg-subtle/60 p-3 sm:grid-cols-[1fr_auto_auto]" @submit.prevent="add">
                <label class="sr-only" for="team-person">{{ t('projects.team.person') }}</label>
                <select id="team-person" v-model="form.user_id" class="field-input" required>
                    <option value="" disabled>{{ choices.length ? t('projects.team.choose') : t('projects.team.nobody_left') }}</option>
                    <option v-for="person in choices" :key="person.id" :value="person.id">{{ person.name }}{{ person.works ? '' : ` (${t('projects.team.sees_only')})` }}</option>
                </select>
                <label class="sr-only" for="team-role">{{ t('projects.team.role') }}</label>
                <select id="team-role" v-model="form.role" class="field-input">
                    <option v-for="role in rolesFor" :key="role" :value="role">{{ t(`projects.team.roles.${role}`) }}</option>
                </select>
                <div class="flex gap-2">
                    <AppButton type="submit" variant="primary" :loading="busy" :disabled="!form.user_id">{{ t('projects.team.add_button') }}</AppButton>
                    <AppButton type="button" variant="ghost" @click="adding = false; error = null">{{ t('projects.common.cancel') }}</AppButton>
                </div>
                <p class="text-[12px] text-muted sm:col-span-3">{{ t(`projects.team.hints.${form.role}`) }}</p>
                <p v-if="error" class="text-[12.5px] text-bad sm:col-span-3" role="alert">{{ error }}</p>
            </form>

            <p v-if="!members.length" class="text-[13px] text-muted">{{ t(canChange ? 'projects.team.empty' : 'projects.team.empty_read') }}</p>
            <ul v-else class="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                <li v-for="member in members" :key="member.id" class="flex items-center gap-3 rounded-xl border border-line px-3 py-2">
                    <span class="grid size-8 shrink-0 place-items-center rounded-full bg-subtle text-[11.5px] font-semibold" aria-hidden="true">{{ initials(member.name) }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[13.5px] font-medium">{{ member.name }}</p>
                        <p class="text-[12px] text-muted">
                            <template v-if="member.project_manager">{{ t('projects.team.project_manager') }} · </template>
                            {{ member.open_tasks ? t('projects.team.open_tasks', { count: formatNumber(member.open_tasks) }) : t('projects.team.no_open_tasks') }}
                        </p>
                    </div>
                    <select v-if="member.can.change" class="field-input w-auto py-1 text-[12.5px]" :value="member.role" :disabled="busy"
                        :aria-label="t('projects.team.role_of', { name: member.name })" @change="changeRole(member, $event.target.value)">
                        <option v-for="role in ROLES" :key="role" :value="role" :disabled="role === 'viewer' && member.open_tasks > 0">{{ t(`projects.team.roles.${role}`) }}</option>
                    </select>
                    <span v-else class="rounded-full bg-subtle px-2 py-0.5 text-[12px] text-fg-2">{{ t(`projects.team.roles.${member.role}`) }}</span>
                    <AppButton v-if="canChange && !member.project_manager" size="icon" variant="ghost" :icon="Trash2" :disabled="busy || !member.can.remove"
                        :title="member.can.remove ? t('projects.team.remove') : t('projects.team.has_tasks')"
                        :aria-label="t('projects.team.remove_name', { name: member.name })" @click="remove(member)" />
                </li>
            </ul>
        </template>
    </section>
</template>
