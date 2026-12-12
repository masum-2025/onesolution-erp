import { describe, expect, it } from 'vitest';
import {
    addDays,
    availableSteps,
    changedCustom,
    changedDetails,
    csvTemplate,
    customPayload,
    departmentsOf,
    fieldKeyFrom,
    hirePayload,
    initials,
    missingCustom,
    missingRequired,
    placeOf,
    statusTone,
    today,
    workPlaces,
} from '../../Modules/Hrm/resources/js/lib.js';
import { moduleRoutes } from './support/moduleRoutes.js';

describe('HRM screens', () => {
    it('registers its screens with the app shell, each a lazy page', () => {
        const names = moduleRoutes.map((route) => route.name);
        expect(names).toEqual(expect.arrayContaining(['hrm', 'hrm-hire', 'hrm-positions', 'hrm-departments', 'hrm-employee', 'hrm-fields', 'hrm-import']));
        moduleRoutes.forEach((route) => {
            expect(typeof route.component).toBe('function');
            expect(route.meta.ns).toContain(route.meta.module);
        });
    });

    it('shows statuses in their own tone and initials of any script', () => {
        expect(statusTone('active')).toBe('ok');
        expect(statusTone('probation')).toBe('warn');
        expect(statusTone('unknown')).toBe('neutral');
        expect(initials('rahima akter khan')).toBe('RA');
        expect(initials('  করিম   উদ্দিন ')).toBe('কউ');
        expect(initials('')).toBe('');
    });

    it('lists required details still empty, including address parts', () => {
        const form = { phone: ' ', national_id: '123', address: { line1: '', city: '' }, emergency_contact: { name: 'Mina' } };
        expect(missingRequired(form, ['phone', 'national_id', 'address', 'emergency_contact', 'email'])).toEqual(['phone', 'address', 'email']);
        expect(missingRequired(form, undefined)).toEqual([]);
    });

    it('counts probation days like the server', () => {
        expect(addDays('2026-10-01', 90)).toBe('2026-12-30');
        expect(addDays('2024-02-28', 1)).toBe('2024-02-29');
        expect(addDays('', 10)).toBeNull();
    });

    it('sends only filled details when hiring', () => {
        expect(
            hirePayload({ full_name: ' Rahima ', email: '', phone: '+880', address: { line1: 'Road 1', city: '' }, emergency_contact: { name: '', phone: '' }, manager_id: '' }),
        ).toEqual({ full_name: 'Rahima', phone: '+880', address: { line1: 'Road 1' } });
    });

    it('sends only changed details when editing, clearing with null', () => {
        expect(changedDetails({ phone: '+880', email: 'a@b.c', gender: null }, { phone: '+880', email: ' ', gender: 'female' })).toEqual({ email: null, gender: 'female' });
    });

    it('offers only the steps the status and permissions allow', () => {
        const all = { manage: true, exit: true };
        expect(availableSteps({ status: 'probation' }, all)).toEqual(['confirm', 'transfer', 'promote', 'notice', 'exit']);
        expect(availableSteps({ status: 'on_notice' }, all)).toEqual(['transfer', 'promote', 'exit']);
        expect(availableSteps({ status: 'exited' }, all)).toEqual(['rehire']);
        expect(availableSteps({ status: 'active' }, { manage: true, exit: false })).toEqual(['transfer', 'promote']);
        expect(availableSteps({ status: 'active' }, { manage: false, exit: false })).toEqual([]);
        expect(availableSteps(null, all)).toEqual([]);
    });

    it('sends extra field answers, keeping "no" and 0 but not empty ones', () => {
        expect(customPayload({ blood_group: 'o_pos', has_vehicle: false, years: 0, shift: '  ', note: null, city: ' Dhaka ' })).toEqual({
            blood_group: 'o_pos',
            has_vehicle: false,
            years: 0,
            city: 'Dhaka',
        });
        expect(hirePayload({ full_name: 'Rahima', custom: { has_vehicle: false, shift: '' } })).toEqual({ full_name: 'Rahima', custom: { has_vehicle: false } });
        expect(hirePayload({ full_name: 'Rahima', custom: { shift: '' } })).toEqual({ full_name: 'Rahima' });
    });

    it('sends only extra fields that changed, cleared ones as null', () => {
        expect(changedCustom({ blood_group: 'a_pos', has_vehicle: true, shift: 'Day' }, { blood_group: 'a_pos', has_vehicle: false, shift: '', years: '3' })).toEqual({
            has_vehicle: false,
            shift: null,
            years: '3',
        });
        expect(changedCustom(undefined, {})).toEqual({});
    });

    it('lists required extra fields still empty', () => {
        const fields = [{ key: 'blood_group', is_required: true }, { key: 'shift', is_required: false }, { key: 'has_vehicle', is_required: true }];
        expect(missingCustom(fields, { has_vehicle: false }).map((field) => field.key)).toEqual(['blood_group']);
    });

    it('suggests a field key from its English name', () => {
        expect(fieldKeyFrom('Blood group (ABO)')).toBe('blood_group_abo');
        expect(fieldKeyFrom('2nd phone')).toBe('nd_phone');
        expect(fieldKeyFrom('রক্তের গ্রুপ')).toBe('');
        expect(fieldKeyFrom('x')).toBe('');
    });

    it('builds the import template Excel reads as UTF-8', () => {
        expect(csvTemplate([{ key: 'full_name' }, { key: 'employment_type' }, { key: 'custom_shift' }])).toBe('\uFEFFfull_name,employment_type,custom_shift\r\n');
    });

    it("splits where someone works into branch and department, open ones only", () => {
        const units = [
            { id: "c", type: "company", parent_id: "g", depth: 1, status: "active" },
            { id: "b1", type: "branch", parent_id: "c", depth: 2, status: "active" },
            { id: "b2", type: "branch", parent_id: "c", depth: 2, status: "archived" },
            { id: "d1", type: "department", parent_id: "b1", depth: 3, status: "active" },
            { id: "d2", type: "department", parent_id: "b1", depth: 3, status: "archived" },
            { id: "d3", type: "department", parent_id: "c", depth: 2, status: "active" },
        ];
        expect(workPlaces(units).map((unit) => unit.id)).toEqual(["c", "b1"]);
        expect(departmentsOf(units, "b1").map((unit) => unit.id)).toEqual(["d1"]);
        expect(departmentsOf(units, "c").map((unit) => unit.id)).toEqual(["d3"]);
        expect(departmentsOf(units, "")).toEqual([]);
        expect(placeOf(units, "d1")).toBe("b1");
        expect(placeOf(units, "b1")).toBe("b1");
        expect(placeOf(units, "nope")).toBe("");
    });

    it("offers sub-departments under their department, by path, in the branch above them", () => {
        const units = [
            { id: "b1", type: "branch", parent_id: "c", depth: 2, status: "active", display_name: "B1" },
            { id: "o1", type: "branch", parent_id: "b1", depth: 3, status: "active", display_name: "Outlet" },
            { id: "p", type: "department", parent_id: "b1", depth: 3, status: "active", display_name: "Production" },
            { id: "q", type: "department", parent_id: "b1", depth: 3, status: "active", display_name: "Quality" },
            { id: "cut", type: "department", parent_id: "p", depth: 4, status: "active", display_name: "Cutting" },
            { id: "line", type: "department", parent_id: "cut", depth: 5, status: "active", display_name: "Line 1" },
            { id: "old", type: "department", parent_id: "q", depth: 4, status: "archived", display_name: "Old" },
            { id: "s", type: "department", parent_id: "o1", depth: 4, status: "active", display_name: "Sales" },
        ];
        expect(departmentsOf(units, "b1").map((unit) => [unit.id, unit.label, unit.level])).toEqual([
            ["p", "Production", 0], ["cut", "Production › Cutting", 1], ["line", "Production › Cutting › Line 1", 2], ["q", "Quality", 0],
        ]);
        expect(departmentsOf(units, "o1").map((unit) => unit.id)).toEqual(["s"]);
        expect(placeOf(units, "line")).toBe("b1");
        expect(placeOf(units, "s")).toBe("o1");
    });

    it("dates today by the reader clock, not UTC", () => {
        expect(today(new Date(2026, 9, 28, 1, 30))).toBe("2026-10-28");
    });
});
