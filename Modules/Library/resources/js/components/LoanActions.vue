<script setup>
import { ref } from 'vue';
import { CalendarPlus, SearchX } from 'lucide-vue-next';
import { AppButton, confirmAction, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { useLibrarySetup } from '../setup';
import { titleOf } from '../lib';

/**
 * An open loan's desk steps: give more days (within the renewals the rule
 * allows, never for a late book) or mark the book lost (its price may be
 * charged, by the rule). Taking a book back is a scan at the desk.
 */
const props = defineProps({ loan: { type: Object, required: true } });
const emit = defineEmits(['changed']);
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();
const busy = ref('');

async function run(key, action, done) {
    busy.value = key;
    try {
        const answer = await action();
        toast.success(done(answer));
        emit('changed');
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('library.conflict') : error.message);
        if (error.code === 'version_conflict') emit('changed');
    } finally {
        busy.value = '';
    }
}

function renew() {
    run('renew', () => api.renew(props.loan.id, props.loan.version), (answer) => t('library.loans.renewed', { date: formatDate(answer.data.due_on) }));
}
async function lost() {
    const yes = await confirmAction({ title: t('library.loans.lost_title'), message: t('library.loans.lost_text', { title: titleOf(props.loan.book?.title) }), confirmLabel: t('library.loans.mark_lost'), danger: true });
    if (yes) run('lost', () => api.lost(props.loan.id, props.loan.version), () => t('library.loans.marked_lost'));
}
</script>

<template>
    <div v-if="loan.status === 'open' && setup.can('desk')" class="flex flex-wrap gap-1.5">
        <AppButton v-if="!loan.days_late && loan.renewals < (setup.rules.value.max_renewals ?? 0)" size="sm" :icon="CalendarPlus" :loading="busy === 'renew'" @click="renew">{{ t('library.loans.renew') }}</AppButton>
        <AppButton size="sm" variant="ghost" :icon="SearchX" :loading="busy === 'lost'" @click="lost">{{ t('library.loans.mark_lost') }}</AppButton>
    </div>
</template>
