/**
 * Online exam screens (children of the app shell). Each page is its own
 * chunk, fetched when opened; texts load from the "online_exam" namespace.
 */
const meta = { context: 'organization', ns: ['online_exam'], module: 'online_exam' };
const portal = { ...meta, portal: true };

export default [
    { path: 'online-exams', name: 'online-tests', component: () => import('./pages/TestsPage.vue'), meta },
    { path: 'online-exams/questions', name: 'online-questions', component: () => import('./pages/QuestionsPage.vue'), meta },
    { path: 'online-exams/instructions', name: 'online-instructions', component: () => import('./pages/InstructionsPage.vue'), meta },
    { path: 'online-exams/:id/results', name: 'online-results', component: () => import('./pages/ResultsPage.vue'), meta },
    // A student's tests in the client's portal (B2B2C); with a record, a parent looks at their child's.
    { path: 'portal/online-exams/:record?', name: 'online-tests-portal', component: () => import('./pages/PortalTestsPage.vue'), meta: portal },
    { path: 'portal/online-exam/take/:test', name: 'online-test-take', component: () => import('./pages/PortalTakePage.vue'), meta: portal },
    { path: 'portal/online-exam/attempts/:attempt/:record?', name: 'online-test-result', component: () => import('./pages/PortalResultPage.vue'), meta: portal },
];
