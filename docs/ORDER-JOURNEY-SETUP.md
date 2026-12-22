# HPOS customer PO intake and production release

The operating sequence for an uploaded PO is **Review → Submit → Owner decision → Production plan → Material check → Release**. Production and later stages use existing records. An upload has no effect on stock or financial entries. With the [factory trial upgrade](FLOOR-FEEDBACK.md), owner approval deducts recipe demand from available stock. Release replaces that demand with reservations.

## Database rollout

Use a staging copy and back up the app and database together. A fresh install automatically loads 30 numbered SQL files. Pause writes during upgrades. Each file has a `USE hpos` statement. Set it to the intended schema before running it. From 25, go directly to step 4. From 26, start with step 5. From 28, start with step 6. From the latest 29 release, start with step 8.

1. From 21, load [22_order_journey.sql](../database/mysql/22_order_journey.sql) and refresh [17_deadline_advice.sql](../database/mysql/17_deadline_advice.sql). From 21 or 22, also load [23_sales_pipeline.sql](../database/mysql/23_sales_pipeline.sql).
2. From all three versions, load [24_record_actions.sql](../database/mysql/24_record_actions.sql), then [25_production_schedule.sql](../database/mysql/25_production_schedule.sql).
3. Refresh the existing routines in order with [04_masters_orders_production.sql](../database/mysql/04_masters_orders_production.sql), [05_buying_quality_dispatch.sql](../database/mysql/05_buying_quality_dispatch.sql), [07_read_procedures.sql](../database/mysql/07_read_procedures.sql), [21_meeting_workflows.sql](../database/mysql/21_meeting_workflows.sql) and [22_order_journey.sql](../database/mysql/22_order_journey.sql). File 21 installs partial receiving and supersedes the receipt and status procedures in file 05.

4. Load [26_production_runs.sql](../database/mysql/26_production_runs.sql), then refresh [04](../database/mysql/04_masters_orders_production.sql), [07](../database/mysql/07_read_procedures.sql), [14](../database/mysql/14_planning.sql) and [18](../database/mysql/18_machine_stock.sql). Reconcile any jobs already running against scheduled lines before switching on the new controls. Historical consumption cannot identify its original lots. Verify the remaining quantities physically.
5. Load [27_quality_control.sql](../database/mysql/27_quality_control.sql) and [28_factory_sheets.sql](../database/mysql/28_factory_sheets.sql). Refresh 19, 04, 05, 07 and 21 in that order. Check that the database clock uses factory time. Confirm active QC fields and product limits before release.
6. Reconcile any partially packed legacy delivery notes before upgrading. Load [29_packing.sql](../database/mysql/29_packing.sql), then refresh 04, 05, 07, 21 and 26 in order. Historical labels remain readable. HPOS cannot infer their original production serials or weights.

7. Refresh [11_books_screens.sql](../database/mysql/11_books_screens.sql) for credit and debit note posting checks. If upgrading an earlier build already on 29, refresh 07, 21 and 11 in that order for export and posting fixes.
8. Apply [30_collections.sql](../database/mysql/30_collections.sql) before publishing PHP. Confirm the designated owner has Accounts read and update rights. Keep original documents and backups private.

## Stage 10 · BookKeeper follow-up

Open Payment follow-up → BookKeeper follow-up. Upload a PDF or image for one invoice or receipt. Review suggested matches against the customer, invoice number, financial year and order. Select the existing invoice for payments. Enter the cumulative amount received, including prior receipts. A blank value means unknown. Confirm zero only with evidence. Allocate combined receipts manually across individual invoices and include the shared reference.

Use Update to correct a balance or record a reversal. A void retains history and releases an incorrect link. Overdue reminders appear on Home. No ledger entries or external messages are created. Direct sync requires a verified vendor interface.

Deploy the matching PHP, JS and CSS together. Existing confirmed orders keep their reservations and work orders. Earlier drafts must go through approval. Previously recorded work and dispatch events appear in history. Unknown decisions remain unknown. To roll back before reopening writes, restore the backup and prior PHP together.

## Stage 6 · Production

1. Stores opens **Machine stock → Issue against a released job**. Verify the actual machine, lot and quantity. Confirm all proposed lots together or select them individually. Each ingredient can use several lots. Issue or return only the amount physically transferred. Stock remains on hand until consumption. General machine issues and jobs without a saved line schedule use the earlier stock process.
2. From **Shop floor → Production & cartons**, check the die, material and first five setup steps. A supervisor starts the job. Complete the trial, first quality check and startup before recording good output. Use the shop floor to report downtime.
3. Enter incremental metres each hour. HPOS applies the released recipe including its scrap allowance and consumes issued lots in first-issued order. Log actual scrap separately in kg. The job accepts up to its planned metres. A supervisor can complete it when the target is reached.
4. Record each provisional carton with actual length and weight. Enter the printed serial when present. HPOS assigns a separate PC serial. A supervisor can void an error with a reason and record a replacement. Search **Production cartons** by either serial, batch, product or order. Check unboxed metres before packing. Dispatch still uses its own labels and QC checks.

## Select the owner

With exactly one active Admin, the migration initially assigns that user. Verify the identity before allowing approvals. With several admins no owner is chosen automatically. To assign Inzemam, a database administrator can use his actual HPOS user ID in the transaction below. Check that the account has SalesOrders read and update permissions. Other users with the Admin role do not automatically gain approval rights.

```sql
SELECT u.id, u.name, u.email FROM users u WHERE u.is_active = 1;
START TRANSACTION;
SET @owner_id = 'replace-with-verified-user-id';
INSERT INTO workflow_owner (singleton,user_id)
SELECT 1,id FROM users WHERE id=@owner_id AND is_active=1
ON DUPLICATE KEY UPDATE user_id=@owner_id;
SELECT u.name,u.email FROM workflow_owner w JOIN users u ON w.user_id=u.id;
-- COMMIT after verifying the result, or ROLLBACK if incorrect.
```

