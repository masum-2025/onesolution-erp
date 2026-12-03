/**
 * Trade schemes screens (children of the app shell). Each page is its own
 * chunk, fetched when opened; texts load from the "trade_schemes" namespace.
 */
const meta = { context: 'organization', ns: ['trade_schemes'], module: 'trade_schemes' };

export default [
    { path: 'trade-schemes', name: 'trade-schemes', component: () => import('./pages/SchemesPage.vue'), meta },
    { path: 'trade-schemes/schemes', name: 'trade-schemes-schemes', component: () => import('./pages/SchemesPage.vue'), meta },
    { path: 'trade-schemes/schemes/:id', name: 'trade-schemes-scheme', component: () => import('./pages/SchemePage.vue'), meta },
    { path: 'trade-schemes/budgets', name: 'trade-schemes-budgets', component: () => import('./pages/BudgetsPage.vue'), meta },
    { path: 'trade-schemes/budgets/:id', name: 'trade-schemes-budget', component: () => import('./pages/BudgetPage.vue'), meta },
];
