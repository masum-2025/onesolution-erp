import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import CountInput from '@/components/CountInput.vue';
import { wholeNumber } from '@/lib/numbers';

describe('whole numbers people type (EB-12)', () => {
    it('reads Bangla and Latin digits, commas too', () => {
        expect(wholeNumber('১২')).toBe(12);
        expect(wholeNumber(' 1,000 ')).toBe(1000);
        expect(wholeNumber('০')).toBe(0);
    });

    it('refuses what is not a whole number within the limits', () => {
        expect(wholeNumber('1.5')).toBeNull();
        expect(wholeNumber('-2')).toBeNull();
        expect(wholeNumber('abc')).toBeNull();
        expect(wholeNumber('')).toBeNull();
        expect(wholeNumber('0', { min: 1 })).toBeNull();
        expect(wholeNumber('5', { max: 4 })).toBeNull();
        expect(wholeNumber('4', { min: 1, max: 4 })).toBe(4);
    });
});

describe('CountInput', () => {
    it('gives the model a number for Bangla digits and null for a mistake', async () => {
        const wrapper = mount(CountInput, { props: { modelValue: 2, min: 1 } });
        const input = wrapper.find('input');
        expect(input.element.value).toBe('2');
        await input.setValue('১০');
        expect(wrapper.emitted('update:modelValue').at(-1)).toEqual([10]);
        await input.setValue('0');
        expect(wrapper.emitted('update:modelValue').at(-1)).toEqual([null]);
        expect(input.attributes('aria-invalid')).toBe('true');
    });

    it('shows a value set from outside', async () => {
        const wrapper = mount(CountInput, { props: { modelValue: 1 } });
        await wrapper.setProps({ modelValue: 6 });
        expect(wrapper.find('input').element.value).toBe('6');
    });
});
