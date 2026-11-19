import { describe, expect, it } from 'vitest';
import { cpmToText, fileSize, previewTotals, statusTone, textToCpm } from '../../Modules/ProductDev/resources/js/lib';

describe('product development', () => {
    it('previews a cost sheet with the same numbers the server saves', () => {
        // The server test's dozen: fabric 2.400 kg +5% at 460.00, 24 buttons at 0.80, wash 60.00,
        // 12 minutes at 6.00 a minute, commercial 2%, profit 10%.
        const totals = previewTotals({ per_pieces: 12, smv_milli: 12000, cost_per_minute_milli: 600000, overhead_bp: 0, profit_bp: 1000 }, [
            { kind: 'material', consumption_milli: 2400, wastage_bp: 500, unit_price_minor: 46000 },
            { kind: 'material', consumption_milli: 24000, wastage_bp: 0, unit_price_minor: 80 },
            { kind: 'fixed', amount_minor: 6000 },
            { kind: 'percent', rate_bp: 200 },
        ]);
        expect(totals).toMatchObject({
            amounts: [115920, 1920, 6000, 4205], material_minor: 117840, labour_minor: 86400, other_minor: 10205,
            total_cost_minor: 214445, profit_minor: 21445, price_minor: 235890, piece_price_minor: 19658,
        });
    });

    it('rounds half up like the server, per piece', () => {
        const totals = previewTotals({ per_pieces: 1, smv_milli: 7333, cost_per_minute_milli: 65, overhead_bp: 250, profit_bp: 1200 }, [
            { kind: 'material', consumption_milli: 333, wastage_bp: 333, unit_price_minor: 199 },
            { kind: 'percent', rate_bp: 150 },
        ]);
        expect(totals).toMatchObject({ material_minor: 68, labour_minor: 0, other_minor: 1, total_cost_minor: 71, price_minor: 80 });
    });

    it('reads the cost per minute in the currency and keeps thousandths of its smallest unit', () => {
        expect(textToCpm('0.065', 'USD')).toBe(6500);
        expect(textToCpm('৬', 'BDT')).toBe(600000);
        expect(textToCpm('', 'USD')).toBe(0);
        expect(textToCpm('abc', 'USD')).toBeNull();
        expect(cpmToText(6500, 'USD')).toBe('0.065');
        expect(cpmToText(600000, 'BDT')).toBe('6');
    });

    it('names sizes and tones for reading', () => {
        expect(fileSize(200 * 1024)).toBe('200 KB');
        expect(fileSize(3 * 1024 * 1024)).toBe('3.0 MB');
        expect(statusTone('late')).toBe('bad');
        expect(statusTone('approved')).toBe('ok');
    });
});
