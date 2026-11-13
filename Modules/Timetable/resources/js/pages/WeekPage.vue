<script setup>
import { computed, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Printer } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { timetableApi } from '../api';
import { useTimetableSetup } from '../setup';
import WeekView from '../components/WeekView.vue';

/**
 * One teacher's week or one room's week (opened from a class on a section's
 * grid), by the route: who manages routines sees anyone's; a teacher only
 * their own (the server answers "not found" otherwise).
 */
const route = useRoute();
const router = useRouter();
const api = timetableApi(currentOrganization().id);
const setup = useTimetableSetup();
const kind = computed(() => route.meta.kind);
const week = useResource(() => (kind.value === 'room' ? api.roomWeek(route.params.id) : api.teacher(route.params.id)));
watch(() => [route.params.id, kind.value], () => week.reload());

const title = computed(() => {
    if (kind.value === 'room') {
        const room = week.data.value?.data?.room;
        return room ? t('timetable.week.room_title', { name: room.name }) : t('timetable.week.room_plain');
    }
    const name = setup.teachers.value.find((teacher) => teacher.id === route.params.id)?.name ?? week.data.value?.meta?.teachers?.[route.params.id];
    return name ? t('timetable.week.teacher_title', { name }) : t('timetable.week.teacher_plain');
});
const printPage = () => window.print();
</script>

<template>
    <PageFrame guide="timetable.guide.week" :title="title" :description="t('timetable.week.text')" width="full">
        <template #before>
            <AppButton variant="ghost" size="sm" :icon="ArrowLeft" class="mb-2 print:hidden" @click="router.back()">{{ t('timetable.week.back') }}</AppButton>
        </template>
        <template #actions>
            <AppButton :icon="Printer" @click="printPage">{{ t('timetable.page.print') }}</AppButton>
        </template>
        <WeekView :resource="week" :show-teacher="kind !== 'teacher'" />
    </PageFrame>
</template>
