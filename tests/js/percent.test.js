import { describe, expect, it } from 'vitest';
import { bpToPercent, percentToBp } from '@/lib/percent';

describe('shared percentages (EB-11)', () => {
    it('reads typed percentages as basis points, Bangla digits too', () => {
        expect(percentToBp('5')).toBe(500);
        expect(percentToBp('12.5')).toBe(1250);
        expect(percentToBp('১২.৫')).toBe(1250);
        expect(percentToBp('০.০৫')).toBe(5);
        expect(percentToBp('100')).toBe(10000);
        expect(percentToBp('0')).toBe(0);
    });

    it('refuses what is not a percentage', () => {
        expect(percentToBp('100.01')).toBeNull();
        expect(percentToBp('7.555')).toBeNull();
        expect(percentToBp('-3')).toBeNull();
        expect(percentToBp('abc')).toBeNull();
        expect(percentToBp('7.')).toBeNull();
        expect(percentToBp('')).toBeNull();
    });

    it('keeps each module\'s limits', () => {
        expect(percentToBp('', { empty: 0 })).toBe(0);
        expect(percentToBp('150', { max: null })).toBe(15000);
        expect(percentToBp('1000', { max: null })).toBeNull();
        expect(percentToBp('1000', { wholeDigits: 4, max: null })).toBe(100000);
        expect(percentToBp('0010', { wholeDigits: null })).toBe(1000);
    });

    it('writes basis points back as plain text', () => {
        expect(bpToPercent(1250)).toBe('12.5');
        expect(bpToPercent(5000)).toBe('50');
        expect(bpToPercent(5)).toBe('0.05');
        expect(bpToPercent(0)).toBe('0');
        expect(bpToPercent(-250)).toBe('-2.5');
        expect(bpToPercent(null)).toBe('');
        expect(bpToPercent(undefined, '—')).toBe('—');
    });
});
