import { ref } from 'vue';
import { enqueueOffline, offline } from '@/lib/offline';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/**
 * One button's work on a list row: shows which row is busy, says what
 * happened, and reloads the list. Someone else's change in between
 * (version_conflict) reloads too, so the next try reads fresh data.
 */
export function useRowAction(reload) {
    const busy = ref(null);

    async function run(row, action, done) {
        busy.value = row.id;
        try {
            await action();
            if (done) toast.success(done);
            reload();
            return true;
        } catch (error) {
            toast.error(error.code === 'version_conflict' ? t('education_lectures.conflict') : error.errors?.file?.[0] ?? error.message);
            if (error.code === 'version_conflict') reload();
            return false;
        } finally {
            busy.value = null;
        }
    }

    return { busy, run };
}

/**
 * Sends a change now, or (no network, Offline mode on) keeps it on the
 * phone to sync later under its kind. Any other error is thrown as is.
 * Returns { sent: true, result } or { sent: false } when kept.
 */
export async function sendOrKeep(send, kind, data) {
    if (globalThis.navigator?.onLine !== false) {
        try {
            return { sent: true, result: await send() };
        } catch (error) {
            if (error.code !== 'network') throw error;
        }
    }
    if (!offline.enabled) throw Object.assign(new Error(t('education_lectures.offline.off')), { code: 'offline_off' });
    await enqueueOffline(kind, 'create', data);

    return { sent: false };
}
