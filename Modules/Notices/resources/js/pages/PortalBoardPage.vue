<script setup>
import { PageFrame } from '@/ui';
import { t } from '@/lib/i18n';
import BoardList from '../components/BoardList.vue';

/** A student's or guardian's notice board in the client's portal: only the notices sent to them. */
</script>

<template>
    <PageFrame guide="notices.guide.portal" :title="t('notices.board.title')" :description="t('notices.portal.text')" width="md">
        <BoardList portal />
    </PageFrame>
</template>