## Local PDF and image reader

Use PHP with fileinfo, mbstring and proc_open. Install the optional reader into a private Python environment outside the public web directory. Tested with Python 3.12 on Windows. From hpos-php run the following using that environment’s Python.

```sh
python -m pip install -r tools/po-requirements.txt
python -B tools/po_reader_test.py
```

Set `po_python` in the private PHP config to the absolute path of that environment's Python executable. For a targeted dependency directory, set `po_python_path` to it. Restrict access to the runtime and database backups, which include the original documents. Keep the PDF and OCR libraries updated. For production, isolate document processing in a restricted worker with resource limits and agree retention rules for unsubmitted files.

The pilot accepts one PDF, JPEG, PNG or WebP up to 2 MiB per upload. The reader handles up to eight PDF pages and runs synchronously with a 22-second timeout. If the reader is unavailable, times out or cannot read the format, staff can open the original and fill in the form. PDF text and OCR remain local. The layout rules suggest fields from English purchase orders with metre-based lines. Check dates, amounts and handwritten changes against the original. The reader currently matches exact product codes and a unique matching customer GSTIN. Unmatched products need manual selection.

## Acceptance checks

- From **01 Customer enquiry**, enter the contact, requirement and requested delivery. Prepare a quote in metres. Print it, share it outside HPOS and mark it sent. Save a revision and verify the original is still available from the enquiry.
- From **02 Quotation**, open the latest sent version. Upload a PO or enter the number and date manually. Automatic comparison checks the extracted GSTIN, delivery date, product codes, quantities and rates when available. Review specifications, terms and the original document yourself. A mismatch warning permits manual verification for OCR errors. Resolve genuine differences with a revised quotation before submitting.
- Submit once. The new order must link back to the enquiry and agreed quote. It must stay pending until the designated owner approves it. Older, expired or unsent quotations cannot create orders. The direct upload path remains available for customers who bypass quoting.

- Upload a customer PO, verify items and dates, submit and repeat the upload. The duplicate opens the existing order. Check the order appears in the owner's dashboard queue and search by PO reference.
- On a draft or sent quotation, choose **Attach customer PO**. Compare the extracted details with the existing lines, then submit. Return for correction, edit and resubmit. Reopening the older decision must fail.
- Approve an order with insufficient material. In **04 Production planning**, check the proposed machine, dates, die and priority. Save the plan and verify there are no reservations or work orders until release. Try an overlapping machine slot on another order and check it is refused.
- Create a shortage purchase draft, review supplier, price and quantity, then submit. Receive part of the delivery with a photo. Check that accepted stock increases and rejected quantities stay due. Receive the balance and release once. Check the order history, reservations, work orders and queued jobs.
- Run `php tools/scenario_test.php` on a disposable database ending in `_test` or `_scratch` using a test-only configuration with fixture access. Keep HTTP tests on their own disposable schema. Set HPOS_CONFIG explicitly and supply the two-line test credentials file via HPOS_TEST_LOGIN for the order workflow suites.

## Daily QC and batch decisions

1. In **07 Quality control**, select a job with output. Check the first R-number, length per serial and supervisor. The order’s first production date sets DTD. Each day opens a separate sheet for the job. Earlier sheets retain their dates.
2. Add readings, optionally linking the matching production carton. Change the supervisor for a shift change. HPOS records the signed-in user separately. Voiding a reading preserves the serial and removes its length from the sheet total. Sheet totals do not change stock.
3. Inspect a batch from a reading or enter fresh measurements. Review fields without numeric limits manually. A failing reading can hold an approved batch. Closing the sheet or voiding a reading does not release a hold. Approval covers the recorded quantity and further output requires another check.
4. Record a reason for a hold, rejection, rework or scrap. Rework starts and finishes on the shop floor. Record the corrected length and action, then reinspect. Corrected metres do not increase production. Confirming scrap writes off a whole unpacked batch.

## Finished goods and packing

1. Record each carton on its production run and approve the batch in QC. In **08 Finished goods and packing**, select **Pack cartons** and review the order. Orders with work orders require serial verification. The legacy quantity form remains available only for orders without work orders.
2. Scan the PC code or a unique printed serial and enter the physical length and weight. Measurements must match production to three decimal places. Use **Set aside** for surplus cartons. Reopen an incorrect check with a reason before correcting the source record.
3. Compare the verified quantities with each ordered product. Enter the physical count going on the vehicle. Record where loose production and surplus cartons remain. Only the assigned workflow owner can approve a short shipment, with a reason.
4. Confirmation creates a draft delivery note and a barcode for each verified carton. Loading deducts stock. After an approved partial delivery is fully loaded, the remaining quantities stay available for the next pack. Search Production cartons by either serial or dispatch barcode.

## Scope of this release

The sidebar follows the ten stages. Row actions depend on role and record status. The owner can return a pending or approved PO to draft with a reason. It needs approval again after edits. Sent quotations retain their versions. Existing manual order proformas remain accessible from Quotations.

Schedules use calendar days and a factory-wide production estimate with a fallback of 1,000 metres per day. Verify machine suitability, tooling and shift capacity before saving. An active job with no expected finish blocks its machine. Availability accounts for existing reservations and earlier demand, with planned orders first, then urgency and delivery date. Open purchases can reduce what needs buying. Only stock on hand can cover release. Supplier drafts require review and submission.

Release rechecks the recipe, machine, die and materials. A saved line schedule creates a work order and queued job per line on release. For legacy plans with only a text note, save line assignments first to enable automatic job creation. BookKeeper collection sync remains separate work.
