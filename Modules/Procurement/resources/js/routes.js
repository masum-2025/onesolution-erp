/**
 * Purchasing screens (children of the app shell). Each page is its own chunk,
 * fetched when opened; texts load from the "procurement" namespace.
 */
const meta = { context: 'organization', ns: ['procurement'], module: 'procurement' };

export default [
    { path: 'procurement', name: 'procurement', component: () => import('./pages/HomePage.vue'), meta },
    { path: 'procurement/requisitions', name: 'procurement-requisitions', component: () => import('./pages/RequisitionsPage.vue'), meta },
    { path: 'procurement/requisitions/new', name: 'procurement-requisition-new', component: () => import('./pages/RequisitionPage.vue'), meta },
    { path: 'procurement/requisitions/:id', name: 'procurement-requisition', component: () => import('./pages/RequisitionPage.vue'), meta },
    { path: 'procurement/rfqs', name: 'procurement-rfqs', component: () => import('./pages/RfqsPage.vue'), meta },
    { path: 'procurement/rfqs/new', name: 'procurement-rfq-new', component: () => import('./pages/RfqNewPage.vue'), meta },
    { path: 'procurement/rfqs/:id', name: 'procurement-rfq', component: () => import('./pages/RfqPage.vue'), meta },
    { path: 'procurement/orders', name: 'procurement-orders', component: () => import('./pages/OrdersPage.vue'), meta },
    { path: 'procurement/orders/new', name: 'procurement-order-new', component: () => import('./pages/OrderPage.vue'), meta },
    { path: 'procurement/orders/:id', name: 'procurement-order', component: () => import('./pages/OrderPage.vue'), meta },
    { path: 'procurement/orders/:id/receive', name: 'procurement-receive', component: () => import('./pages/ReceivePage.vue'), meta },
    { path: 'procurement/suppliers', name: 'procurement-suppliers', component: () => import('./pages/SuppliersPage.vue'), meta },
];
