import { beforeAll, describe, expect, it } from 'vitest';
import { phoneText } from '@/lib/format';
import { initI18n } from '@/lib/i18n';
import { formatQuantity, milliToText, quantityToMilli } from '@/lib/quantities';

beforeAll(() => initI18n(['en', 'bn'], 'en'));

describe('shared quantities (EB-10)', () => {
    it('reads typed quantities as thousandths, Bangla digits too', () => {
        expect(quantityToMilli('2.5')).toBe(2500);
        expect(quantityToMilli('১.২৫০')).toBe(1250);
        expect(quantityToMilli('1,200')).toBe(1200000);
        expect(quantityToMilli('0')).toBe(0);
        expect(quantityToMilli('')).toBeNull();
        expect(quantityToMilli('abc')).toBeNull();
    });

    it('keeps each module\'s limits', () => {
        expect(quantityToMilli('1.5', { decimals: 0 })).toBeNull();
        expect(quantityToMilli('1.2345')).toBeNull();
        expect(quantityToMilli('-2')).toBeNull();
        expect(quantityToMilli('-2', { signed: true })).toBe(-2000);
        expect(quantityToMilli('0', { aboveZero: true })).toBeNull();
        expect(quantityToMilli('1234567890', { wholeDigits: 9 })).toBeNull();
        expect(quantityToMilli('123456789', { wholeDigits: 9 })).toBe(123456789000);
    });

    it('writes thousandths back as text and in the reader\'s digits', () => {
        expect(milliToText(12500)).toBe('12.5');
        expect(milliToText(10000)).toBe('10');
        expect(milliToText(-1500)).toBe('-1.5');
        expect(milliToText(null)).toBe('');
        expect(formatQuantity(2500)).toBe('2.5');
        expect(formatQuantity(null)).toBe('—');
        expect(formatQuantity(undefined, '')).toBe('');
    });
});

describe('shared phone text', () => {
    it('shows Bangladesh numbers the local way and others as kept', () => {
        expect(phoneText('+8801711000000')).toBe('01711-000000');
        expect(phoneText('+966501234567')).toBe('+966501234567');
        expect(phoneText(null)).toBe('');
    });
});
