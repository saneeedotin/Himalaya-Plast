# HPOS layout issue log

26 December 2026 · Tested on a local HPOS installation with synthetic records.

| ID | Where to reproduce | Finding | Resolution |
| --- | --- | --- | --- |
| L01 | Customer details, 1440 px | A long email crossed into the phone number. The name also appeared twice. | Gave the email and billing address more room. On smaller cards the email gets its own row. The ledger now contributes only Invoiced and Outstanding. |
| L02 | Supplier details, 1151–1440 px | The email extended into the next column. | Used a wider email column and fewer columns in narrower cards. |
| L03 | Order, dispatch and invoice details | Long identifiers extended past the edge of 120 px fields. | Widened the shared detail grid tracks and allowed unbroken values and badges to wrap. All 26 templates using the grid inherit the fix. |
| L04 | My profile and record headings | Long emails and single-word names could exceed the available space on wide screens. | Allowed wrapping inside profile text and page titles. |
| L05 | Planning board above 900 px | Machine names ran into the first day of the schedule. | Put names below machine codes and allowed both to wrap inside the existing column. |
| L06 | Opening balances and journal vouchers, 1151 px | The six-column row was wider than the space remaining beside the sidebar. | Kept the compact journal layout through 1280 px, with full-width account and party selectors. |
| L07 | Top bar, 901 px | The search box squeezed the Administrator label into an ellipsis. | Reduced search width and aligned the header with the page gutters at 901–1024 px. |
| L08 | Home, expanded Quick actions, Firefox at 1151–1281 px | Shortcut text overflowed next to the icon. | Increased the minimum card width and allowed labels to wrap. |
| L09 | Home and Books | A balance of 1,23,45,678.00 split over lines on phones and spilled out on desktop. | Sized figures using each tile's available width and retained wrapping for exceptional values. |
| L10 | Login, errors and signed-in pages | Browser tabs had a placeholder icon. | Packaged the [company favicon](https://www.himalayaplast.com/uploads/setting/2-favicon.png) locally as a 48 px PNG, multi-size ICO and 180 px touch icon. |

## Verification

All ten fixes passed the release checks. Chromium, Firefox and WebKit each passed 131 routes at 15 viewport widths, for 5,895 route and width combinations. The separate mobile suite passed 53 pages at six sizes plus touch interactions in Chromium and WebKit.

Widths tested in CSS pixels were 320, 360, 390, 768, 900, 901, 1024, 1100, 1101, 1150, 1151, 1280, 1281, 1440 and 1680.

The browser check visits linked pages as an administrator, opens record groups, and checks page and component overflow. It exercises long emails and large balances in the browser without writing them to the database. It also decodes the three icons on login and home. Wide tables that deliberately scroll inside their own panels and ellipses on compact labels are allowed.

During resizing, the first measurement of Buying advice, Production cartons and Work orders sometimes preceded the table conversion into mobile cards. A separate check after the resize completed showed no remaining overflow. The test now loads each page at phone width before expanding it.

Run a local HPOS test server with a disposable database seeded by `scenario_test.php` and `books_test.php`. Set `HPOS_TEST_LOGIN` and `HPOS_TEST_PORT` as for the mobile smoke test. With Playwright and the browser engines installed, run from the repository root.

```sh
node hpos-php/tools/layout_smoke.cjs chromium
node hpos-php/tools/layout_smoke.cjs firefox
node hpos-php/tools/layout_smoke.cjs webkit
node hpos-php/tools/mobile_smoke.cjs chromium
node hpos-php/tools/mobile_smoke.cjs webkit
```

Set `LAYOUT_REPORT` to an output JSON file to record affected selectors and widths per route. The crawl samples one record per route pattern. Other permissions, unusual record contents, print output and transient dialog states need separate checks.
