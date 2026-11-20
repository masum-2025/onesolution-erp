/**
 * Factory screens (children of the app shell). Each page is its own chunk,
 * fetched when opened; texts load from the "factory_erp" namespace.
 */
const meta = { context: 'organization', ns: ['factory_erp'], module: 'factory_erp' };

export default [
    { path: 'factory', name: 'fac-orders', component: () => import('./pages/OrdersPage.vue'), meta },
    { path: 'factory/orders/:id', name: 'fac-order', component: () => import('./pages/OrderPage.vue'), meta },
    { path: 'factory/orders/:id/bundle-tickets', name: 'fac-bundle-tickets', component: () => import('./pages/BundleTicketsPage.vue'), meta },
    { path: 'factory/bundles', name: 'fac-bundles', component: () => import('./pages/BundleScanPage.vue'), meta },
    { path: 'factory/wip', name: 'fac-wip', component: () => import('./pages/WipPage.vue'), meta },
    { path: 'factory/downtime', name: 'fac-downtime', component: () => import('./pages/DowntimePage.vue'), meta },
    { path: 'factory/downtime-reasons', name: 'fac-downtime-reasons', component: () => import('./pages/DowntimeReasonsPage.vue'), meta },
    { path: 'factory/job-orders', name: 'fac-job-orders', component: () => import('./pages/JobOrdersPage.vue'), meta },
    { path: 'factory/job-orders/:id', name: 'fac-job-order', component: () => import('./pages/JobOrderPage.vue'), meta },
    { path: 'factory/job-orders/:id/gate-pass/:pass', name: 'fac-gate-pass', component: () => import('./pages/GatePassPage.vue'), meta },
    { path: 'factory/styles', name: 'fac-styles', component: () => import('./pages/StylesPage.vue'), meta },
    { path: 'factory/styles/:id', name: 'fac-style', component: () => import('./pages/StylePage.vue'), meta },
    { path: 'factory/fields', name: 'fac-fields', component: () => import('./pages/FieldsPage.vue'), meta },
    { path: 'factory/output', name: 'fac-output', component: () => import('./pages/OutputPage.vue'), meta },
    { path: 'factory/lines', name: 'fac-lines', component: () => import('./pages/LinesPage.vue'), meta },
    { path: 'factory/qc', name: 'fac-qc', component: () => import('./pages/QcPage.vue'), meta },
    { path: 'factory/capas', name: 'fac-capas', component: () => import('./pages/CapasPage.vue'), meta },
    { path: 'factory/capas/:id', name: 'fac-capa', component: () => import('./pages/CapaDetailPage.vue'), meta },
    { path: 'factory/qc-reports', name: 'fac-qc-reports', component: () => import('./pages/QcReportsPage.vue'), meta },
    { path: 'factory/inline', name: 'fac-inline', component: () => import('./pages/InlinePage.vue'), meta },
    { path: 'factory/incoming', name: 'fac-incoming', component: () => import('./pages/IncomingPage.vue'), meta },
    { path: 'factory/incoming/new', name: 'fac-incoming-new', component: () => import('./pages/IncomingFormPage.vue'), meta },
    { path: 'factory/incoming/:id', name: 'fac-incoming-one', component: () => import('./pages/IncomingDetailPage.vue'), meta },
    { path: 'factory/tickets', name: 'fac-tickets', component: () => import('./pages/TicketsPage.vue'), meta },
    { path: 'factory/shipments/:id', name: 'fac-shipment', component: () => import('./pages/ShipmentPage.vue'), meta },
    { path: 'factory/lcs', name: 'fac-lcs', component: () => import('./pages/LcsPage.vue'), meta },
    { path: 'factory/lcs/:id', name: 'fac-lc', component: () => import('./pages/LcPage.vue'), meta },
    { path: 'factory/defects', name: 'fac-defects', component: () => import('./pages/DefectTypesPage.vue'), meta },
    { path: 'factory/setup', name: 'fac-setup', component: () => import('./pages/ProductSetupPage.vue'), meta },
];
