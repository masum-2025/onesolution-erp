import { t } from '@/lib/i18n';
import { toast } from '@/lib/toast';

/**
 * Copies a text and says so (EB-6b: one copy for every "Copy" button).
 * When the browser blocks the clipboard the value stays on screen, and the
 * message says to select it by hand. `done` / `failed`: another message, or
 * null to stay quiet. Returns whether it was copied.
 */
export async function copyText(text, { done, failed } = {}) {
    try {
        await navigator.clipboard.writeText(text);
        if (done !== null) toast.success(done ?? t('core.words.copied'));
        return true;
    } catch {
        if (failed !== null) toast.error(failed ?? t('core.words.copy_failed'));
        return false;
    }
}
