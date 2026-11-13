/**
 * Class lecture screens (children of the app shell). Each page is its own
 * chunk, fetched when opened; texts load from the "education_lectures" namespace.
 */
const meta = { context: 'organization', ns: ['education_lectures'], module: 'education_lectures' };
const portal = { ...meta, portal: true };

export default [
    { path: 'lectures', name: 'lectures-list', component: () => import('./pages/LecturesPage.vue'), meta },
    { path: 'homework', name: 'homework-list', component: () => import('./pages/HomeworkPage.vue'), meta },
    { path: 'homework/:id/check', name: 'homework-check', component: () => import('./pages/HomeworkCheckPage.vue'), meta },
    { path: 'live-classes', name: 'live-classes', component: () => import('./pages/LiveClassesPage.vue'), meta },
    { path: 'live-classes/:id/attendance', name: 'live-attendance', component: () => import('./pages/LiveAttendancePage.vue'), meta },
    // A student's lectures, homework and live classes in the client's portal (B2B2C); with a record, a parent looks at their child's.
    { path: 'portal/lectures/:record?', name: 'lectures-portal', component: () => import('./pages/PortalLecturesPage.vue'), meta: portal },
    { path: 'portal/homework/:record?', name: 'homework-portal', component: () => import('./pages/PortalHomeworkPage.vue'), meta: portal },
    { path: 'portal/live-classes/:record?', name: 'live-classes-portal', component: () => import('./pages/PortalLiveClassesPage.vue'), meta: portal },
];
