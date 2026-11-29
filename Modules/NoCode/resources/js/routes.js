/**
 * No-code apps screens (children of the app shell). Each page is its own
 * chunk, fetched when opened; texts load from the "nocode" namespace.
 */
const meta = { context: 'organization', ns: ['nocode'], module: 'nocode' };

export default [
    { path: 'no-code', name: 'nocode-apps', component: () => import('./pages/AppsPage.vue'), meta },
    // VB-5c: an installed app's lists, drawn by the shared generated list page (its texts come with its setup).
    { path: 'no-code/:app([a-z][a-z0-9_]{1,30})/:entity([a-z][a-z0-9-]{1,40})?', name: 'nocode-app', component: () => import('./pages/NoCodeAppPage.vue'), meta: { ...meta, ns: ['nocode', 'generated'] } },
];
