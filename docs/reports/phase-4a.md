# Phase 4a report: inventory, suppliers and purchasing

Status: tasks 4a.1 to 4a.12 complete, and this report is 4a.13. Deployed to https://eanda.shop on 2026-12-22 together with Phase 4b. Tasks 4a.1 to 4a.8 had already been deployed in stages before that.

## Exit criterion

The roadmap asks for the Phase 4 result "Stock and cash reconcile to ledgers after concurrency tests. Repair parts deduct stock." Cash belongs to Phase 4b. The stock half is met in code and tests. It is not yet confirmed by a person in a browser (see "Not verified").

- `inventory:reconcile` replays every ledger line with the same moving-average math the service uses and compares the result with the stock table. Tests call it after plain moves, after every flow in `Phase4aLedgerTest` and after each parallel run.
- `Phase4aLedgerTest` pushes stock through direct receipt, a purchase order delivered in two parts, repair parts used and returned, a transfer and an adjustment. It then checks that every stock row equals the sum of its ledger lines, that each line's balance matches, and that each line points at a document that exists.
- Parallel-process tests cover overselling, first-receipt races, transfer release, stock counts during sales, repair parts, order receiving and supplier payments.

## Completed features

| Area              | What works                                                                                                                                                                                                                                                                         |
| ----------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Ledger            | `InventoryService` is the only writer of stock and movements. It locks the stock row, keeps a moving average cost to four decimals and appends a ledger line that names its document. MySQL triggers reject changes and deletes on ledger lines.                                   |
| Negative stock    | Blocked unless the caller asks, holds `inventory.allow-negative`, and the branch setting allows it. All three are required.                                                                                                                                                        |
| Stock screens     | Overview per branch (consolidated for all-branch users), movement history, valuation. Cost and value show only to users with `products.view-cost`.                                                                                                                                 |
| Receiving         | Direct receipt with a required reason, numbered receipts that cannot be edited. Receipts update the supplier catalog's last cost.                                                                                                                                                  |
| Adjustments       | Damaged, internal use, supplier return and customer return post at once. Lost, found and correction wait for approval.                                                                                                                                                             |
| Transfers         | Request, approve, release, receive. A short receipt needs a note and a manager must resolve it. Release and receive each happen once, even when several people act at the same moment.                                                                                             |
| Physical counts   | Draft, counting, review, post. Posting writes only the differences.                                                                                                                                                                                                                |
| Suppliers         | Supplier records, a catalog of what each supplies with last cost and lead time, and a usual supplier on the product form.                                                                                                                                                          |
| Purchase orders   | Draft, edit, place, approve or send back, cancel, close short. The order stores a snapshot of the supplier at the moment of ordering.                                                                                                                                              |
| Order receiving   | Goods arrive in parts against an order. A line cannot exceed what is outstanding. Each delivery is a numbered receipt and ledger lines point at it. The order moves to partly received and then received.                                                                          |
| Supplier payments | Recorded against a placed order, never above the total, never edited or deleted. Payment status moves unpaid, part paid, paid.                                                                                                                                                     |
| Repair parts      | A technician uses a part on an open job. Stock leaves the branch in the same transaction. The part is priced from the catalog (override needs `prices.override`, a warranty claim is free) and joins the job's bill. A part can be returned with a reason, at the cost it left at. |
| Low-stock alerts  | `inventory:low-stock` runs every five minutes. One summary per branch goes to staff with `purchase-orders.create`, once per shortage, until the product is back above its reorder level. The stock screen has a "Needs reordering" filter that matches the alert.                  |
| Notifications     | Transfers, pending adjustments, submitted counts, purchase orders needing approval and low stock. Each can be switched off per user and branch.                                                                                                                                    |

## Decisions made while building (change any you disagree with)

