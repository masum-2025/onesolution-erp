/**
 * Library screens (children of the app shell). Each page is its own chunk,
 * fetched when opened; texts load from the "library" namespace.
 */
const meta = { context: 'organization', ns: ['library'], module: 'library' };

export default [
    { path: 'library', name: 'library-desk', component: () => import('./pages/DeskPage.vue'), meta },
    { path: 'library/books', name: 'library-books', component: () => import('./pages/BooksPage.vue'), meta },
    { path: 'library/books/:id', name: 'library-book', component: () => import('./pages/BookPage.vue'), meta },
    { path: 'library/members', name: 'library-members', component: () => import('./pages/MembersPage.vue'), meta },
    { path: 'library/members/:id', name: 'library-member', component: () => import('./pages/MemberPage.vue'), meta },
    { path: 'library/loans', name: 'library-loans', component: () => import('./pages/LoansPage.vue'), meta },
    { path: 'library/fines', name: 'library-fines', component: () => import('./pages/FinesPage.vue'), meta },
    { path: 'library/ebooks', name: 'library-ebooks', component: () => import('./pages/EbooksPage.vue'), meta },
    { path: 'library/reports', name: 'library-reports', component: () => import('./pages/ReportsPage.vue'), meta },
    // A student's library in the client's portal (B2B2C); with a record, a parent looks at their child's.
    { path: 'portal/library/:record?', name: 'library-portal', component: () => import('./pages/PortalLibraryPage.vue'), meta: { ...meta, portal: true } },
];
