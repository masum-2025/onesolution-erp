<script setup>
import { computed, ref } from 'vue';
import { CalendarPlus, CalendarRange, Globe, ListOrdered, Lock, PenLine, Users } from 'lucide-vue-next';
import { AppBadge, AppButton, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { formatDate, formatMoney } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { educationApi } from '../api';
import { useEducationSetup } from '../setup';
import { ADMISSION_STATUSES, roundTone } from '../lib';
import CapacityMeter from '../components/CapacityMeter.vue';
import RoundDialog from '../components/RoundDialog.vue';

/**
 * EDU-3b: admission rounds of this unit and below. Seen with education.admit
 * (to open a round's applications or merit list); made, changed, opened and
 * closed with education.admission_rounds. Each round shows its class and
 * session, dates, seats taken, fee, how many applications are in each status
 * and whether the website takes applications for it right now (and why not).
 */
const org = currentOrganization();
const education = educationApi(org.id);
const setup = useEducationSetup();

const list = useResource(() => education.rounds());
const rounds = computed(() => list.data.value?.data ?? []);
const canManage = computed(() => setup.can('admission_rounds'));
const websiteOff = computed(() => setup.data.value?.rules?.online_admission_open === false);

const editing = ref(null);
const dialogOpen = ref(false);
const moving = ref(null);

function openNew() {
    editing.value = null;
    dialogOpen.value = true;
}
function openEdit(round) {
    editing.value = round;
    dialogOpen.value = true;
}
function saved() {
    dialogOpen.value = false;
    list.reload();
}

async function move(round, status) {
    if (status === 'closed') {
        const confirmed = await confirmAction({
            title: t('education.rounds.close_title', { name: textIn(round.name) }),
            message: t('education.rounds.close_text'),
            confirmLabel: t('education.rounds.close'),
            danger: true,
        });
        if (!confirmed) return;
    }
    moving.value = round.id;
    try {
        await education.roundStep(round.id, { base_version: round.version, status });
        toast.success(status === 'open' ? t('education.rounds.opened') : t('education.rounds.closed'));
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('education.conflict') : error.message);
    } finally {
        moving.value = null;
        list.reload();
    }
}

const total = (round) => Object.values(round.counts ?? {}).reduce((sum, count) => sum + count, 0);
const admitted = (round) => round.counts?.admitted ?? 0;
const placeText = (round) => [setup.levelText(round.level_id), setup.sessionText(round.session_id)].filter(Boolean).join(' · ');
/** Why the website is not taking applications for a round now. */
function notTakingReason(round) {
    if (round.status === 'draft') return t('education.rounds.why.draft');
    if (round.status === 'closed') return t('education.rounds.why.closed');
    const today = new Date().toISOString().slice(0, 10);
    if (today < round.opens_on) return t('education.rounds.why.not_yet', { date: formatDate(round.opens_on) });
    if (today > round.closes_on) return t('education.rounds.why.ended', { date: formatDate(round.closes_on) });
    return t('education.rounds.why.rule');
}

const exported = computed(() => ({
    module: 'education',
    page: 'education.admission_rounds',
    columns: [
        { key: 'name', label: t('education.rounds.export.name'), value: (round) => textIn(round.name) },
        { key: 'place', label: t('education.rounds.export.place'), value: (round) => placeText(round) },
        { key: 'opens_on', label: t('education.rounds.export.opens_on'), value: (round) => formatDate(round.opens_on) },
        { key: 'closes_on', label: t('education.rounds.export.closes_on'), value: (round) => formatDate(round.closes_on) },
        { key: 'seats', label: t('education.rounds.export.seats'), value: (round) => (round.seats === null ? t('education.rounds.no_limit') : `${admitted(round)} / ${round.seats}`) },
        { key: 'fee', label: t('education.rounds.export.fee'), value: (round) => formatMoney({ amount: round.fee_minor, currency: round.currency }) },
        { key: 'applications', label: t('education.rounds.export.applications'), value: (round) => String(total(round)) },
        { key: 'status', label: t('education.rounds.export.status'), value: (round) => t(`education.round_statuses.${round.status}`) },
    ],
    rows: () => rounds.value,
}));
</script>