1. **Purchase approval threshold defaults to 0.00.** Every order needs someone with `purchase-orders.approve` (Owner, Branch Manager) until you set a threshold under Settings, Purchasing. Orders at or under the threshold are placed straight away.
2. **Nobody approves their own order,** except an all-branch Owner, who may place an order above the threshold without a second person.
3. **Cancelling a placed order** needs `purchase-orders.approve`. It is refused once goods or payments are recorded.
4. **Repair parts count in the bill.** `RepairTotals` adds parts at their selling price to the charges, so the job balance changes when a part is used or returned.
5. **A returned part goes back at the cost it left at,** not at the current average.
6. **Low-stock alerts skip products with a reorder level of 0,** including when they are out of stock.
7. **Low-stock alerts go to staff with `purchase-orders.create`:** Owner, Branch Manager and Inventory Staff of that branch.

## Size of the change since Phase 3

124 files changed, about 13,900 lines added. 7 migrations, 23 new Vue files, 13 new test files, 59 new routes (175 in total, up from 116).

## Tests and checks

- Pest: 543 passed, 5,196 assertions, about 110 s (346 at the end of Phase 3).
- Larastan: no errors (the check found 8 in the 4a code while writing this report, and they are fixed). Pint: clean. `vue-tsc`: clean. Frontend lint and format: clean.
- New files: `PurchaseOrderTest` (16), `RepairPartsTest` (14), `LowStockTest` (7), `Phase4aLedgerTest` (3), `PurchasingRepairConcurrencyTest` (3), plus the earlier inventory, transfer, count, receiving, adjustment and supplier tests.
- The parallel-process helpers moved into `tests/Pest.php` so any concurrency file can run alone.
- One full-suite run showed a single failure that did not repeat in three later runs, and the failing test was not recorded. It looks like the flaky-test pattern described in `memory.md`. If it returns, capture the output to a file.

## Not verified

- No person has clicked through any Phase 4a screen in a browser. Tests and the type check are the only evidence so far. This covers the stock screens, receiving, adjustments, transfers, counts, suppliers, purchase orders, the parts panel on the job page and the notification links.
- The ledger triggers and the 4a migrations ran on production MySQL 8.4 without trouble. After the 2026-12-22 deploy `inventory:reconcile` passes there and the low-stock check is scheduled. Nobody has yet used the purchasing, repair-parts and low-stock screens with real data.
- The low-stock sweep has never run through the real scheduler. The test checks that it is registered. The server's `/etc/cron.d/eanda` already runs `schedule:run`, so it should start on deploy.
- Printed stock documents do not exist yet. Nothing in 4a prints.

## Known limits (planned work, not defects)

- **Purchase tax is not tracked.** Orders have `tax_total` fixed at 0.00 until tax rates arrive with the POS (Phase 4b).
- **Supplier payments use fixed method codes** (cash, bank transfer, GCash, Maya, check, other). They move to the configurable payment methods table in 4b. Payments are not tied to a cash drawer yet.
- **Repair billing is not finished.** Parts are on the bill, but taking payment and the release-on-payment rule are 4b.5.
- **The demo shop has no stock.** `DemoCatalogSeeder` says stock arrives with Phase 4a, but no seeder writes stock, suppliers or orders. A new deploy will show empty stock screens. See question 1.
- **A part that cannot be returned has no "lost" path.** The cancel message on a job with consumed parts says "return them to stock or record them as lost", but only "return" exists. A lost part can be returned and then written off through an adjustment. See question 2.
- **`quantity_reserved` on stock rows is unused.** Reservations are not part of this phase.
- **Excel and PDF packages are still not installed.** The earlier note about `composer require` crashing on PHP 8.5.0 with Composer 2.9.2 was not rechecked. Check it before Phase 5.

## Questions for the owner

1. Should I extend the demo seeder with stock, two suppliers and a few purchase orders in different states, so the production demo shop shows 4a with real-looking data?
2. Should a technician be able to mark a used part as lost or defective at the job, or is "return it, then write it off with an adjustment" acceptable? The cancel message needs to change either way.
3. Is the purchase approval default (every order needs approval) what you want, or should the threshold start at a real amount?

## Next

Deploy 4a to production after a browser walk-through on the local copy, or go straight to Phase 4b (POS, payments, cash drawer, expenses). Repair billing finishes with money in 4b. Backups already run nightly on the server, so real data can start to accumulate.
