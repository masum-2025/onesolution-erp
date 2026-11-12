import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { i18n, initI18n } from '@/lib/i18n';
import { toasts } from '@/lib/toast';
import { copyText } from '@/lib/clipboard';

beforeAll(async () => {
    await initI18n(['en'], 'en');
    i18n.messages.en.core = { ...(i18n.messages.en.core ?? {}), words: { ...(i18n.messages.en.core?.words ?? {}), copied: 'Copied.', copy_failed: 'Could not copy. Select it yourself.' } };
});

afterEach(() => {
    toasts.splice(0);
    vi.unstubAllGlobals();
});

function clipboard(writeText) {
    vi.stubGlobal('navigator', { clipboard: { writeText } });
}

describe('copyText', () => {
    it('copies and says so with the shared word', async () => {
        const writeText = vi.fn().mockResolvedValue();
        clipboard(writeText);

        expect(await copyText('abc')).toBe(true);
        expect(writeText).toHaveBeenCalledWith('abc');
        expect(toasts.map((toast) => [toast.kind, toast.message])).toEqual([['success', 'Copied.']]);
    });

    it('tells what to do when the browser blocks the clipboard', async () => {
        clipboard(vi.fn().mockRejectedValue(new Error('blocked')));

        expect(await copyText('abc')).toBe(false);
        expect(toasts.map((toast) => [toast.kind, toast.message])).toEqual([['error', 'Could not copy. Select it yourself.']]);
    });

    it('takes its own messages, or none', async () => {
        clipboard(vi.fn().mockResolvedValue());
        await copyText('a', { done: 'Link copied.' });
        await copyText('b', { done: null });
        expect(toasts.map((toast) => toast.message)).toEqual(['Link copied.']);
    });
});
