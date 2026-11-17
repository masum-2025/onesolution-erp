/**
 * Fixed asset screens (children of the app shell). Each page is its own
 * chunk, fetched when opened; texts load from the "fixed_assets" namespace.
 */
const meta = { context: 'organization', ns: ['fixed_assets'], module: 'fixed_assets' };

export default [
    { path: 'fixed-assets', name: 'fixed-assets', component: () => import('./pages/RegisterPage.vue'), meta },
    { path: 'fixed-assets/assets/:id', name: 'fixed-assets-asset', component: () => import('./pages/AssetPage.vue'), meta },
    { path: 'fixed-assets/handovers', name: 'fixed-assets-handovers', component: () => import('./pages/HandoversPage.vue'), meta },
    { path: 'fixed-assets/depreciation', name: 'fixed-assets-depreciation', component: () => import('./pages/DepreciationPage.vue'), meta },
    { path: 'fixed-assets/disposals', name: 'fixed-assets-disposals', component: () => import('./pages/DisposalsPage.vue'), meta },
    { path: 'fixed-assets/reports', name: 'fixed-assets-reports', component: () => import('./pages/ReportsPage.vue'), meta },
    { path: 'fixed-assets/categories', name: 'fixed-assets-categories', component: () => import('./pages/CategoriesPage.vue'), meta },
    // QR tags on their own paper, for a label printer or A4 sticker sheets.
    { path: 'fixed-assets/labels', name: 'fixed-assets-labels', component: () => import('./pages/LabelsPage.vue'), meta },
    // What is lent to a student in the client's portal (B2B2C); with a record, a parent looks at their child's.
    { path: 'portal/fixed-assets/:record?', name: 'fixed-assets-portal', component: () => import('./pages/PortalAssetsPage.vue'), meta: { ...meta, portal: true } },
];
