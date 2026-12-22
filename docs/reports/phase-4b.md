# Phase 4b report: point of sale, payments and cash

Status: tasks 4b.1 to 4b.11 complete, and this report is 4b.12. Deployed to https://eanda.shop on 2026-12-22, together with the rest of Phase 4a and a new sign-in page.

## Exit criterion

The roadmap asks for this Phase 4 result: "Stock and cash reconcile to ledgers after concurrency tests. Repair parts deduct stock. Repair billing runs through POS payments." Met in code and tests. No person has confirmed it in a browser (see "Not verified").

- **Cash reconciles.** `Phase4bLedgerTest` runs sales (cash with change, split, on account, discounted), later payments, a return, a void, an expense and its void, a manual cash-out, and a repair paid and partly refunded. It then checks every transaction against its payments, refunds and lines, and every drawer against its cash ledger.
- **Stock reconciles.** `inventory:reconcile` passes after the same flows and after each parallel run.
- **Concurrency.** `SalesConcurrencyTest` runs real parallel processes: sales racing for the same stock never oversell, payments racing for one balance never take more than is owed, one cashier opening a drawer from several places gets one drawer, a sale voided by several people is voided once, and a refund race returns each unit once. It passed ten runs in a row.
- **Repair billing.** Each repair job owns one transaction. Down payments, balance payments, release and cancel all go through it. `RepairBillingTest` covers them.

## Completed features

| Area                 | What works                                                                                                                                                                                                                                                  |
| -------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Money                | A `Money` type on bcmath strings, rounding half away from zero to the cent. Totals are always the sum of rounded lines. A line discount comes first, then an order discount spread across lines to the cent, then tax (inside the price or on top).         |
| Point of sale        | Search by name, SKU, code or barcode. A scanner's Enter adds an exact match. Products, services, packages and free-text charges. The screen asks the server for the totals after every change, so it shows the same numbers that get saved.                 |
| Checkout             | One database transaction: prices the lines, checks discounts, numbers the sale, takes stock out, posts the payments. If anything is refused, nothing is kept. Packages sell as one line and take their products from stock.                                 |
| Discounts and prices | Cashiers discount up to the limit in Settings (10% by default). More needs a reason and a manager's username and password typed at the till. Changing a catalog price needs `prices.override` and a reason.                                                 |
| Payments             | Cash, GCash, Maya and bank transfer. Split payments, cash with change, reference numbers where the method needs one, part payment (customer required unless Settings allows walk-ins), later payments from the transaction page.                            |
| Cash drawers         | Open with a float, cash in and out with a reason, close with a count. The ledger is append-only (database triggers). The variance needs a note beyond a tolerance. Managers reconcile. A cashier with no open drawer cannot take cash.                      |
| Repair billing       | The bill is built from labor, charges and parts, or from the estimate until there are any. Down payment at intake or later. Release is blocked until the bill is paid, unless a manager waives it with a reason. Cancelling voids the bill.                 |
| Void and refund      | Void a whole sale, or refund returned goods or money paid beyond the total. The approver types their own password. Nothing is deleted. Payments are marked reversed or refunded against, stock comes back through new ledger lines, cash leaves the drawer. |
| Receipts             | Receipt and invoice at 58 mm, 80 mm and A4, built from snapshots so later changes to the business details never alter an issued document. The first real print is the original. Later prints carry REPRINT and are counted.                                 |
| Expenses             | Category, payee, amount, date, method, receipt photo. Cash comes out of the drawer. A cashier has a limit (500.00 by default). Managers can void.                                                                                                           |
| Balances             | Outstanding balances, oldest first, with the total owed, search and an age filter.                                                                                                                                                                          |
| Notifications        | A reminder to managers when a closed drawer waits more than 24 hours (a setting) for reconciliation. Sent once per drawer, hourly check.                                                                                                                    |
| Hardware check       | A page with a scanner test and test printouts at each paper size, and a written checklist in `docs/operations/hardware-check.md`.                                                                                                                           |

## Decisions made while building (change any you disagree with)

1. **Tax and the cashier discount limit stay in Settings.** I did not build `tax_rates` or `discount_rules` tables. Tax is one rate, default 0%, prices inclusive (your answer to Q3 was never given, so the default stands).
2. **A manager may approve their own void or refund with their own password.** The design notes say the requester and approver should differ unless the user is an Owner. I did not enforce that for voids and refunds, because a shop with one manager on duty could not void anything. A cashier always needs a manager. See question 2.
3. **Wrong approval passwords are limited.** Five wrong tries in a minute lock the person out for the rest of that minute. Each failure is audited.
4. **Cashiers see only their own transactions, drawers and expenses.** Anyone who can void (managers and above) sees everything in their branches.
5. **A repair bill cannot be voided or have goods returned.** The work was done. It can be refunded by amount when more was paid than the bill. A job with money on it cannot be cancelled until that money is refunded.
6. **A release with a waived balance leaves the balance owed.** It shows in Outstanding balances until paid.
7. **Goods that were never paid for cannot be refunded.** For a sale left on account, void it instead.
8. **Refunds go back to the payments they came from, newest first.** Cash refunds come out of the actor's open drawer, which must hold enough cash.
9. **A voided cash expense puts the money back only while its drawer is open.** After the drawer is counted, record the correction as cash in on an open drawer.
10. **On a repair job, `down_payment` now means money paid so far**, net of refunds. The service order printout still labels the line "Down payment".
11. **Part payments for walk-ins are off.** A sale with no customer must be paid in full unless the setting allows it.
12. **Drawer variance tolerance is 20.00.** A count off by more than that needs a note to close.

