/**
 * Production planning screens (children of the app shell). Each page is its
 * own chunk, fetched when opened; texts load from the "production_planning" namespace.
 */
const meta = { context: 'organization', ns: ['production_planning'], module: 'production_planning' };

export default [
    { path: 'production-planning', name: 'production-planning', component: () => import('./pages/HomePage.vue'), meta },
    { path: 'production-planning/board', name: 'production-planning-board', component: () => import('./pages/BoardPage.vue'), meta },
    { path: 'production-planning/plans', name: 'production-planning-plans', component: () => import('./pages/PlansPage.vue'), meta },
    { path: 'production-planning/plans/:id', name: 'production-planning-plan', component: () => import('./pages/PlanPage.vue'), meta },
    { path: 'production-planning/materials', name: 'production-planning-materials', component: () => import('./pages/MaterialsPage.vue'), meta },
    { path: 'production-planning/setup', name: 'production-planning-setup', component: () => import('./pages/SetupPage.vue'), meta },
];
