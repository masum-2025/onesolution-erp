<script setup>
import { computed, ref } from 'vue';
import { Plus, Trash2, Wallet } from 'lucide-vue-next';
import { DateInput, MoneyInput, PageFrame, localToday } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatMoney } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { projectsApi } from '../api';

/**
 * People's cost rates (PJ-7): what one hour of a person costs the company,
 * from a day on. A project's labour cost is its approved time at the rate
 * of each day, so a new rate never changes old time. Typed here, never read
 * from salaries; only who bills projects sets them, payroll may read them.
 */
const org = currentOrganization();
const calls = projectsApi(org.id);
const list = useResource(() => calls.costRates());

const rates = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? null);
const currency = computed(() => meta.value?.currency_code);
const editing = ref(null); // null, or { user_id, valid_from, rate_minor }
const errors = ref({});
const busy = ref(false);

// Per person: the rate now first, then the ones before and after it.
const people = computed(() => {
    const today = localToday();
    const groups = new Map();
    for (const rate of rates.value) {
        if (!groups.has(rate.user.id)) groups.set(rate.user.id, { user: rate.user, rates: [] });
        groups.get(rate.user.id).rates.push(rate);
    }
    return [...groups.values()]
        .map((group) => ({ ...group, now: group.rates.find((rate) => rate.valid_from <= today) ?? null }))
        .sort((a, b) => (a.user.name ?? '').localeCompare(b.user.name ?? ''));
});
const withoutRate = computed(() => (meta.value?.people ?? []).filter((person) => !people.value.some((group) => group.user.id === person.id)));

const exported = computed(() => ({
    module: 'projects',
    page: 'projects.cost_rates',
    columns: [
        { key: 'person', label: t('projects.rates.person'), value: (rate) => rate.user.name },
        { key: 'valid_from', label: t('projects.rates.valid_from'), value: (rate) => formatDate(rate.valid_from) },
        { key: 'rate', label: t('projects.rates.rate'), value: (rate) => formatMoney({ amount: rate.rate_minor, currency: rate.currency_code }) },
    ],
    rows: rates.value,
}));

function open(userId = '') {
    errors.value = {};
    editing.value = { user_id: userId || meta.value?.people[0]?.id || '', valid_from: localToday(), rate_minor: null };
}

async function save() {
    if (busy.value) return;
    busy.value = true;
    try {
        await calls.setCostRate({ ...editing.value });
        editing.value = null;
        toast.success(t('projects.rates.saved'));
        await list.reload();
    } catch (failure) {
        errors.value = failure.errors ?? {};
        if (!failure.errors) toast.error(failure.message);
    } finally {
        busy.value = false;
    }
}

async function remove(rate) {
    const answer = await confirmAction({
        title: t('projects.rates.remove_title'),
        message: t('projects.rates.remove_text', { name: rate.user.name ?? '', date: formatDate(rate.valid_from) }),
        confirmLabel: t('projects.rates.remove'),
        danger: true,
    });
    if (!answer) return;
    try {
        await calls.removeCostRate(rate.id, rate.version);
        await list.reload();
        // Undo: the same rate set again.
        toast.success(t('projects.rates.removed'), {
            action: {
                label: t('projects.team.undo'),
                run: async () => {
                    try {
                        await calls.setCostRate({ user_id: rate.user.id, valid_from: rate.valid_from, rate_minor: rate.rate_minor });
                    } catch (failure) {
                        toast.error(failure.message);
                    }
                    await list.reload();
                },
            },
        });
    } catch (failure) {
        toast.error(failure.message);
        await list.reload();
    }
}
</script>

<template>
    <PageFrame
        guide="projects.guide.rates"
        :guide-settings="{ name: 'module-settings', params: { module: 'projects' } }"
        :title="t('projects.rates.title')"
        :description="t('projects.rates.text')"
        :resource="list"
        :empty="{ when: !rates.length && !withoutRate.length, icon: Wallet, title: t('projects.rates.empty'), text: t('projects.rates.empty_text') }"
        :export="exported"
    >
        <template #actions>
            <AppButton v-if="meta?.can.set && meta.people.length" variant="primary" :icon="Plus" @click="open()">{{ t('projects.rates.add') }}</AppButton>
        </template>

        <ul class="grid gap-3 md:grid-cols-2">
            <li v-for="group in people" :key="group.user.id" class="card px-4 py-3">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <p class="text-[14px] font-semibold" dir="auto">{{ group.user.name }}</p>
                    <p class="tabular text-[14px] font-semibold">
                        {{ group.now ? t('projects.rates.per_hour', { amount: formatMoney({ amount: group.now.rate_minor, currency: group.now.currency_code }) }) : t('projects.rates.not_yet') }}
                    </p>
                </div>
                <ul class="divide-y divide-line text-[13px]">
                    <li v-for="rate in group.rates" :key="rate.id" class="flex items-center gap-2 py-1.5">
                        <span class="flex-1 text-muted">{{ t('projects.rates.from', { date: formatDate(rate.valid_from) }) }}</span>
                        <span class="tabular" :class="rate.id === group.now?.id ? 'font-semibold' : ''">{{ formatMoney({ amount: rate.rate_minor, currency: rate.currency_code }) }}</span>
                        <AppButton v-if="meta.can.set" size="icon" variant="ghost" :icon="Trash2" :aria-label="t('projects.rates.remove')" @click="remove(rate)" />
                    </li>
                </ul>
                <AppButton v-if="meta.can.set" size="sm" variant="ghost" :icon="Plus" class="mt-1" @click="open(group.user.id)">{{ t('projects.rates.new_rate') }}</AppButton>
            </li>
        </ul>

        <section v-if="withoutRate.length" class="card mt-4 px-4 py-3">
            <h2 class="mb-1 text-[14px] font-semibold">{{ t('projects.rates.without') }}</h2>
            <p class="mb-2 text-[12.5px] text-muted">{{ t('projects.rates.without_text') }}</p>
            <ul class="flex flex-wrap gap-2">
                <li v-for="person in withoutRate" :key="person.id">
                    <AppButton size="sm" variant="secondary" :icon="meta.can.set ? Plus : null" :disabled="!meta.can.set" @click="open(person.id)">{{ person.name }}</AppButton>
                </li>
            </ul>
        </section>

        <AppDialog :open="!!editing" :title="t('projects.rates.add_title')" @close="editing = null">
            <form v-if="editing" id="cost-rate" class="grid gap-3" novalidate @submit.prevent="save">
                <AppField v-slot="{ id }" :label="t('projects.rates.person')" :error="errors.user_id?.[0]">
                    <select :id="id" v-model="editing.user_id" class="field-input">
                        <option v-for="person in meta.people" :key="person.id" :value="person.id">{{ person.name }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('projects.rates.valid_from')" :hint="t('projects.rates.valid_from_hint')" :error="errors.valid_from?.[0]">
                    <DateInput :id="id" v-model="editing.valid_from" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('projects.rates.rate_label', { currency })" :hint="t('projects.rates.rate_hint')" :error="errors.rate_minor?.[0]">
                    <MoneyInput :id="id" v-model="editing.rate_minor" :currency="currency" />
                </AppField>
            </form>
            <template #footer>
                <AppButton variant="ghost" @click="editing = null">{{ t('projects.common.cancel') }}</AppButton>
                <AppButton variant="primary" type="submit" form="cost-rate" :loading="busy" :disabled="!editing?.user_id || !editing?.valid_from || !editing?.rate_minor">
                    {{ t('projects.common.save') }}
                </AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
