import { ref } from 'vue';
import { confirmAction, toast } from '@/ui';
import { t } from '@/lib/i18n';

/**
 * A record's next step (send, approve, send back, end / close, settle),
 * asked first: the texts come from "trade_schemes.{group}.{step}…", sending
 * back always needs a reason, ending or closing an active record may have
 * one. The server checks who may take the step again (never the maker's
 * own approval) and the version seen.
 */
export function useSteps(group, send, done) {
    const busy = ref(null);
    async function step(name, row, title) {
        const finish = name === 'end' || name === 'close';
        const confirmed = await confirmAction({
            title: t(`trade_schemes.${group}.${name}_title`, { name: title }),
            message: t(`trade_schemes.${group}.${name}_text`),
            confirmLabel: t(`trade_schemes.${group}.${name}`),
            ...(name === 'reject' ? { reason: 'required' } : finish ? { reason: 'optional' } : {}),
            danger: finish,
        });
        if (!confirmed) return;
        busy.value = `${row.id}:${name}`;
        try {
            await send(row.id, name, { base_version: row.version, ...(confirmed.reason ? { reason: confirmed.reason } : {}) });
            toast.success(t(`trade_schemes.${group}.${name}_done`));
            done();
        } catch (error) {
            toast.error(error.message);
        } finally {
            busy.value = null;
        }
    }

    return { busy, step, isBusy: (row, name) => busy.value === `${row.id}:${name}` };
}
