<script setup>
import { useRoute } from 'vue-router';
import { ArrowLeft } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import GuideButton from '@/components/GuideButton.vue';
import { t } from '@/lib/i18n';
import StudentFeesPanel from '../components/StudentFeesPanel.vue';

/**
 * One student's fees on their own page, opened from the fee counter. The
 * same panel is the fees tab of the student's page in Education.
 */
const route = useRoute();
</script>

<template>
    <div>
        <div class="mb-3 flex items-center justify-between gap-2">
            <AppButton variant="ghost" size="sm" :to="{ name: 'fees-counter' }" :icon="ArrowLeft">{{ t('education_fees.student.back') }}</AppButton>
            <GuideButton guide="education_fees.guide.student" :settings="{ name: 'module-settings', params: { module: 'education_fees' } }" />
        </div>
        <StudentFeesPanel :student-id="String(route.params.id)" titled />
    </div>
</template>
