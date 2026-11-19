/**
 * Product development screens (children of the app shell). Each page is its
 * own chunk, fetched when opened; texts load from the "product_dev" namespace.
 */
const meta = { context: 'organization', ns: ['product_dev'], module: 'product_dev' };

export default [
    { path: 'product-dev', name: 'product-dev', component: () => import('./pages/HomePage.vue'), meta },
    { path: 'product-dev/samples', name: 'product-dev-samples', component: () => import('./pages/SamplesPage.vue'), meta },
    { path: 'product-dev/samples/:id', name: 'product-dev-sample', component: () => import('./pages/SamplePage.vue'), meta },
    { path: 'product-dev/styles', name: 'product-dev-styles', component: () => import('./pages/StylesPage.vue'), meta },
    { path: 'product-dev/styles/:id', name: 'product-dev-style', component: () => import('./pages/StylePage.vue'), meta },
    { path: 'product-dev/cost-sheets', name: 'product-dev-cost-sheets', component: () => import('./pages/CostSheetsPage.vue'), meta },
    { path: 'product-dev/cost-sheets/:id', name: 'product-dev-cost-sheet', component: () => import('./pages/CostSheetPage.vue'), meta },
    { path: 'product-dev/costing', name: 'product-dev-costing', component: () => import('./pages/CostingPage.vue'), meta },
    { path: 'product-dev/setup', name: 'product-dev-setup', component: () => import('./pages/SetupPage.vue'), meta },
];
