import { enqueueOffline, offline } from '@/lib/offline';
import { t } from '@/lib/i18n';
import { textIn } from '@/lib/texts';

/** A title kept in several languages ({en, bn}) in the reader's language. */
export function titleOf(texts) {
    return texts ? textIn(texts) : '';
}

/** A copy's state -> badge tone. */
export function copyTone(status) {
    return { available: 'ok', on_loan: 'brand', damaged: 'warn', lost: 'bad', withdrawn: 'neutral' }[status] ?? 'neutral';
}

/** A loan as people read it: late (open and past due), out, back or lost. */
export function loanState(loan) {
    if (loan.status === 'open') return loan.days_late > 0 ? 'late' : 'out';
    return loan.status;
}

export function loanTone(state) {
    return { late: 'bad', out: 'brand', returned: 'ok', lost: 'warn' }[state] ?? 'neutral';
}

export function fineTone(status) {
    return { due: 'warn', billed: 'brand', paid: 'ok', waived: 'neutral' }[status] ?? 'neutral';
}

/** A scanned or typed code, tidied as the server reads it: trimmed, upper case, at most 50 characters. */
export function cleanCode(text) {
    return String(text ?? '').trim().toUpperCase().slice(0, 50);
}

/**
 * Sends a desk step now, or (no network, Offline mode on) keeps it on the
 * phone as a library.desk record to sync later. Only the codes are kept,
 * never a name. Returns { sent: true, result } or { sent: false }.
 */
export async function sendOrKeep(send, data) {
    if (globalThis.navigator?.onLine !== false) {
        try {
            return { sent: true, result: await send() };
        } catch (error) {
            if (error.code !== 'network') throw error;
        }
    }
    if (!offline.enabled) throw Object.assign(new Error(t('library.desk.offline_off')), { code: 'offline_off' });
    await enqueueOffline('library.desk', 'create', data);

    return { sent: false };
}

/** A short sound (and a buzz on phones) after a scan: high = done, low = look at the screen. */
export function signal(ok) {
    try {
        globalThis.navigator?.vibrate?.(ok ? 40 : [80, 60, 80]);
        const Context = globalThis.AudioContext ?? globalThis.webkitAudioContext;
        if (!Context) return;
        const sound = new Context();
        const tone = sound.createOscillator();
        const volume = sound.createGain();
        tone.frequency.value = ok ? 880 : 220;
        volume.gain.value = 0.08;
        tone.connect(volume).connect(sound.destination);
        tone.start();
        tone.stop(sound.currentTime + (ok ? 0.12 : 0.3));
        tone.onended = () => sound.close();
    } catch {
        // No sound here: the screen says it anyway.
    }
}
