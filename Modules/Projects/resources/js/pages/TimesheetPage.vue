<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Check, ChevronLeft, ChevronRight, Clock, Plus, Send, Undo2 } from 'lucide-vue-next';
import { PageFrame, localToday } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { projectsApi } from '../api';
import { hoursText, shiftDay, timeTone, weekDays } from '../lib';
import LogTimeDialog from '../components/LogTimeDialog.vue';

/**
 * My timesheet (PJ-6). "My week": the person's time over all projects, one
 * card per day (a row on phones), with "Log time" on each day that may
 * still change and "Send week" for approval. "To approve": time others
 * sent on the projects the person runs. The week's first day follows the
 * company's rule; the server checks every limit again.
 */
const org = currentOrganization();
const calls = projectsApi(org.id);
const route = useRoute();
const router = useRouter();

const tab = ref(route.query.tab === 'approve' ? 'approve' : 'week');
watch(tab, (value) => router.replace({ query: value === 'approve' ? { tab: 'approve' } : {} }));
const day = ref(typeof route.query.week === 'string' ? route.query.week : '');

const week = useResource(() => calls.week(day.value || localToday()));
const waiting = useResource(() => calls.waitingTime());
watch(day, () => week.reload());

const entries = computed(() => week.data.value?.data ?? []);
const meta = computed(() => week.data.value?.meta ?? null);
const days = computed(() => (meta.value ? weekDays(meta.value.week.start) : []));
const byDay = computed(() => Object.fromEntries(days.value.map((date) => [date, entries.value.filter((entry) => entry.worked_on === date)])));
const total = computed(() => entries.value.reduce((sum, entry) => sum + entry.minutes, 0));
const sendable = computed(() => entries.value.filter((entry) => entry.status === 'draft' || entry.status === 'returned').length);
const named = computed(() => Object.fromEntries((meta.value?.named ?? []).map((project) => [project.id, project])));
const groups = computed(() => waiting.data.value?.data ?? []);
const waitingCount = computed(() => groups.value.reduce((sum, group) => sum + group.entries.length, 0));
const tabs = computed(() => [
    { key: 'week', label: t('projects.timesheet.tab_week') },
    { key: 'approve', label: t('projects.timesheet.tab_approve'), count: waitingCount.value || undefined },
]);

const writable = (date) => meta.value && date <= meta.value.today && date >= shiftDay(meta.value.today, -meta.value.edit_days);
const busy = ref(false);
const logging = ref(null); // null, or { day?, entry? }
const returning = ref(null); // null, or { projectId, ids, text }

function move(weeks) {
    day.value = shiftDay(meta.value.week.start, weeks * 7);
}

async function send() {
    if (busy.value) return;
    busy.value = true;
    try {
        const result = await calls.sendWeek(meta.value.week.start);
        toast.success(t('projects.timesheet.sent', { count: formatNumber(result.data.sent) }));
        await week.reload();
    } catch (failure) {
        toast.error(failure.message);
    } finally {
        busy.value = false;
    }
}

async function decide(call, done) {
    if (busy.value) return;
    busy.value = true;
    try {
        const result = await call();
        toast.success(done(result));
        returning.value = null;
    } catch (failure) {
        toast.error(failure.message);
    } finally {
        busy.value = false;
        await waiting.reload();
    }
}
const approve = (group, ids) => decide(() => calls.approveTime(group.project.id, ids), (result) => t('projects.time.approved', { count: formatNumber(result.data.length) }));
const giveBack = () => decide(() => calls.returnTime(returning.value.projectId, returning.value.ids, returning.value.text.trim()), () => t('projects.time.returned'));
</script>

