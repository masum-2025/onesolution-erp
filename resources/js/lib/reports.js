/**
 * The reports page (EDU-16): which modules' reports match a search (the
 * module's name, or a report's name or line, in any case), and the short
 * list of reports opened last (newest first, each once, at most four).
 */
export function matchReports(modules, search) {
    const needle = String(search ?? '').trim().toLowerCase();
    if (!needle) return modules;
    const has = (text) => String(text ?? '').toLowerCase().includes(needle);

    return modules
        .map((module) => (has(module.name) ? module : { ...module, reports: module.reports.filter((report) => has(report.label) || has(report.description)) }))
        .filter((module) => module.reports.length);
}

export const RECENT_REPORTS = 4;

export function rememberReport(keys, key) {
    return [key, ...keys.filter((item) => item !== key)].slice(0, RECENT_REPORTS);
}
