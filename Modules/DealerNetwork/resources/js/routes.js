/**
 * Dealer network screens (children of the app shell). Each page is its own
 * chunk, fetched when opened; texts load from the "dealer_network" namespace.
 */
const meta = { context: 'organization', ns: ['dealer_network'], module: 'dealer_network' };

export default [
    { path: 'dealer-network', name: 'dealer-network', component: () => import('./pages/DealersPage.vue'), meta },
    { path: 'dealer-network/dealers', name: 'dealer-network-dealers', component: () => import('./pages/DealersPage.vue'), meta },
    { path: 'dealer-network/dealers/:id', name: 'dealer-network-dealer', component: () => import('./pages/DealerPage.vue'), meta },
    { path: 'dealer-network/territories', name: 'dealer-network-territories', component: () => import('./pages/TerritoriesPage.vue'), meta },
    { path: 'dealer-network/setup', name: 'dealer-network-setup', component: () => import('./pages/SetupPage.vue'), meta },
];
