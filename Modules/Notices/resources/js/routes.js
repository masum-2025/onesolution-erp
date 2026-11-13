/**
 * Notices screens (children of the app shell). Each page is its own chunk,
 * fetched when opened; texts load from the "notices" namespace.
 */
const meta = { context: 'organization', ns: ['notices'], module: 'notices' };

export default [
    { path: 'notices', name: 'notices-sent', component: () => import('./pages/SentPage.vue'), meta },
    // Static paths first so "board" and "templates" are never read as a notice id.
    { path: 'notices/new', name: 'notices-new', component: () => import('./pages/ComposePage.vue'), meta },
    { path: 'notices/board', name: 'notices-board', component: () => import('./pages/BoardPage.vue'), meta },
    { path: 'notices/templates', name: 'notices-templates', component: () => import('./pages/TemplatesPage.vue'), meta },
    { path: 'notices/:id', name: 'notices-show', component: () => import('./pages/NoticePage.vue'), meta },
    { path: 'notices/:id/edit', name: 'notices-edit', component: () => import('./pages/ComposePage.vue'), meta },
    // A student's or guardian's notice board in the client's portal (B2B2C).
    { path: 'portal/notices', name: 'notices-portal', component: () => import('./pages/PortalBoardPage.vue'), meta: { ...meta, portal: true } },
];
