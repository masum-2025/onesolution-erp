<script setup>
import { Printer } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { timetableApi } from '../api';
import WeekView from '../components/WeekView.vue';

/**
 * The signed-in teacher's own week: each class with its section, subject and
 * room, opening on today on a phone. Not a teacher here: a friendly message.
 */
const week = useResource(() => timetableApi(currentOrganization().id).mine());
const printPage = () => window.print();
</script>

<template>
    <PageFrame guide="timetable.guide.mine" :title="t('timetable.mine.title')" :description="t('timetable.mine.text')" width="full">
        <template #actions>
            <AppButton :icon="Printer" @click="printPage">{{ t('timetable.page.print') }}</AppButton>
        </template>
        <WeekView :resource="week" :not-found-title="t('timetable.mine.not_teacher')" :not-found-text="t('timetable.mine.not_teacher_text')" :empty-text="t('timetable.mine.empty_text')" :show-teacher="false" />
    </PageFrame>
</template>
