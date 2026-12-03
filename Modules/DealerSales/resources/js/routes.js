/**
 * Dealer sales screens (children of the app shell). Each page is its own
 * chunk, fetched when opened; texts load from the "dealer_sales" namespace.
 */
const meta = { context: 'organization', ns: ['dealer_sales'], module: 'dealer_sales' };

export default [
    { path: 'dealer-sales', name: 'dealer-sales', component: () => import('./pages/PriceListsPage.vue'), meta },
    { path: 'dealer-sales/price-lists', name: 'dealer-sales-price-lists', component: () => import('./pages/PriceListsPage.vue'), meta },
    { path: 'dealer-sales/price-lists/:id', name: 'dealer-sales-price-list', component: () => import('./pages/PriceListPage.vue'), meta },
    { path: 'dealer-sales/credit', name: 'dealer-sales-credit', component: () => import('./pages/CreditPage.vue'), meta },
    { path: 'dealer-sales/dealers/:id', name: 'dealer-sales-dealer', component: () => import('./pages/DealerAccountPage.vue'), meta },
    { path: 'dealer-sales/orders', name: 'dealer-sales-orders', component: () => import('./pages/OrdersPage.vue'), meta },
    { path: 'dealer-sales/orders/:id', name: 'dealer-sales-order', component: () => import('./pages/OrderPage.vue'), meta },
    { path: 'dealer-sales/returns', name: 'dealer-sales-returns', component: () => import('./pages/ReturnsPage.vue'), meta },
    { path: 'dealer-sales/collections', name: 'dealer-sales-collections', component: () => import('./pages/CollectionsPage.vue'), meta },
    { path: 'dealer-sales/dues', name: 'dealer-sales-dues', component: () => import('./pages/DuesPage.vue'), meta },
    // A dealer's own prices, credit, deposit and orders in the client's portal (B2B2C), from its portal record.
    { path: 'portal/dealer-sales/:record', name: 'dealer-sales-portal', component: () => import('./pages/PortalDealerSalesPage.vue'), meta: { ...meta, portal: true } },
];