<template>
    <PageFrame guide="projects.guide.timesheet" :guide-settings="{ name: 'module-settings', params: { module: 'projects' } }" :title="t('projects.timesheet.title')" :description="t('projects.timesheet.text')" width="full">
        <template #actions>
            <AppButton v-if="tab === 'week' && meta?.projects.length" variant="primary" :icon="Plus" @click="logging = {}">{{ t('projects.time.log') }}</AppButton>
        </template>

        <AppTabs v-model="tab" :tabs="tabs" :label="t('projects.timesheet.title')" class="mb-4" />

        <template v-if="tab === 'week'">
            <SkeletonRows v-if="week.loading.value && !week.data.value" :rows="5" />
            <ErrorState v-else-if="week.error.value" :error="week.error.value" @retry="week.reload()" />
            <template v-else-if="meta">
                <div class="mb-4 flex flex-wrap items-center gap-2">
                    <AppButton size="icon" variant="ghost" :icon="ChevronLeft" class="rtl:rotate-180" :aria-label="t('projects.timesheet.previous')" @click="move(-1)" />
                    <p class="text-[14px] font-semibold">{{ formatDate(meta.week.start) }} – {{ formatDate(meta.week.end) }}</p>
                    <AppButton size="icon" variant="ghost" :icon="ChevronRight" class="rtl:rotate-180" :aria-label="t('projects.timesheet.next')" :disabled="meta.week.end >= meta.today" @click="move(1)" />
                    <AppButton v-if="meta.week.end < meta.today" size="sm" variant="ghost" @click="day = meta.today">{{ t('projects.timesheet.this_week') }}</AppButton>
                    <span class="tabular ms-auto text-[13px] text-muted">{{ t('projects.timesheet.week_total', { time: hoursText(total) }) }}</span>
                    <AppButton size="sm" variant="secondary" :icon="Send" :loading="busy" :disabled="!sendable" @click="send">{{ t('projects.timesheet.send', { count: formatNumber(sendable) }) }}</AppButton>
                </div>

                <section v-if="!meta.projects.length && !entries.length" class="card">
                    <EmptyState :icon="Clock" :title="t('projects.timesheet.empty_title')" :text="t('projects.timesheet.empty_text')" />
                </section>
                <div v-else class="grid grid-cols-1 gap-2 lg:grid-cols-7">
                    <section v-for="date in days" :key="date" class="card flex flex-col px-3 py-2.5" :class="date === meta.today ? 'ring-1 ring-brand' : ''" :aria-label="formatDate(date, { weekday: 'long', day: 'numeric', month: 'long' })">
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <h2 class="text-[13px] font-semibold">{{ formatDate(date, { weekday: 'short', day: 'numeric', month: 'short' }) }}</h2>
                            <span class="tabular text-[12.5px] text-muted">{{ byDay[date].length ? hoursText(byDay[date].reduce((sum, entry) => sum + entry.minutes, 0)) : '' }}</span>
                        </div>
                        <ul class="flex-1 space-y-1">
                            <li v-for="entry in byDay[date]" :key="entry.id">
                                <button type="button" class="w-full rounded-lg border border-line px-2 py-1.5 text-start disabled:cursor-default" :disabled="!entry.can.edit" @click="logging = { entry }">
                                    <span class="flex items-center justify-between gap-2">
                                        <span class="tabular text-[13px] font-semibold">{{ hoursText(entry.minutes) }}</span>
                                        <AppBadge :tone="entry.billed ? 'brand' : timeTone(entry.status)">{{ entry.billed ? t('projects.time.statuses.billed') : t(`projects.time.statuses.${entry.status}`) }}</AppBadge>
                                    </span>
                                    <span class="block truncate text-[12px] text-muted" dir="auto">{{ named[entry.project_id]?.code }} · {{ entry.task?.title ?? t('projects.time.whole_project') }}</span>
                                    <span v-if="entry.status === 'returned' && entry.return_note" class="block text-[12px] text-bad" dir="auto">{{ entry.return_note }}</span>
                                </button>
                            </li>
                        </ul>
                        <AppButton v-if="writable(date) && meta.projects.length" size="sm" variant="ghost" :icon="Plus" class="mt-1.5 self-start" @click="logging = { day: date }">{{ t('projects.timesheet.add_day') }}</AppButton>
                    </section>
                </div>

                <LogTimeDialog :open="!!logging" :calls="calls" :places="meta.projects" :entry="logging?.entry ?? null" :day="logging?.day ?? ''"
                    :today="meta.today" :edit-days="meta.edit_days" @close="logging = null" @saved="week.reload()" />
            </template>
        </template>

        <template v-else>
            <SkeletonRows v-if="waiting.loading.value && !waiting.data.value" :rows="4" />
            <ErrorState v-else-if="waiting.error.value" :error="waiting.error.value" @retry="waiting.reload()" />
            <section v-else-if="!groups.length" class="card">
                <EmptyState :icon="Check" :title="t('projects.timesheet.nothing_waiting')" :text="t('projects.timesheet.nothing_waiting_text')" />
            </section>
            <div v-else class="space-y-4">
                <section v-for="group in groups" :key="group.project.id" class="card px-5 py-4" :aria-label="group.project.name">
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-[14px] font-semibold">
                            <RouterLink :to="{ name: 'project', params: { id: group.project.id } }" class="hover:underline">{{ group.project.code }} · {{ group.project.name }}</RouterLink>
                        </h2>
                        <span class="flex flex-wrap gap-1.5">
                            <AppButton size="sm" variant="primary" :icon="Check" :disabled="busy" @click="approve(group, group.entries.map((entry) => entry.id))">
                                {{ t('projects.timesheet.approve_all', { count: formatNumber(group.entries.length) }) }}
                            </AppButton>
                            <AppButton size="sm" variant="ghost" :icon="Undo2" :disabled="busy" @click="returning = { projectId: group.project.id, ids: group.entries.map((entry) => entry.id), text: '' }">
                                {{ t('projects.time.return_picked') }}
                            </AppButton>
                        </span>
                    </div>
                    <ul class="divide-y divide-line">
                        <li v-for="entry in group.entries" :key="entry.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 text-[13px]">
                            <span class="tabular font-semibold">{{ hoursText(entry.minutes) }}</span>
                            <span dir="auto">{{ entry.user.name }}</span>
                            <span class="text-muted">{{ formatDate(entry.worked_on) }}</span>
                            <span class="min-w-0 flex-1 truncate text-muted" dir="auto">{{ entry.task?.title ?? t('projects.time.whole_project') }}<template v-if="entry.note"> · {{ entry.note }}</template></span>
                            <AppBadge v-if="!entry.billable" tone="outline">{{ t('projects.time.not_billable') }}</AppBadge>
                            <AppButton size="icon" variant="ghost" :icon="Check" :disabled="busy" :aria-label="t('projects.time.approve')" @click="approve(group, [entry.id])" />
                            <AppButton size="icon" variant="ghost" :icon="Undo2" :disabled="busy" :aria-label="t('projects.time.return')" @click="returning = { projectId: group.project.id, ids: [entry.id], text: '' }" />
                        </li>
                    </ul>
                </section>
            </div>

            <AppDialog :open="!!returning" :title="t('projects.time.return_title')" @close="returning = null">
                <form id="time-return" class="grid gap-3" novalidate @submit.prevent="giveBack">
                    <p class="text-[13.5px]">{{ t('projects.time.return_text') }}</p>
                    <AppField v-if="returning" v-slot="{ id }" :label="t('projects.time.what_to_change')">
                        <input :id="id" v-model="returning.text" class="field-input" maxlength="500" />
                    </AppField>
                </form>
                <template #footer>
                    <AppButton variant="ghost" @click="returning = null">{{ t('projects.common.cancel') }}</AppButton>
                    <AppButton variant="primary" type="submit" form="time-return" :loading="busy" :disabled="(returning?.text ?? '').trim().length < 3">{{ t('projects.time.return') }}</AppButton>
                </template>
            </AppDialog>
        </template>
    </PageFrame>
</template>
