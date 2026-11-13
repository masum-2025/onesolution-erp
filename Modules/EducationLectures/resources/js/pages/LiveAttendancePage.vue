<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { onBeforeRouteLeave, useRoute } from 'vue-router';
import { ArrowLeft, Check, CheckCheck, Save, Users, X } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { liveClassesApi } from '../api';
import { sendOrKeep } from '../actions';

/**
 * Who was at a live class, after it began: each student of the section
 * with the time they joined from the portal, present or absent. "Who
 * joined are present" starts the list; the teacher changes the rest.
 * Saving the same marks again changes nothing; without a network they are
 * kept on the phone (Offline mode) and sent later.
 */
const route = useRoute();
const api = liveClassesApi(currentOrganization().id);

const state = reactive({ loading: true, error: null });
const live = ref(null);
const students = ref([]);
const loaded = ref({});
const saving = ref(false);

async function load() {
    state.loading = true;
    state.error = null;
    try {
        const { data, meta } = await api.attendance(route.params.id);
        live.value = meta.live_class;
        students.value = data.map((row) => ({ ...row.student, joined_at: row.joined_at, status: row.status ?? (row.joined_at ? 'present' : null) }));
        loaded.value = Object.fromEntries(data.map((row) => [row.student.id, row.status]));
    } catch (error) {
        state.error = error;
    } finally {
        state.loading = false;
    }
}
watch(() => route.params.id, load, { immediate: true });

const counts = computed(() => ({
    present: students.value.filter((student) => student.status === 'present').length,
    absent: students.value.filter((student) => student.status === 'absent').length,
    open: students.value.filter((student) => !student.status).length,
}));
const changed = computed(() => students.value.filter((student) => student.status && student.status !== loaded.value[student.id]));
const when = computed(() => (live.value ? `${formatDate(`${live.value.class_on}T00:00:00Z`, { dateStyle: 'full', timeZone: 'UTC' })} · ${live.value.starts}–${live.value.ends}` : ''));
const joinedAt = (iso) => formatDate(iso, { timeStyle: 'short' });

function restAbsent() {
    for (const student of students.value) if (!student.status) student.status = 'absent';
}

async function save() {
    const marks = changed.value.map((student) => ({ student_id: student.id, status: student.status }));
    saving.value = true;
    try {
        const sent = await sendOrKeep(() => api.mark(route.params.id, { marks }), 'education_lectures.live_attendance', { live_class_id: route.params.id, marks });
        loaded.value = { ...loaded.value, ...Object.fromEntries(marks.map((mark) => [mark.student_id, mark.status])) };
        toast.success(sent.sent ? t('education_lectures.live.attendance_saved', { count: formatNumber(marks.length) }) : t('education_lectures.offline.kept'));
    } catch (error) {
        toast.error(error.errors?.marks?.[0] ?? error.message);
    } finally {
        saving.value = false;
    }
}

onBeforeRouteLeave(async () => {
    if (!changed.value.length) return true;
    return confirmAction({ title: t('education_lectures.live.leave_title'), message: t('education_lectures.live.leave_text'), confirmLabel: t('education_lectures.live.leave'), danger: true });
});
</script>

