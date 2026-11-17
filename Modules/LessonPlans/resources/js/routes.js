/**
 * Syllabus and lesson plan screens (children of the app shell). Each page is
 * its own chunk, fetched when opened; texts load from the "lesson_plans" namespace.
 */
const meta = { context: 'organization', ns: ['lesson_plans'], module: 'lesson_plans' };

export default [
    { path: 'lesson-plans', name: 'lesson-plans-plan', component: () => import('./pages/PlanPage.vue'), meta },
    { path: 'lesson-plans/syllabus', name: 'lesson-plans-syllabus', component: () => import('./pages/SyllabusPage.vue'), meta },
    { path: 'lesson-plans/progress', name: 'lesson-plans-progress', component: () => import('./pages/ProgressPage.vue'), meta },
    // What was taught, in the client's portal (B2B2C); with a record, a parent looks at their child's.
    { path: 'portal/lesson-plans/:record?', name: 'lesson-plans-portal', component: () => import('./pages/PortalLessonPlanPage.vue'), meta: { ...meta, portal: true } },
];
