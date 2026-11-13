/**
 * Class routine screens (children of the app shell). Each page is its own
 * chunk, fetched when opened; texts load from the "timetable" namespace.
 */
const meta = { context: 'organization', ns: ['timetable'], module: 'timetable' };

export default [
    { path: 'timetable', name: 'timetable-sections', component: () => import('./pages/TimetablePage.vue'), meta },
    { path: 'timetable/mine', name: 'timetable-mine', component: () => import('./pages/MyRoutinePage.vue'), meta },
    { path: 'timetable/clashes', name: 'timetable-clashes', component: () => import('./pages/ClashesPage.vue'), meta },
    { path: 'timetable/bells', name: 'timetable-bells', component: () => import('./pages/BellsPage.vue'), meta },
    { path: 'timetable/rooms', name: 'timetable-rooms', component: () => import('./pages/RoomsPage.vue'), meta },
    // A teacher's or a room's week, opened from a class on the grid.
    { path: 'timetable/teacher/:id', name: 'timetable-teacher', component: () => import('./pages/WeekPage.vue'), meta: { ...meta, kind: 'teacher' } },
    { path: 'timetable/room/:id', name: 'timetable-room', component: () => import('./pages/WeekPage.vue'), meta: { ...meta, kind: 'room' } },
    // A student's routine in the client's portal (B2B2C); with a record, a parent looks at their child's.
    { path: 'portal/timetable/:record?', name: 'timetable-portal', component: () => import('./pages/PortalTimetablePage.vue'), meta: { ...meta, portal: true } },
];
