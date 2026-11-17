/**
 * Award screens (children of the app shell). Each page is its own chunk,
 * fetched when opened; texts load from the "recognition" namespace.
 */
const meta = { context: 'organization', ns: ['recognition'], module: 'recognition' };

export default [
    // ?new=1 opens "Give an award"; ?view=report shows the award report.
    { path: 'recognition', name: 'recognition', component: () => import('./pages/AwardsPage.vue'), meta },
    { path: 'recognition/types', name: 'recognition-types', component: () => import('./pages/TypesPage.vue'), meta },
    // A person's own awards in the client's portal (B2B2C); with a record, a parent looks at their child's.
    { path: 'portal/awards/:record?', name: 'recognition-portal', component: () => import('./pages/PortalAwardsPage.vue'), meta: { ...meta, portal: true } },
];
