# Factory operations and accounting rollout

## Install or upgrade

A fresh install uses the numbered files via `hpos-php/tools/install.php`. For an existing installation, the upgrade below assumes the previous release with files 01–30, hardening and floor feedback already installed. Do not run an installer or the test suite against a working factory database.

1. Back up the database including routines, views, triggers and data, and save the matching application and configuration. Restore to an isolated staging server first. Check the last closed period, open orders, holds, carton balances, stock and invoice balances before and after.
2. From the repository root in PowerShell 7.4 or later, generate the SQL and review the selected target database. Generation uses the current numbered SQL definitions. The resulting file leaves the choice of database to the operator.

   ```powershell
   python -B database/mysql/upgrades/operations.py > operations-upgrade.sql
   mysql --default-character-set=utf8mb4 -u hpos_setup -p hpos_staging
   ```

   ```sql
   SELECT DATABASE();
   SOURCE operations-upgrade.sql
   ```

3. Check the entire output for errors. Install the matching PHP, scripts and styles with writes paused. Point the application configuration at the upgraded database and run `php hpos-php/tools/setup.php`. Rehearse the checks below before scheduling the live upgrade. Keep writes paused throughout that upgrade. MySQL commits DDL individually. If a step fails, restore the matched application and database backup before reopening.
4. No historical invoice, payment, QC reading, stock count or test flag is inferred by the upgrade. Avoid making a second invoice for a shipment that was already billed in another system.

## Configure once

| Area | Check before use |
| --- | --- |
| Company | Set registered name, address, GSTIN, matching state code, default GST rate and payment terms. Check the rate and product details with Accounts. Automatic shipment lines use the configured default tax rate. |
| Customers | Verify GSTIN, address and place of supply, especially for unregistered and interstate customers. Choose Advance, 30, 45, 80 days or the company default. Approval captures credit days. Existing orders without a snapshot use current defaults. Credit limits give warnings. |
| Products | Set colour, recipe and the full carton length and expected weight on each finished item. The default maximum is 900 m. Set 800 m where applicable. Record actual weight for short cartons. |
| Stock | Receive boxes and other packaging in stock units. Map quantities under **Packaging per carton**. Omit these same quantities from the recipe to avoid duplicate consumption. An unmapped material has no automatic movement. |
| Factory | Set machine hourly costs and holidays, check Sunday closures and assign the workflow owner. Grant QC permissions to the Manager who handles hold releases. |

## Acceptance checks on staging

- Enter an enquiry and review its prefilled quotation. Check the customer's PO and price, approve, schedule and release. Test duplicate POs, zero rates, an overlapping machine booking and a closed date. Confirm the machine has only one displayed status.
- Check the suggested purchase against demand, days of cover, on-hand stock, pack rounding and cost. Choose purchases explicitly. Receive against a PO and post its supplier bill. A correction or repeated submission must preserve the receipt link and leave stock unchanged.
- Add a carton on a phone. Check the next serial, length, weight and box movement. Void one and verify the reversal. Reconcile loose output before closing, recording retained material and its location. It can return to its original run for boxing.
- Confirm Grey follows the product into QC. Try a hold without readings. Release a valid hold with supervisor authority, a reason, corrective action and preventive action. Approved complete cartons should appear ready in Packing. Review exceptions and any split, then scan the shipment.
- Before dispatch check transport and freight. After the last scan check the delivery note, GST split, invoice, due date, receivables, collections and ledger. Check that transport is locked. Add proof of delivery and any official e-way bill number or IRN separately. HPOS does not obtain portal references or file returns.
- A missing company GSTIN leaves the dispatch in **Collections → Missing invoice**. Check external records first, configure the company and issue the missing invoice from the shipment. Review legacy order invoices, external entries or ambiguous split prices before retrying.
- Record an advance and compare the liability with the remaining balance after billing. Check a receipt with one eligible invoice and a payment with several possible invoices. Choose the invoice manually when the match is ambiguous.
- Compare booked order value separately from posted sales. Compare posted shipment balances in Collections with the corresponding invoices. External BookKeeper follow-up balances are shown separately. Investigate negative balances and reconcile historical advances before adjustments. Only the assigned owner with order deletion permission can archive eligible training orders with a reason. Orders with linked operational or financial activity require reconciliation.
- Download production, QC and dispatch CSVs. Compare one split delivery and its GST and ageing totals against the underlying documents.

## Repeatable tests

Use an isolated disposable MySQL database ending in `_test` or `_scratch`. Set `HPOS_CONFIG` to its test configuration, `HPOS_TEST_LOGIN` to a two-line test login file and `HPOS_PUSH_DRY_RUN=1`. The tests write data. Use a fresh fixture for each independent run.

- Run `pwsh -NoProfile -File hpos-php/tools/run_all_tests.ps1` for database scenarios and HTTP tests.
- Run `php hpos-php/tools/scenario_test.php --carton-scale` for 1,929 cartons.
- For Playwright, start a loopback PHP development server with the same test configuration, set `HPOS_TEST_PORT` to its port and install the Playwright browsers. Run `node hpos-php/tools/mobile_smoke.cjs chromium` and repeat with `webkit`.
- For mobile supplier billing, seed an unbilled receipt with `pwsh -NoProfile -File hpos-php/tools/smoke_phase4.ps1` before starting the browser server. Run `node hpos-php/tools/billing_smoke.cjs` to test rejected quantities, correction, posting and payment. For the customer side, use an open shipment from the GST scenario and run `node hpos-php/tools/billing_smoke.cjs --customer` to compare the invoice, print, GST register and collections, then settle it.
- Seed with `php hpos-php/tools/scenario_test.php --gst` before `node hpos-php/tools/order_smoke.cjs`. For mobile carton entry seed with `php hpos-php/tools/scenario_test.php --carton-browser` and pass the printed job and order IDs to `node hpos-php/tools/carton_smoke.cjs JOB_ID ORDER_ID`.
