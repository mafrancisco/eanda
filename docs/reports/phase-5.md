# Phase 5 report: dashboards, reports and exports

Status: tasks 5.1 to 5.11 complete, and this report is 5.12. Deployed to https://eanda.shop on 2026-12-22 (commit `18413dc`), followed by a clean start of the production data.

## Exit criterion

The roadmap asks for this Phase 5 result: "Dashboard numbers match report totals on seeded data." Met in tests.

- `DemoSeederTest` seeds the full demo shop (three months, about 1,500 sales), then opens the owner's dashboard and the report behind each card. Sales this month, outstanding balances, inventory value, low-stock items, pending repairs and repairs released all equal their report's total.
- `ReportsTest` checks the same on small, hand-counted data, where the expected figures are written into the test (for example 1,300.00 in sales, 950.00 collected, 350.00 owed).
- Every figure comes from one class, `App\Reports\Metrics`. The dashboard cards and the reports call the same code, so they cannot drift apart.

## Completed features

| Area              | What works                                                                                                                                                                                                                                                                                                                                                                                                      |
| ----------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Filters           | Dates, branch, transaction type, payment method, staff member and repair status, validated on the server. A range is at most 1,100 days. A user can only pick branches they may access. Days are the shop's own calendar days (Asia/Manila for the demo), not UTC days.                                                                                                                                         |
| Central dashboard | Ten cards: sales today, this month and this year; repair bills completed; pending repairs; repairs released; active customers; inventory value; low-stock items; outstanding balances. Each card opens its report. Charts: daily sales and collections, monthly sales against last year.                                                                                                                        |
| Breakdowns        | Sales by type, repair status of jobs received, top-selling parts, top services by revenue, inventory value per branch. The charts are plain SVG drawn by the app, with no chart library.                                                                                                                                                                                                                        |
| Branch overview   | One row per branch with sales, collections, repairs, stock value and alerts. A row opens that branch's dashboard (`/dashboard/branches/{branch}`).                                                                                                                                                                                                                                                              |
| Role dashboards   | Managers get their branch dashboard plus a queue of things waiting for them: adjustments, transfers and purchase orders to approve, drawers to reconcile or still open, repairs ready for pickup or overdue. Cashiers see their drawer and today's sales, technicians their jobs, inventory staff their stock alerts and incoming transfers.                                                                    |
| Reports (25)      | Financial (10): daily, weekly, monthly and annual sales, sales by branch and by cashier, profit summary, payment methods, outstanding balances, expenses. Repairs (7): received, completed, pending, cancelled, technician performance, completion time, warranty claims. Inventory (8): current stock, valuation, low stock, out of stock, stock movements, transfers, purchase history, fast and slow movers. |
| Print, Excel, PDF | Every report prints from the browser and exports to Excel (OpenSpout, streamed row by row) and PDF (dompdf, A4 landscape). Excel up to 5,000 rows and PDF up to 500 rows are built on the spot. Larger files are built on the queue and announced by a notification with a download link. Files are deleted after 7 days (`reports:prune-exports`, daily at 02:30).                                             |
| Notifications     | New type "A repair warranty is about to expire". `warranty:remind` runs hourly and tells everyone in the branch once per warranty, 7 days before it ends (a setting; 0 turns it off). Extending a warranty earns a new reminder. All 13 types can be muted per branch in the preferences.                                                                                                                       |
| Demo data         | The demo shop now has three months of trading, all through the real services: opening stock, weekly purchase orders with approval, receiving (some short and closed), supplier payments, transfers between branches, daily drawers with the odd variance, counter sales, part payments settled later, voids, refunds and expenses.                                                                              |

## Decisions made while building (change any you disagree with)