<template>
    <PageFrame
        guide="education.guide.rounds"
        :guide-settings="{ name: 'module-settings', params: { module: 'education' } }"
        :title="t('education.rounds.title')"
        :description="t('education.rounds.text')"
        :resource="list"
        :empty="{ when: !rounds.length, icon: CalendarRange, title: t('education.rounds.empty_title'), text: canManage ? t('education.rounds.empty_text') : t('education.rounds.empty_text_view') }"
        :skeleton-rows="4"
        width="full"
        :export="exported"
    >
        <template #actions>
            <AppButton v-if="canManage" variant="primary" :icon="CalendarPlus" :disabled="!setup.ready.value" @click="openNew">{{ t('education.rounds.new') }}</AppButton>
        </template>
        <template #top>
            <p v-if="websiteOff" class="mb-5 flex items-start gap-2 rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn print:hidden">
            <Lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span>
                {{ t('education.rounds.website_off') }}
                <RouterLink :to="{ name: 'module-settings', params: { module: 'education' } }" class="font-medium underline">{{ t('education.rounds.website_off_link') }}</RouterLink>
            </span>
        </p>
        </template>

        <div class="grid gap-4 md:grid-cols-2 2xl:grid-cols-3">
            <article v-for="round in rounds" :key="round.id" class="card flex flex-col p-5">
                <header class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="truncate text-[15px] font-semibold text-fg">{{ textIn(round.name) }}</h2>
                        <p class="mt-0.5 truncate text-[12.5px] text-muted">{{ placeText(round) }}<template v-if="setup.campusName(round.unit_id)"> · {{ setup.campusName(round.unit_id) }}</template></p>
                    </div>
                    <AppBadge :tone="roundTone(round.status)" dot class="shrink-0">{{ t(`education.round_statuses.${round.status}`) }}</AppBadge>
                </header>

                <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-2 text-[13px]">
                    <dt class="text-muted">{{ t('education.rounds.dates') }}</dt>
                    <dd class="text-end text-fg">{{ formatDate(round.opens_on) }} – {{ formatDate(round.closes_on) }}</dd>
                    <dt class="text-muted">{{ t('education.rounds.fee') }}</dt>
                    <dd class="tabular text-end text-fg">{{ round.fee_minor ? formatMoney({ amount: round.fee_minor, currency: round.currency }) : t('education.rounds.free') }}</dd>
                    <template v-if="round.test_on">
                        <dt class="text-muted">{{ t('education.rounds.test_on') }}</dt>
                        <dd class="text-end text-fg">{{ formatDate(round.test_on) }}</dd>
                    </template>
                </dl>

                <div class="mt-4">
                    <CapacityMeter v-if="round.seats" :taken="admitted(round)" :capacity="round.seats" />
                    <p v-else class="text-[12.5px] text-muted">{{ t('education.rounds.no_limit') }} · {{ t('education.rounds.admitted', { count: admitted(round) }) }}</p>
                </div>

                <ul class="mt-4 flex flex-wrap gap-1.5" :aria-label="t('education.rounds.by_status')">
                    <li v-for="status in ADMISSION_STATUSES.filter((key) => round.counts?.[key])" :key="status" class="rounded-full bg-subtle px-2.5 py-0.5 text-[12px] text-fg-2">
                        {{ t(`education.admission_statuses.${status}`) }} <span class="tabular font-semibold">{{ round.counts[status] }}</span>
                    </li>
                    <li v-if="!total(round)" class="text-[12.5px] text-muted">{{ t('education.rounds.no_applications') }}</li>
                </ul>

                <p class="mb-5 mt-4 flex items-start gap-1.5 text-[12.5px]" :class="round.taking ? 'text-ok' : 'text-muted'">
                    <Globe class="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                    {{ round.taking ? t('education.rounds.taking') : notTakingReason(round) }}
                </p>

                <footer class="mt-auto flex flex-wrap gap-2 border-t border-line pt-4 print:hidden">
                    <AppButton size="sm" :icon="Users" :to="{ name: 'education-admissions', query: { round: round.id } }">{{ t('education.rounds.applications') }}</AppButton>
                    <AppButton size="sm" :icon="ListOrdered" :to="{ name: 'education-admissions', query: { round: round.id, view: 'merit' } }">{{ t('education.rounds.merit') }}</AppButton>
                    <template v-if="canManage">
                        <AppButton size="sm" variant="ghost" :icon="PenLine" @click="openEdit(round)">{{ t('education.rounds.edit') }}</AppButton>
                        <AppButton v-if="round.status !== 'open'" size="sm" variant="primary" :loading="moving === round.id" @click="move(round, 'open')">{{ t('education.rounds.open') }}</AppButton>
                        <AppButton v-else size="sm" variant="danger-soft" :loading="moving === round.id" @click="move(round, 'closed')">{{ t('education.rounds.close') }}</AppButton>
                    </template>
                </footer>
            </article>
        </div>

        <RoundDialog :open="dialogOpen" :round="editing" @close="dialogOpen = false" @saved="saved" @conflict="saved" />
    </PageFrame>
</template>
