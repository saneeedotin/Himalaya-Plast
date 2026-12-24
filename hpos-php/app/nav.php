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
        ['label' => 'Items (Inventory)', 'path' => '/items',         'perm' => ['Items', 'read'], 'icon' => 'box'],
        ['label' => 'Notifications', 'path' => '/notifications', 'perm' => null, 'icon' => 'bell'],
    ]],
    ['stage' => 1, 'items' => [
        ['label' => 'Enquiries', 'path' => '/enquiries', 'perm' => ['SalesOrders', 'read'], 'icon' => 'receipt'],
        ['label' => 'Customer leads', 'path' => '/customer-leads', 'perm' => ['Customers', 'read'], 'icon' => 'user-plus'],
        ['label' => 'Customers', 'path' => '/customers', 'perm' => ['Customers', 'read'], 'icon' => 'users'],
        ['label' => 'Reorder watch', 'path' => '/reorders', 'perm' => ['Customers', 'read'], 'icon' => 'repeat'],
    ]],
    ['stage' => 2, 'items' => [
        ['label' => 'Quotations', 'path' => '/quotations', 'perm' => ['SalesOrders', 'read'], 'icon' => 'receipt'],
    ]],
    ['stage' => 3, 'items' => [
        ['label' => 'Upload customer PO', 'path' => '/customer-pos/new', 'perm' => ['SalesOrders', 'create'], 'icon' => 'plus'],
        ['label' => 'Orders', 'path' => '/orders', 'perm' => ['SalesOrders', 'read'], 'icon' => 'shopping-cart'],
    ]],
    ['stage' => 4, 'items' => [
        ['label' => 'Planning board',   'path' => '/planning',     'perm' => ['WorkOrders', 'read'], 'icon' => 'calendar'],
        ['label' => 'Deadlines', 'path' => '/deadlines', 'perm' => ['SalesOrders', 'read'], 'icon' => 'clock'],
    ]],
    ['stage' => 5, 'items' => [
        ['label' => 'Buying advice',   'path' => '/buying-advice',   'perm' => ['PurchaseOrders', 'read'], 'icon' => 'lightbulb'],
        ['label' => 'Supplier POs', 'path' => '/purchase-orders', 'perm' => ['PurchaseOrders', 'read'], 'icon' => 'shopping-bag'],
        ['label' => 'Receive materials', 'path' => '/stock/receive', 'perm' => null, 'visible' => can('Stock', 'create') || can('PurchaseOrders', 'read'), 'match' => ['/scan/receive', '/receipts'], 'icon' => 'scan-line'],
        ['label' => 'Stock overview',   'path' => '/stock',         'perm' => ['Stock', 'read'], 'exact' => true, 'icon' => 'package'],
        ['label' => 'Stock ledger',     'path' => '/stock/ledger',  'perm' => ['Stock', 'read'], 'icon' => 'book-open'],
        ['label' => 'Suppliers',       'path' => '/suppliers',       'perm' => ['Suppliers', 'read'], 'match' => ['/leads'], 'icon' => 'truck'],
    ]],
    ['stage' => 6, 'items' => [
        ['label' => 'Work orders',      'path' => '/work-orders',  'perm' => ['WorkOrders', 'read'], 'icon' => 'workflow'],
        ['label' => 'Shop floor',       'path' => '/shop-floor',   'perm' => ['Production', 'read'], 'match' => ['/job-cards'], 'icon' => 'cpu'],
        ['label' => 'Machine stock',    'path' => '/machine-stock', 'perm' => ['Stock', 'read'], 'icon' => 'cpu'],
        ['label' => 'Production report', 'path' => '/reports/production', 'perm' => ['Production','read'], 'icon' => 'bar-chart'],
        ['label' => 'Production cartons','path' => '/production/cartons', 'perm' => ['Production','read'], 'icon' => 'package'],
        ['label' => 'Downtime',         'path' => '/downtime',     'perm' => ['Production', 'read'], 'icon' => 'alert-triangle'],
        ['label' => 'Hourly handovers',  'path' => '/handovers',    'perm' => ['Production', 'read'], 'icon' => 'arrow-right-left'],
    ]],
    ['stage' => 7, 'items' => [
        ['label' => 'QC machines',   'path' => '/quality/machines', 'perm' => ['QC', 'read'], 'icon' => 'cpu'],
        ['label' => 'QC sheets',     'path' => '/quality/sheets', 'perm' => ['QC', 'read'], 'match' => ['/quality/setup'], 'icon' => 'clipboard-list'],
        ['label' => 'QC report', 'path' => '/reports/quality', 'perm' => ['QC','read'], 'icon' => 'bar-chart'],
        ['label' => 'Batch inspections', 'path' => '/quality',   'perm' => ['QC', 'read'], 'exclude' => ['/quality/sheets', '/quality/machines', '/quality/setup'], 'icon' => 'shield-check'],
    ]],
    ['stage' => 8, 'items' => [
        ['label' => 'Pack cartons', 'path' => '/packing', 'perm' => ['Dispatch','read'], 'icon' => 'package', 'match'=>['/dispatch/new']],
        ['label' => 'Batches',          'path' => '/stock/batches', 'perm' => ['Stock', 'read'], 'icon' => 'layers'],
    ]],
    ['stage' => 9, 'items' => [
        ['label' => 'Dispatch report', 'path' => '/reports/dispatch', 'perm' => ['Dispatch','read'], 'icon' => 'bar-chart'],
        ['label' => 'Dispatch',      'path' => '/dispatch',      'perm' => ['Dispatch', 'read'], 'exclude' => ['/dispatch/new'], 'match' => ['/scan/dispatch'], 'icon' => 'truck'],
    ]],
    ['stage' => 10, 'items' => [
        ['label' => 'BookKeeper follow-up', 'path' => '/collections', 'perm' => ['Accounts', 'read'], 'icon' => 'receipt'],
        ['label' => 'Receivables',            'path' => '/receivables',       'perm' => ['Accounts', 'read'], 'icon' => 'activity'],
        ['label' => 'Payments',               'path' => '/payments',          'perm' => ['Accounts', 'read'], 'icon' => 'wallet'],
    ]],
    ['group' => 'Books & reports', 'collapsed' => true, 'items' => [
        ['label' => 'Supplier bills',         'path' => '/purchase-invoices', 'perm' => ['Accounts', 'read'], 'icon' => 'receipt'],
        ['label' => 'Payables',               'path' => '/payables',          'perm' => ['Accounts', 'read'], 'icon' => 'activity'],
        ['label' => 'Credit and debit notes', 'path' => '/credit-notes',      'perm' => ['Accounts', 'read'], 'icon' => 'file-minus'],
        ['label' => 'Books overview',     'path' => '/books',          'perm' => ['Accounts', 'read'], 'exact' => true, 'icon' => 'landmark'],
        ['label' => 'Reports',            'path' => '/books/reports',  'perm' => ['Accounts', 'read'], 'icon' => 'bar-chart'],
        ['label' => 'Day book',           'path' => '/books/vouchers', 'perm' => ['Accounts', 'read'], 'icon' => 'book-open'],
        ['label' => 'Ledger',             'path' => '/books/ledger',   'perm' => ['Accounts', 'read'], 'icon' => 'list'],
        ['label' => 'Exports',            'path' => '/exports',        'perm' => ['Accounts', 'read'], 'icon' => 'download'],
    ]],
    ['group' => 'Setup & admin', 'collapsed' => true, 'items' => [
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
