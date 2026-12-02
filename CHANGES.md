# Himalaya Plast ERP changes

## 3 December 2026

### Owner navigation

- Dashboard and Notifications come first, followed by Sales, Purchasing, Receiving & Stock, Production, Quality & Dispatch, Billing & Payments, and Books & Reports.
- Customers and suppliers sit with Sales and Purchasing. Setup & Admin stays collapsed unless opened or a setup page is active.

### Orders, production and dispatch

- Orders identify finished products with missing or empty bills of materials. Staff with permission can open the recipe form with the product already selected. Confirmation and production output now require a usable recipe.
- Production respects material reserved for other orders. Stock reductions are checked under item locks.
- Packing shows eligible QC-passed batches, reserves carton quantities, and checks stock and QC again at loading. Additional output requires a fresh QC pass. Partial shipments keep the order open.

### Upgrade an existing database

1. Back up the database and apply [the dispatch upgrade](database/mysql/upgrades/2026-12-dispatch-safeguards.sql) on staging.
2. Reload SQL files `02`, `04`, `05` and `07` in that order against the configured schema. Deploy the matching PHP revision.
3. Review open carton labels and partly shipped orders before resuming dispatch. Confirm with QC how to replace labels for batches that cannot be released.

### Verification

- 627 MySQL integration and HTTP smoke checks passed on disposable databases. Separate checks passed for concurrent packing, QC release after new output, and the existing-database upgrade.
- Chromium checks passed for the owner sidebar, the mobile drawer, and dispatch permissions.
