/**
 * Calendar screens (children of the app shell). Each page is its own chunk,
 * fetched when opened; texts load from the "calendar" namespace.
 */
const meta = { context: 'organization', ns: ['calendar'], module: 'calendar' };

export default [
    { path: 'calendar', name: 'calendar-month', component: () => import('./pages/CalendarPage.vue'), meta },
    { path: 'calendar/holidays', name: 'calendar-holidays', component: () => import('./pages/HolidaysPage.vue'), meta },
    // A student's calendar in the client's portal (B2B2C); with a record, a parent looks at their child's.
    { path: 'portal/calendar/:record?', name: 'calendar-portal', component: () => import('./pages/PortalCalendarPage.vue'), meta: { ...meta, portal: true } },
];
