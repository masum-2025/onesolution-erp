<script setup>
import { PageFrame } from '@/ui';
import { t } from '@/lib/i18n';
import BoardList from '../components/BoardList.vue';

/** One's own notice board in the organization (staff). */
</script>

<template>
    <PageFrame guide="notices.guide.board" :title="t('notices.board.title')" :description="t('notices.board.text')" width="md">
        <BoardList />
    </PageFrame>
</template>
