<script setup>
import { computed, ref } from 'vue';
import { DoorOpen, PenLine, Plus, Trash2 } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { timetableApi } from '../api';
import { useTimetableSetup } from '../setup';
import RoomDialog from '../components/RoomDialog.vue';

/** Rooms of the campus (classrooms, labs, halls): add, change, switch off, remove. */
const api = timetableApi(currentOrganization().id);
const setup = useTimetableSetup();
const list = useResource(() => api.rooms());
const rows = computed(() => list.data.value?.data ?? []);

const editing = ref(null);
const dialogOpen = ref(false);
const openNew = () => { editing.value = null; dialogOpen.value = true; };
const openEdit = (room) => { editing.value = room; dialogOpen.value = true; };
async function refresh() {
    dialogOpen.value = false;
    await Promise.all([list.reload(), setup.reload()]);
}

const busy = ref('');
async function remove(room) {
    const yes = await confirmAction({ title: t('timetable.rooms.remove_title'), message: t('timetable.rooms.remove_text', { name: room.name }), confirmLabel: t('timetable.rooms.remove'), danger: true });
    if (!yes) return;
    busy.value = room.id;
    try {
        await api.removeRoom(room.id, room.version);
        toast.success(t('timetable.rooms.removed'));
        await refresh();
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('timetable.conflict') : error.message);
        if (error.code === 'version_conflict') await refresh();
    } finally {
        busy.value = '';
    }
}

const exported = computed(() => ({
    module: 'timetable',
    page: 'timetable.rooms',
    columns: [
        { key: 'name', label: t('timetable.fields.name') }, { key: 'code', label: t('timetable.rooms.code') }, { key: 'kind', label: t('timetable.rooms.kind') },
        { key: 'capacity', label: t('timetable.rooms.capacity'), type: 'number' }, { key: 'status', label: t('timetable.fields.status') },
    ],
    rows: rows.value.map((room) => ({ name: room.name, code: room.code ?? '', kind: t(`timetable.rooms.kinds.${room.kind}`), capacity: room.capacity, status: t(room.is_active ? 'timetable.rooms.on' : 'timetable.rooms.off') })),
}));
</script>

<template>
    <PageFrame
        guide="timetable.guide.rooms"
        :guide-settings="{ name: 'module-settings', params: { module: 'timetable' } }"
        :title="t('timetable.rooms.title')"
        :description="t('timetable.rooms.text')"
        :resource="list"
        :export="exported"
    >
        <template #actions>
            <AppButton variant="primary" :icon="Plus" @click="openNew">{{ t('timetable.rooms.new') }}</AppButton>
        </template>

        <section v-if="!rows.length" class="card">
            <EmptyState :icon="DoorOpen" :title="t('timetable.rooms.empty_title')" :text="t('timetable.rooms.empty_text')">
                <AppButton variant="primary" :icon="Plus" @click="openNew">{{ t('timetable.rooms.new') }}</AppButton>
            </EmptyState>
        </section>
        <ul v-else class="space-y-2">
            <li v-for="room in rows" :key="room.id" class="card flex flex-wrap items-center gap-3 p-3">
                <div class="min-w-0 flex-1">
                    <p class="flex flex-wrap items-center gap-2 text-[14px] font-medium">
                        {{ room.name }}<span v-if="room.code" class="text-[12.5px] font-normal text-muted">({{ room.code }})</span>
                        <AppBadge :tone="room.is_active ? 'ok' : 'neutral'" dot>{{ t(room.is_active ? 'timetable.rooms.on' : 'timetable.rooms.off') }}</AppBadge>
                    </p>
                    <p class="text-[12.5px] text-muted">{{ t(`timetable.rooms.kinds.${room.kind}`) }}<template v-if="room.capacity"> · {{ t('timetable.rooms.seats', { count: formatNumber(room.capacity) }) }}</template></p>
                </div>
                <span class="flex gap-2 print:hidden">
                    <AppButton size="sm" :icon="PenLine" @click="openEdit(room)">{{ t('core.actions.edit') }}</AppButton>
                    <AppButton size="sm" variant="danger-soft" :icon="Trash2" :loading="busy === room.id" @click="remove(room)">{{ t('timetable.rooms.remove') }}</AppButton>
                </span>
            </li>
        </ul>

        <RoomDialog :open="dialogOpen" :api="api" :room="editing" @close="dialogOpen = false" @saved="refresh" @conflict="refresh" />
    </PageFrame>
</template>
