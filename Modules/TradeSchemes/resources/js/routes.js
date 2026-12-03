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
    { path: 'trade-schemes/targets', name: 'trade-schemes-targets', component: () => import('./pages/TargetsPage.vue'), meta },
    { path: 'trade-schemes/targets/:id', name: 'trade-schemes-target', component: () => import('./pages/TargetPage.vue'), meta },
    { path: 'trade-schemes/commission', name: 'trade-schemes-commission', component: () => import('./pages/CommissionPage.vue'), meta },
    { path: 'trade-schemes/commission/plans/:id', name: 'trade-schemes-plan', component: () => import('./pages/CommissionPlanPage.vue'), meta },
    { path: 'trade-schemes/commission/runs/:id', name: 'trade-schemes-run', component: () => import('./pages/CommissionRunPage.vue'), meta },
    { path: 'trade-schemes/claims', name: 'trade-schemes-claims', component: () => import('./pages/ClaimsPage.vue'), meta },
    // A dealer's own targets and claims in the client's portal (B2B2C), from its portal record.
    { path: 'portal/trade-schemes/:record', name: 'trade-schemes-portal', component: () => import('./pages/PortalTradeSchemesPage.vue'), meta: { ...meta, portal: true } },
];
