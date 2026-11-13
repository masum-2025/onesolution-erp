<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { UserX, Video } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { formatDate, formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { portalClassworkApi } from '../api';
import { liveTone } from '../lib';

/**
 * Live classes in the client's portal: the student's section's classes
 * from a week ago on. "Join now" works from a few minutes before a class
 * until it ends: it records that the student came and opens the meeting
 * (a young child often joins on a parent's phone, so a guardian may too).
 */
const route = useRoute();
const record = computed(() => route.params.record || null);
const view = useResource(() => portalClassworkApi.liveClasses(record.value));
watch(record, () => view.reload());

const rows = computed(() => view.data.value?.data ?? []);
const meta = computed(() => view.data.value?.meta ?? {});
const coming = computed(() => rows.value.filter((item) => item.state === 'on' || item.state === 'upcoming'));
const past = computed(() => rows.value.filter((item) => item.state === 'over' || item.state === 'cancelled').reverse());
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'full', timeZone: 'UTC' });

const joining = ref(null);
const opened = ref({}); // class id -> what join sent back (code, passcode)
async function join(live) {
    // Open the tab now (a click), then point it at the meeting: a blocked pop-up is not lost.
    // ("noopener" would hand back no tab; the opener is cut by hand instead.)
    const tab = globalThis.open('', '_blank');
    if (tab) tab.opener = null;
    joining.value = live.id;
    try {
        const { data } = await portalClassworkApi.join(live.id, record.value);
        opened.value = { ...opened.value, [live.id]: data };
        if (tab) tab.location.href = data.join_url;
        else globalThis.location.assign(data.join_url);
    } catch (error) {
        tab?.close();
        toast.error(error.message);
        view.reload();
    } finally {
        joining.value = null;
    }
}
</script>

<template>
    <PageFrame guide="education_lectures.guide.portal_live" :title="t('education_lectures.portal_live.title')" :description="meta.student ? t('education_lectures.portal_live.text', { name: meta.student.name, minutes: formatNumber(meta.opens_minutes ?? 0) }) : ''" width="lg">
        <SkeletonRows v-if="view.loading.value && !view.data.value" :rows="4" />
        <section v-else-if="view.error.value?.status === 404" class="card">
            <EmptyState :icon="UserX" :title="t('education_lectures.portal.no_student')" :text="view.error.value.message" />
        </section>
        <ErrorState v-else-if="view.error.value" :error="view.error.value" @retry="view.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="Video" :title="t('education_lectures.portal_live.empty_title')" :text="t('education_lectures.portal_live.empty_text')" />
        </div>
        <template v-else>
            <section v-for="part in [{ key: 'coming', items: coming }, { key: 'past', items: past }]" :key="part.key" class="mb-6">
                <template v-if="part.items.length">
                    <h2 class="mb-2 text-[13px] font-semibold text-fg-2">{{ t(`education_lectures.portal_live.${part.key}`) }}</h2>
                    <ul class="space-y-2">
                        <li v-for="live in part.items" :key="live.id" class="card p-4" :class="live.can_join ? 'ring-2 ring-ok/40' : ''">
                            <div class="flex flex-wrap items-start gap-3">
                                <div class="min-w-0 flex-1">
                                    <p class="text-[12px] font-medium text-brand-text">{{ meta.subjects?.[live.subject_id] ? textIn(meta.subjects[live.subject_id].name) : '—' }}</p>
                                    <h3 class="text-[15px] font-semibold leading-snug text-fg">{{ live.title }}</h3>
                                    <p class="tabular mt-0.5 text-[12.5px] text-muted">
                                        {{ day(live.class_on) }} · {{ live.starts }}–{{ live.ends }}
                                        <template v-if="live.teacher_id && meta.teachers?.[live.teacher_id]"> · {{ meta.teachers[live.teacher_id] }}</template>
                                    </p>
                                </div>
                                <AppBadge :tone="liveTone(live.state)" dot>{{ t(`education_lectures.live.states.${live.state}`) }}</AppBadge>
                            </div>
                            <p v-if="live.note" class="mt-2 whitespace-pre-line text-[13px] text-fg-2">{{ live.note }}</p>
                            <p v-if="live.status === 'cancelled' && live.cancel_reason" class="mt-2 rounded-lg bg-bad-soft px-3 py-1.5 text-[12.5px] text-bad">{{ t('education_lectures.live.cancel_reason', { reason: live.cancel_reason }) }}</p>
                            <div v-if="live.can_join" class="mt-3 flex flex-wrap items-center gap-3">
                                <AppButton variant="primary" size="lg" :icon="Video" :loading="joining === live.id" @click="join(live)">{{ t('education_lectures.portal_live.join') }}</AppButton>
                                <span v-if="(opened[live.id] ?? live).meeting_code" class="text-[12.5px] text-fg-2">{{ t('education_lectures.live.meeting_code') }}: <b dir="ltr">{{ (opened[live.id] ?? live).meeting_code }}</b></span>
                                <span v-if="(opened[live.id] ?? live).passcode" class="text-[12.5px] text-fg-2">{{ t('education_lectures.live.passcode') }}: <b dir="ltr">{{ (opened[live.id] ?? live).passcode }}</b></span>
                            </div>
                            <p v-else-if="live.state === 'upcoming'" class="mt-2 text-[12.5px] text-muted">{{ t('education_lectures.portal_live.opens', { minutes: formatNumber(meta.opens_minutes ?? 0) }) }}</p>
                        </li>
                    </ul>
                </template>
            </section>
        </template>
    </PageFrame>
</template>
