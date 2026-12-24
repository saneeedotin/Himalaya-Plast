# Factory trial fixes and retest guide

> Historical release notes. For the current upgrade and automatic packing workflow, use [Factory operations and accounting rollout](FACTORY-OPERATIONS.md).

## Upgrade an existing installation

Fresh installations use the numbered MySQL files as usual. For an existing installation with files 01–30 and the previous hardening changes, back up the database (including routines and triggers) and the matching app. Rehearse on a staging copy first.

From the repository root in PowerShell 7, generate and review the SQL. Replace the example account and database with the intended setup account and staging database.

```powershell
python -B database/mysql/upgrades/floor_feedback.py > floor-feedback.sql
mysql --default-character-set=utf8mb4 -u hpos_setup -p hpos_staging
```

At the MySQL prompt, run `SOURCE floor-feedback.sql` and check for errors. This creates the carton materials table and updates stored routines and views. Deploy the matching PHP and assets with writes paused. Run `php hpos-php/tools/setup.php` with the configuration pointing at the upgraded database before reopening access. MySQL commits DDL individually. Restore the matching database and application backup if the upgrade fails.

## Enter the order once

Regenerate and apply the upgrade above even if an earlier version of this guide was used. It now includes the inventory calculation and the procedure for issuing several lots together.

- **Orders → Enter customer PO** sends the PO details and items for owner approval in one save. Use **New order** for an ordinary draft. For an existing quotation, submit the PO from that quotation to reuse its lines. When preparing the first quotation, review the enquiry description copied into the specification field. Descriptions longer than 500 characters need a shorter specification.
- Open **Items (Inventory)** under Dashboard or **Stock overview**. With 100 kg in stock and a recipe requiring 30 kg, approval shows 30 kg under **Approved POs** and 70 kg **Available**. Approval uses each product’s default bill of materials, including scrap allowance. Products without a recipe contribute no demand until it is set up. Reopening or cancelling the order frees its demand.
- Release moves those 30 kg to **Reserved**. Availability stays at 70 kg. With 10 kg consumed through production, 90 kg remain physically in stock and 20 kg remain reserved. Availability is still 70 kg. The planning board determines priority when orders compete for stock.
- On a released, scheduled job, check **Issue remaining materials**. HPOS suggests the oldest receipt lots first and unbatched stock last. Confirm the whole list after transfer, or use the individual forms for different lots or partial transfers. If a suggested transfer fails, the whole list rolls back. Moving stock to a machine leaves the physical total unchanged.
- Supplier purchase orders increase physical inventory only when goods are accepted. Recording production consumes raw materials, recording cartons consumes configured packaging and loading cartons reduces finished goods.

## Check the next production run

1. In **Items**, open the finished product and find **Packaging per carton**. Choose each packaging material and enter its quantity in stock units. Use zero to remove a material. Avoid charging the same material in the bill of materials. An empty setup leaves packaging stock unchanged.
2. Record a carton and verify the stock movement. For example, with 1 box and 0.025 rolls per carton, 1,080 cartons consume 1,080 boxes and 27 rolls. Use measured factory rates for real runs. A shortage should cancel the whole entry. Voiding a carton returns the original quantities to their lots. Changes apply to new cartons only. Reconcile older discrepancies against a physical count before making adjustments.
3. Check the next suggested printed serial and length. Length is capped by remaining output. Weigh each carton. HPOS generates its own serial even when the printed serial is blank.
4. For Grey or Gray products, check that the legacy colour choice with Black and Not OK now offers Grey. Review custom templates in **QC Setup** if the choices differ.
5. In **Packing**, verify the cartons going on the truck. Use **Ship later** to defer a verified carton or **Ship now** to include it again. The assigned owner confirms the physical count for this shipment, gives the split reason and records where retained goods are stored. Explicitly confirm any unchecked cartons left behind. Load the first note, verify the order stays open, then ship the balance on a new note.

For a repeatable volume check, point HPOS at a **disposable** database ending in `_test` or `_scratch` and run `php hpos-php/tools/scenario_test.php --carton-scale`. This writes test data and stops after the volume checks. Run the regular scenario separately for the full workflow.

## Other checks and outstanding reports

- Compare Home receivables, payables and monthly sales with Books. Low stock uses the physical minimum rule. The reported stock mismatch still needs an example with the item, screen, date and figures.
- Check both search suggestions and results for work orders, carton serials, QC sheets and reports, delivery notes, labels and payments using an account with the corresponding access. Carton and order history pages show up to 100 rows at a time. Open another tab while saving and check that only the redirected page shows the confirmation.
- Try repeating an identical open enquiry, reusing a PO number for the same customer, entering a future PO date and saving an invalid phone. The phone check accepts 7–15 digits with common formatting. Customer PO numbers are scoped to the customer.
- Buying advice uses at least seven days to average consumption within the 30-day window. Review short histories before selecting lines for draft orders. Verify a draft PO and a supplier bill with two lines. For example, 1,080 × 5 at 18% plus 0.5 × 100 at 0% totals 6,422. Both ordinary flows passed locally. Oversized amounts now give a readable error. If either crash recurs, capture the app version, timestamp, redacted lines, exact message and corresponding server log.
- Raw material receipt without a PO remains available to users with stock creation permission.

Surplus stock, remnant reuse, formal CAPA/NCR, samples, HR and additional production scheduling and assignment workflows remain separate from these fixes. Existing rework and reinspection flows can be tested independently.