<template>
    <PageFrame guide="education_lectures.guide.live_attendance" :title="live ? t('education_lectures.live.attendance_of', { title: live.title }) : t('education_lectures.live.attendance')" :description="when" width="lg">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'live-classes' }">{{ t('education_lectures.live.back') }}</AppButton>
        </template>

        <div class="pb-24">
            <SkeletonRows v-if="state.loading && !students.length" :rows="8" />
            <ErrorState v-else-if="state.error" :error="state.error" @retry="load" />
            <template v-else>
                <div class="mb-3 flex flex-wrap items-center gap-1.5 rounded-xl bg-surface/95 p-2 shadow-xs ring-1 ring-line" aria-live="polite">
                    <span class="inline-flex items-center rounded-lg bg-ok-soft px-2 py-1 text-[12.5px] font-medium text-ok ring-1 ring-ok/25">{{ t('education_lectures.live.present') }} {{ formatNumber(counts.present) }}</span>
                    <span class="inline-flex items-center rounded-lg bg-bad-soft px-2 py-1 text-[12.5px] font-medium text-bad ring-1 ring-bad/25">{{ t('education_lectures.live.absent') }} {{ formatNumber(counts.absent) }}</span>
                    <span class="inline-flex items-center rounded-lg bg-subtle px-2 py-1 text-[12.5px] font-medium text-fg-2 ring-1 ring-line">{{ t('education_lectures.live.not_marked') }} {{ formatNumber(counts.open) }}</span>
                    <AppButton v-if="counts.open" class="ms-auto" size="sm" variant="ghost" :icon="CheckCheck" @click="restAbsent">{{ t('education_lectures.live.rest_absent') }}</AppButton>
                </div>
                <p class="mb-3 text-[12.5px] text-muted">{{ t('education_lectures.live.joined_note') }}</p>

                <section v-if="!students.length" class="card"><EmptyState :icon="Users" :title="t('education_lectures.live.no_students')" /></section>
                <ul v-else class="card divide-y divide-line">
                    <li v-for="student in students" :key="student.id" class="flex items-center gap-3 px-3 py-2">
                        <span class="tabular grid size-9 shrink-0 place-items-center rounded-full bg-subtle text-[13px] font-semibold text-fg-2" :title="t('education_lectures.check.roll')">{{ student.roll ? formatNumber(student.roll) : '–' }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-[14px] font-medium text-fg">{{ student.name }}</span>
                            <span class="block text-[12px] text-muted">{{ student.joined_at ? t('education_lectures.live.joined_at', { time: joinedAt(student.joined_at) }) : t('education_lectures.live.not_joined') }}</span>
                        </span>
                        <span class="flex shrink-0 gap-1.5" role="group" :aria-label="student.name">
                            <button type="button" class="inline-flex min-h-12 min-w-12 items-center justify-center gap-1 rounded-lg px-3 text-[13px] font-semibold ring-1 transition-colors"
                                :aria-pressed="student.status === 'present'" :aria-label="t('education_lectures.live.mark_present', { name: student.name })"
                                :class="student.status === 'present' ? 'bg-ok-soft text-ok ring-ok/40' : 'bg-surface text-muted ring-line hover:bg-subtle'" @click="student.status = 'present'">
                                <Check class="size-4" aria-hidden="true" /><span class="hidden sm:inline">{{ t('education_lectures.live.present') }}</span>
                            </button>
                            <button type="button" class="inline-flex min-h-12 min-w-12 items-center justify-center gap-1 rounded-lg px-3 text-[13px] font-semibold ring-1 transition-colors"
                                :aria-pressed="student.status === 'absent'" :aria-label="t('education_lectures.live.mark_absent', { name: student.name })"
                                :class="student.status === 'absent' ? 'bg-bad-soft text-bad ring-bad/40' : 'bg-surface text-muted ring-line hover:bg-subtle'" @click="student.status = 'absent'">
                                <X class="size-4" aria-hidden="true" /><span class="hidden sm:inline">{{ t('education_lectures.live.absent') }}</span>
                            </button>
                        </span>
                    </li>
                </ul>

                <div class="fixed inset-x-0 bottom-0 z-20 border-t border-line bg-surface/95 px-4 py-3 backdrop-blur lg:start-[272px]">
                    <div class="mx-auto flex max-w-6xl items-center gap-3">
                        <p class="min-w-0 flex-1 truncate text-[13px] text-muted">
                            {{ changed.length ? t('education_lectures.live.changes', { count: formatNumber(changed.length) }) : t('education_lectures.live.no_changes') }}
                        </p>
                        <AppButton variant="primary" size="lg" :icon="Save" :loading="saving" :disabled="!changed.length" @click="save">{{ t('education_lectures.live.save_attendance') }}</AppButton>
                    </div>
                </div>
            </template>
        </div>
    </PageFrame>
</template>