1. **Sales means completed transactions, dated when they completed.** A repair bill counts on the day the device is released. Net collections are payments less refunds, each on its own date. Revenue is not cash, and the profit summary shows both.
2. **Services have no cost.** Profit counts their revenue but does not pretend they cost nothing. The profit summary says how many lines had no cost and what they sold for.
3. **Inventory value is units on hand times average cost.** It is hidden from anyone without `products.view-cost`, together with the valuation report.
4. **Low stock includes products that have run out** (owner's answer), as the low-stock alert already did. The dashboard card and the report use the same rule. Out of stock also has its own report.
5. **The dashboard follows the branch switcher.** An owner working in Manila Main sees Manila Main. Choose "All branches" in the switcher, or clear the branch filter, for the whole business.
6. **Technicians see only their own jobs** in the repair reports, unless they have `repairs.view-all`.
7. **"Staff" filters by cashier for sales and by technician for repairs.**
8. **Reports are code, not database rows.** Adding a report means adding a class to `ReportRegistry`. There is no report builder.
9. **Warranty reminders go to everyone in the branch, not the customer** (owner's answer). The customer hook (`CustomerNotifier`) gets a `warranty_expiring` event, which does nothing until an SMS or email gateway is chosen.
10. **New permissions** (`dashboard.central`, `dashboard.branch`, `reports.financial`, `reports.repairs`, `reports.inventory`, `reports.export`, `reports.profit`) reach existing roles through a migration, as in Phase 4. Branch Manager gets the branch dashboard and every report. Technician gets repair reports. Inventory Staff get inventory reports and export. Cashier gets none.

## Found and fixed during testing

- The current-stock and low-stock reports crashed with a MySQL range error whenever stock was above the reorder level, because MySQL subtracts unsigned columns as unsigned numbers. The columns are now cast to signed, and "Short by" never goes below zero.
- The print and PDF template had a Blade syntax error in the totals row, so every print view and PDF failed. A test now renders the page and the print view of all 25 reports.
- The low-stock card counted products at zero stock but the low-stock report left them out. The seeded-data check found it. Both now use one rule (decision 4).
- Downloading a queued export read the whole file into memory to guess its type, which would hurt with large files. It now streams from disk with a known type.
- The purchase history report used `lines` as a column name, which MySQL reserves.

## Size of the change since Phase 4b

73 files changed, about 7,100 lines added. 2 migrations, 2 new Composer packages (`openspout/openspout`, `barryvdh/laravel-dompdf`), 2 new pages and 6 new components in Vue, 3 new test files, 6 new routes (208 in total).

## Tests and checks

- Pest: 736 passed, 7,639 assertions, about 3.5 minutes (716 before Phase 5).
- Larastan level 7: no errors. Pint: clean. `vue-tsc`: clean. Frontend lint and format: clean. Production build: clean.
- New tests:
    - `ReportsTest` (16): dashboard equals reports; branch narrowing; six kinds of bad filter; no report shows another branch or organization (all 25 reports, for a manager and for another shop's owner); the role matrix; technician scope; the uncosted-lines note; Manila calendar days; Excel and PDF content; the queued export, its notification, download and expiry; every report page and print view.
    - `WarrantyReminderTest` (3), `Phase5PermissionsMigrationTest` (1).
    - `DemoSeederTest` now also checks the three months of operations and the exit criterion.
- The seeder test was also run at three awkward clock times (Monday before opening, Thursday afternoon, Sunday) to make sure it does not depend on when it runs.
- `phpunit.xml` now gives the test run 512 MB. The full suite outgrew PHP's 128 MB default.

## Not verified

- I looked at the owner's dashboard, the reports list, Daily sales, Low stock and a PDF in headless Chrome against a seeded copy (`eranon_preview` database). They render with real figures, and Daily sales matches the dashboard card. Nobody has clicked through the other roles' dashboards, phone-sized screens or dark mode.
- An Excel file has not been opened in Excel or Google Sheets. The test reads it back with OpenSpout.
- Large exports on production depend on the queue worker (`eanda-queue`). Check after the deploy that a queued export arrives. dompdf writes its font cache to `storage/fonts`, which must be writable by `www-data`.
- Printing a report from the browser has not been tried on paper.

## Known limits (planned work, not defects)

- **A PDF stops at 5,000 rows.** Larger reports must go to Excel. Printing in the browser shows the first 5,000 rows, with the totals over all rows.
- **A report range is at most 1,100 days** (about three years).
- **Active customers** are customers with a transaction in the last 90 days (a setting), counted to the end of the chosen range.
- **No saved or scheduled reports**, and reports are not emailed.
- The 36 package advisories were fixed before the deploy by patch updates (Symfony 8.2.2, Guzzle 8.8.1, league/commonmark 2.11.1). `composer audit` is clean.
- **Composer still crashes on this Mac** unless run as `php -d memory_limit=-1 -d disable_functions=curl_multi_init,curl_multi_exec /usr/local/bin/composer`. That is how the two packages were installed.

## Owner's answers

1. Low stock includes products that have run out: yes.
2. Warranty reminders go to the whole branch. Inventory staff do not have `repairs.view`, so for them the reminder's link to the job page is refused.
3. Production gets no demo trading. Instead, all demo data is removed from production except the product inventory and the super administrator account.
4. Package advisories: update them now (done).

## Production clean start

After the deploy, at the owner's request, production was cleared of demo data. Kept: the business details, the three branches and their settings, roles, payment methods, expense categories, 34 products with their categories, the stock on hand with its two receipts, the open stock count, and the `superadmin` account. Removed: every other user, customers, devices, repair jobs and their history, the service and device catalogs, the one unedited demo product, notifications, sessions, the audit log and login history. Repair and customer numbering start again from 0001.

The audit log, login history and repair history are protected by triggers that refuse deletes. The triggers were removed for the cleanup and put back from their saved definitions. All 10 are present and refuse changes again. The audit chain verifies and stock matches the ledger. A database dump from just before the cleanup is kept on the server.

## Next

Phase 6 (quality assurance).
