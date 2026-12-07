import { can } from '@/lib/session';

/** Field force screens (children of the app shell); texts load from the "field_force" namespace. */
const meta = { context: 'organization', ns: ['field_force'], module: 'field_force' };

export default [
    // A supervisor who makes no visits opens the list.
    { path: 'field-force', name: 'field-force', component: () => (can('field_force.visit') ? import('./pages/MyVisitsPage.vue') : import('./pages/VisitsPage.vue')), meta },
    { path: 'field-force/me', name: 'field-force-me', component: () => import('./pages/MyVisitsPage.vue'), meta },
    { path: 'field-force/visits', name: 'field-force-visits', component: () => import('./pages/VisitsPage.vue'), meta },
];
