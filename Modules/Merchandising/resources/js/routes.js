/**
 * Merchandising screens (children of the app shell). Each page is its own
 * chunk, fetched when opened; texts load from the "merchandising" namespace.
 */
const meta = { context: 'organization', ns: ['merchandising'], module: 'merchandising' };

export default [
    { path: 'merchandising', name: 'merchandising', component: () => import('./pages/HomePage.vue'), meta },
    { path: 'merchandising/inquiries', name: 'merchandising-inquiries', component: () => import('./pages/InquiriesPage.vue'), meta },
    { path: 'merchandising/inquiries/new', name: 'merchandising-inquiry-new', component: () => import('./pages/InquiryPage.vue'), meta },
    { path: 'merchandising/inquiries/:id', name: 'merchandising-inquiry', component: () => import('./pages/InquiryPage.vue'), meta },
    { path: 'merchandising/orders', name: 'merchandising-orders', component: () => import('./pages/OrdersPage.vue'), meta },
    { path: 'merchandising/orders/:id', name: 'merchandising-order', component: () => import('./pages/OrderPage.vue'), meta },
    { path: 'merchandising/tna', name: 'merchandising-tna', component: () => import('./pages/TnaPage.vue'), meta },
    { path: 'merchandising/tna-templates', name: 'merchandising-tna-templates', component: () => import('./pages/TnaTemplatesPage.vue'), meta },
];
