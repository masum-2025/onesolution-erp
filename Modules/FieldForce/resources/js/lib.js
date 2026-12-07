/**
 * Field force helpers for the screens: the visits right now (the server's
 * state plus taps still waiting on this phone) and outlets by distance. The
 * server checks and keeps everything; these only show.
 */
export const VISIT_KIND = 'field_force.visit';
export const OUTCOMES = ['order', 'no_order', 'closed'];

/** Metres between two points in millionths of a degree (as the server works it out). */
export function metresBetween(a, b) {
    const rad = (micro) => ((micro / 1000000) * Math.PI) / 180;
    const dLat = rad(b.latitude_micro - a.latitude_micro);
    const dLng = rad(b.longitude_micro - a.longitude_micro);
    const h = Math.sin(dLat / 2) ** 2 + Math.cos(rad(a.latitude_micro)) * Math.cos(rad(b.latitude_micro)) * Math.sin(dLng / 2) ** 2;
    return Math.round(2 * 6371008 * Math.asin(Math.min(1, Math.sqrt(h))));
}

/** Outlets with metres from here, nearest first; without a saved point (or a place) last, in their order. */
export function nearestFirst(outlets, here) {
    if (!here) return outlets.map((outlet) => ({ ...outlet, metres: null }));
    return outlets
        .map((outlet) => ({ ...outlet, metres: outlet.latitude_micro === null || outlet.longitude_micro === null ? null : metresBetween(here, outlet) }))
        .sort((a, b) => (a.metres ?? Infinity) - (b.metres ?? Infinity) || 0);
}

/** Outlets whose name, number or phone has the text. */
export function findOutlets(outlets, text) {
    const needle = text.trim().toLowerCase();
    return needle ? outlets.filter((outlet) => [outlet.name, outlet.number, outlet.phone].some((value) => String(value ?? '').toLowerCase().includes(needle))) : outlets;
}

/**
 * state: { current, today } from the server; operations: waiting visit taps, oldest first;
 * names: outlet id -> name; serverTime: a phone's time (ms) as the server's clock would say.
 */
export function visitView(state, operations, names, serverTime) {
    let current = state.current;
    let today = current && !state.today.some((visit) => visit.id === current.id) ? [current, ...state.today] : [...state.today];
    for (const { op_id: opId, data, made_at: madeAt } of operations) {
        const at = serverTime(Date.parse(madeAt));
        if (data.step === 'start') {
            // The server may have got this one already (its answer was lost).
            if (today.some((visit) => visit.op_id === opId)) continue;
            current = { id: null, op_id: opId, dealer_id: data.dealer_id, dealer_name: names[data.dealer_id] ?? null, started_at: at, ended_at: null, outcome: null, place_check: null, is_short: false, waiting: true };
            today = [current, ...today];
        } else {
            today = today.map((visit) => (visit.op_id === data.visit_op_id && !visit.ended_at
                ? { ...visit, ended_at: at, minutes: Math.max(0, Math.floor((Date.parse(at) - Date.parse(visit.started_at)) / 60000)), outcome: data.outcome, note: data.note ?? null, waiting: true }
                : visit));
            if (current?.op_id === data.visit_op_id) current = null;
        }
    }
    return { current, today };
}

/** Whether work runs, after the timer taps still waiting on this phone. */
export function workingNow(working, timerOperations) {
    const last = timerOperations.at(-1)?.data.step;
    return last ? ['in', 'resume'].includes(last) : working;
}

/** What a supervisor looks at: the place did not match, or the visit was very short. */
export function visitFlags(visit) {
    return [...(visit.place_check && visit.place_check !== 'matched' ? [visit.place_check] : []), ...(visit.is_short ? ['short'] : [])];
}

/** Badge tone per outcome (none yet: running). */
export function outcomeTone(outcome) {
    return { order: 'ok', no_order: 'neutral', closed: 'warn' }[outcome] ?? 'brand';
}
