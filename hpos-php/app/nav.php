<?php
declare(strict_types=1);

/**
 * Start with today's work, then follow an order through the factory and into the books.
 * An item shows only when the user can read its resource. The database enforces access either way; this only hides links.
 *
 * 'perm' = [resource, action] or null for "any signed-in user".
 * 'match' = path prefixes that keep the item highlighted (defaults to its own path).
 * 'exclude' = path prefixes that must not highlight it (they belong to the next item).
 * 'collapsed' = a group that opens on demand or when it contains the current page.
 * 'icon' = a name from icon() in helpers.php.
 */
return [
    ['group' => null, 'items' => [
        ['label' => 'Dashboard', 'path' => '/', 'perm' => null, 'match' => [], 'icon' => 'layout-grid'],
        ['label' => 'Notifications', 'path' => '/notifications', 'perm' => null, 'icon' => 'bell'],
    ]],
    ['group' => 'Sales', 'items' => [
        ['label' => 'Orders', 'path' => '/orders', 'perm' => ['SalesOrders', 'read'], 'icon' => 'shopping-cart'],
        ['label' => 'Deadlines', 'path' => '/deadlines', 'perm' => ['SalesOrders', 'read'], 'icon' => 'clock'],
        ['label' => 'Reorder watch', 'path' => '/reorders', 'perm' => ['Customers', 'read'], 'icon' => 'repeat'],
        ['label' => 'Customers', 'path' => '/customers', 'perm' => ['Customers', 'read'], 'icon' => 'users'],
        ['label' => 'Customer leads', 'path' => '/customer-leads', 'perm' => ['Customers', 'read'], 'icon' => 'user-plus'],
    ]],
    ['group' => 'Purchasing', 'items' => [
        ['label' => 'Buying advice',   'path' => '/buying-advice',   'perm' => ['PurchaseOrders', 'read'], 'icon' => 'lightbulb'],
        ['label' => 'Purchase orders', 'path' => '/purchase-orders', 'perm' => ['PurchaseOrders', 'read'], 'icon' => 'shopping-bag'],
        ['label' => 'Suppliers',       'path' => '/suppliers',       'perm' => ['Suppliers', 'read'], 'match' => ['/leads'], 'icon' => 'truck'],
    ]],
    ['group' => 'Receiving & stock', 'items' => [
        ['label' => 'Receive material', 'path' => '/stock/receive', 'perm' => ['Stock', 'create'], 'match' => ['/scan/receive'], 'icon' => 'scan-line'],
        ['label' => 'Goods receipts',   'path' => '/receipts',      'perm' => ['PurchaseOrders', 'read'], 'icon' => 'clipboard-list'],
        ['label' => 'Stock overview',   'path' => '/stock',         'perm' => ['Stock', 'read'], 'exact' => true, 'icon' => 'package'],
        ['label' => 'Batches',          'path' => '/stock/batches', 'perm' => ['Stock', 'read'], 'icon' => 'layers'],
        ['label' => 'Stock ledger',     'path' => '/stock/ledger',  'perm' => ['Stock', 'read'], 'icon' => 'book-open'],
        ['label' => 'Adjust stock',     'path' => '/stock/adjust',  'perm' => ['Stock', 'create'], 'icon' => 'sliders'],
    ]],
    ['group' => 'Production', 'items' => [
        ['label' => 'Work orders',      'path' => '/work-orders',  'perm' => ['WorkOrders', 'read'], 'icon' => 'workflow'],
        ['label' => 'Planning board',   'path' => '/planning',     'perm' => ['WorkOrders', 'read'], 'icon' => 'calendar'],
        ['label' => 'Machine stock',    'path' => '/machine-stock', 'perm' => ['Stock', 'read'], 'icon' => 'cpu'],
        ['label' => 'Mixing check',     'path' => '/scan/mixing',  'perm' => ['Production', 'create'], 'icon' => 'flask'],
        ['label' => 'Shop floor',       'path' => '/shop-floor',   'perm' => ['Production', 'read'], 'icon' => 'cpu'],
        ['label' => 'Downtime',         'path' => '/downtime',     'perm' => ['Production', 'read'], 'icon' => 'alert-triangle'],
        ['label' => 'Shift handovers',  'path' => '/handovers',    'perm' => ['Production', 'read'], 'icon' => 'arrow-right-left'],
    ]],
    ['group' => 'Quality & dispatch', 'items' => [
        ['label' => 'QC machines',   'path' => '/quality/machines', 'perm' => ['QC', 'read'], 'icon' => 'cpu'],
        ['label' => 'QC sheets',     'path' => '/quality/sheets', 'perm' => ['QC', 'read'], 'match' => ['/quality/setup'], 'icon' => 'clipboard-list'],
        ['label' => 'Batch inspections', 'path' => '/quality',   'perm' => ['QC', 'read'], 'exclude' => ['/quality/sheets', '/quality/machines', '/quality/setup'], 'icon' => 'shield-check'],
        ['label' => 'Dispatch',      'path' => '/dispatch',      'perm' => ['Dispatch', 'read'], 'match' => ['/scan/dispatch'], 'icon' => 'truck'],
    ]],
    ['group' => 'Billing & payments', 'items' => [
        ['label' => 'Sales invoices',         'path' => '/invoices',          'perm' => ['Accounts', 'read'], 'icon' => 'file-spreadsheet'],
        ['label' => 'Receivables',            'path' => '/receivables',       'perm' => ['Accounts', 'read'], 'icon' => 'activity'],
        ['label' => 'Supplier bills',         'path' => '/purchase-invoices', 'perm' => ['Accounts', 'read'], 'icon' => 'receipt'],
        ['label' => 'Payables',               'path' => '/payables',          'perm' => ['Accounts', 'read'], 'icon' => 'activity'],
        ['label' => 'Payments',               'path' => '/payments',          'perm' => ['Accounts', 'read'], 'icon' => 'wallet'],
        ['label' => 'Credit and debit notes', 'path' => '/credit-notes',      'perm' => ['Accounts', 'read'], 'icon' => 'file-minus'],
    ]],
    ['group' => 'Books & reports', 'items' => [
        ['label' => 'Books overview',     'path' => '/books',          'perm' => ['Accounts', 'read'], 'exact' => true, 'icon' => 'landmark'],
        ['label' => 'Reports',            'path' => '/books/reports',  'perm' => ['Accounts', 'read'], 'icon' => 'bar-chart'],
        ['label' => 'Day book',           'path' => '/books/vouchers', 'perm' => ['Accounts', 'read'], 'icon' => 'book-open'],
        ['label' => 'Ledger',             'path' => '/books/ledger',   'perm' => ['Accounts', 'read'], 'icon' => 'list'],
        ['label' => 'Exports',            'path' => '/exports',        'perm' => ['Accounts', 'read'], 'icon' => 'download'],
    ]],
    ['group' => 'Setup & admin', 'collapsed' => true, 'items' => [
        ['label' => 'Items',        'path' => '/items',         'perm' => ['Items', 'read'], 'icon' => 'box'],
        ['label' => 'Bills of materials', 'path' => '/boms',   'perm' => ['BOMs', 'read'], 'icon' => 'workflow'],
        ['label' => 'Workstations', 'path' => '/workstations', 'perm' => ['Workstations', 'read'], 'match' => ['/dies'], 'icon' => 'server'],
        ['label' => 'Chart of accounts', 'path' => '/books/accounts', 'perm' => ['Accounts', 'read'], 'match' => ['/books/opening'], 'icon' => 'layers'],
        ['label' => 'Users',    'path' => '/users',    'perm' => ['users', 'read'], 'icon' => 'user'],
        ['label' => 'Settings', 'path' => '/settings', 'perm' => ['users', 'read'], 'icon' => 'sliders'],
    ]],
    ['group' => 'Account', 'items' => [
        ['label' => 'My profile', 'path' => '/account', 'perm' => null, 'icon' => 'user', 'match' => ['/account/password']],
    ]],
];