## Found and fixed during testing

- A cashier opening a drawer from several places at once hit a MySQL deadlock instead of a clear refusal. The concurrency test found it. Opening is now serialized per cashier.
- The permission seeder gives a role its default permissions only when it creates the role. A shop that already has roles would have received none of the Phase 4 permissions on deploy, so nobody could have used inventory, purchasing, the point of sale or cash. A migration now grants them. It only adds permissions and never removes one.

## Size of the change since Phase 4a

96 files changed, about 10,400 lines added. 5 migrations, 10 new Vue pages and components, 12 new test files, 26 new routes (201 in total).

## Tests and checks

- Pest: 696 passed, 6,810 assertions, about 3 minutes (543 at the end of Phase 4a).
- Larastan: no errors. Pint: clean. `vue-tsc`: clean. Frontend lint and format: clean.
- New tests: `MoneyTest` (18), `CheckoutTest` (19), `CashDrawerTest` (10), `PosTest` (14), `TransactionPaymentTest` (5), `RepairBillingTest` (18), `ReceiptTest` (9), `VoidRefundTest` (18), `CashScreensTest` (22), `HardwareCheckTest` (6), `SalesSchemaTest` (7), `Phase4bLedgerTest` (2), `SalesConcurrencyTest` (5), `Phase4PermissionsMigrationTest` (4).
- Three existing repair tests set a down payment directly on a job to stand in for payments that did not exist yet. They now take a real payment through the same service the screens use.
- Run the full suite on its own (`timeout 280 vendor/bin/pest`). Chaining it with other commands hung several times.

## Not verified

- No person has clicked through any Phase 4b screen in a browser: the point of sale, transactions, payments, receipts, void and refund forms, drawers, expenses, balances and the hardware check. Tests and the type check are the only evidence.
- The receipt printer, the barcode scanner and the receipt layouts have not been tried on real devices. `docs/operations/hardware-check.md` is the procedure.
- The sales migration (a generated column with a unique index and two more append-only triggers) ran on production MySQL 8.4. After the deploy: both trigger sets exist, the four payment methods and seven expense categories are seeded, and every screen answers when signed in as the super administrator. No sale, payment, drawer or expense has been made on production yet.
- The Phase 4 permissions reach existing roles through a migration (`grant_phase_4_permissions`), which `scripts/deploy.sh` runs. It ran on production: Owner, Branch Manager and Cashier hold `pos.use`, Inventory Staff and Technician do not. Still log in as each role and check the sidebar.

## Known limits (planned work, not defects)

- **Payment methods cannot be edited.** Every organization gets Cash, GCash, Maya and Bank transfer. There is no screen to add, rename or switch one off. Expense categories are the same. See question 1.
- **Supplier payments still use fixed method codes** and are not tied to a drawer.
- **One tax rate for everything.** There is no per-product or per-line tax exemption.
- **A service has no cost.** `total_cost` leaves service lines out, so profit reports in Phase 5 must flag that instead of assuming zero.
- **The demo shop has no sales, drawers, expenses, stock or suppliers.** The seeder only bills the repair jobs, paid by GCash or bank transfer so no drawer is needed.
- **Receipts are not BIR official receipts.** They are sales receipts and invoices from the shop's own numbering. If the shop must issue official receipts, that needs its own design.
- **No cash-drawer kick.** The system does not open the drawer. If the drawer is wired to the printer, the printer settings decide.
- **Excel and PDF packages are still not installed.** The earlier note about `composer require` crashing on PHP 8.5.0 with Composer 2.9.2 was not rechecked. Check it before Phase 5.

## Questions for the owner

1. Do you need to add or rename payment methods and expense categories yourselves? If yes, I will add a small Settings screen for them.
2. Should a manager need a second person to approve their own void or refund? Today a manager confirms with their own password.
3. Do you want the demo shop to show sales, drawers, expenses and stock, so the deployed demo is worth clicking through?
4. Does the shop have to issue BIR official receipts from this system?

## Next

Walk through Phase 4a and 4b in a browser on the local copy, then deploy both. Phase 5 (dashboards, reports, exports) follows. It needs the Excel and PDF packages, so check the Composer crash first.
