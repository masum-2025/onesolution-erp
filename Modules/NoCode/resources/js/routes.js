/**
 * No-code apps screens (children of the app shell). Each page is its own
 * chunk, fetched when opened; texts load from the "nocode" namespace.
 */
const meta = { context: 'organization', ns: ['nocode'], module: 'nocode' };

export default [
    { path: 'no-code', name: 'nocode-apps', component: () => import('./pages/AppsPage.vue'), meta },
];
