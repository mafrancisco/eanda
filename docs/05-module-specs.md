# F. Detailed Module Specifications

Each module lists purpose, data, workflow, business rules (BR), and screens. Table definitions are in `02-erd-and-schema.md`, permissions in `03-roles-permissions.md`.

---

## M1. Organization and Settings

**Purpose:** a single source for business identity and configuration.

- Profile: name, legal name, logo, address, contact, email, website, registration info, currency, timezone, operating hours, default warranty days.
- Receipt and invoice: header, footer, paper size (58 mm, 80 mm, A4), toggles (show logo, TIN, warranty text, signature line).
- Tax and discount: tax rates (inclusive or exclusive), discount rules with approval limits.
- Payment methods, repair statuses (labels and colors), numbering formats, categories, preferences.
- BR: values are read through a cached `Settings` service (cache cleared on save). Documents use **snapshots** taken at creation, so changes only affect new documents. Logo uploads are validated (PNG/JPG/WebP, max 2 MB), re-encoded, stored on the public disk.
- Screens: Settings tabs (see navigation).

## M2. Branch Management

- CRUD: code (unique, immutable once transactions exist), name, address, contacts, manager (must be an active user with Branch Manager role and access to the branch), operating hours, active flag.
- Deactivation: blocked while the branch has open repairs, open drawers, in-transit transfers or open POs. Deactivated branches keep history and disappear from branch pickers.
- Branch settings override organization defaults (receipt footer, negative stock policy).
- Branch dashboard (links from central dashboard).
- BR: no hard delete once any record references the branch.

## M3. Users, Roles, Audit

- User form: name, username, email, phone, role, branches (with primary), active flag, forced password change on first login.
- Admin actions: activate, deactivate (ends sessions), reset password (temporary password shown once, `must_change_password` set), assign branches.
- Login: username + password, throttled (5 failures per minute per username+IP, then lockout message), inactive users rejected with a neutral message. Every attempt writes `login_histories`.
- Audit trail viewer: filter by user, event, record, branch, date. Read-only. Hash chain verification command `audit:verify`.
- BR: managers can administer only users whose branches are a subset of theirs, and not privileged roles.

## M4. Customers

- Fields: customer code (auto), name, phone (normalized for matching), email, address, notes.
- Duplicate check on normalized phone when registering (warns, allows override).
- Customer profile: summary, devices, repair history, transaction history, warranty history, outstanding balance. "Repeat customer" badge at 2 or more repairs or transactions (threshold is a setting).
- Search by name or phone, instant results in intake and POS.
- BR: customers are organization-wide. Soft delete only for customers with no history. Customers with history can be deactivated or archived, not deleted.

## M5. Repair Management

**Intake:** captures customer, device, condition, accessories, problem, damage, optional passcode, receiving staff, technician, branch, estimate, down payment, ETA. On save, in one DB transaction: create/find device, create repair job with number, create linked `transaction` (type repair, status `open`), post down payment if any (needs open drawer for cash), write first status history (`Received`), notify the assigned technician. Prints service order and claim stub.

**Status workflow** (allowed transitions; any role limits per matrix):

```
Received -> For Diagnosis -> Awaiting Customer Approval -> In Progress -> For Quality Testing -> Ready for Pickup -> Completed/Released
                         \-> Unrepairable                 \-> Awaiting Spare Parts <-> In Progress
Any non-terminal -> Cancelled (reason required)
Awaiting Customer Approval -> Cancelled (customer declined)
For Quality Testing -> In Progress (failed test)
```

Terminal: Completed/Released, Cancelled, Unrepairable. Reopening a terminal job is not allowed. A warranty claim creates a **new** job linked to the original.

**Detail features:**

- Diagnosis entries (technician, notes, recommended action, estimate). Customer approval timestamp and note recorded when moving past Awaiting Approval.
- Parts used: pick a product, quantity. Immediate branch stock deduction, price from catalog (editable only with `prices.override`), cost from stock average cost. Insufficient stock blocks the entry and suggests setting the job to Awaiting Spare Parts.
- Labor and additional charges: choose a service from the catalog or enter a custom charge (permission-gated).
- Photos: up to 10 images per job, 5 MB each, private storage, tagged by stage.
- Totals recalc: estimate vs actual, down payment, balance.
- Release: requires status Ready for Pickup, balance zero (or `repairs.override-balance` with reason), customer name confirmation, creates warranty, clears the passcode, sets `released_at`, writes history, finalizes the transaction.
- Search: tracking number, customer name or phone, IMEI or serial, device model.
- Print: service order (A4 or 80 mm), claim stub (tracking number, QR/barcode, terms), final invoice/receipt.
- BR: a status change always writes history. Estimated cost changes after approval require re-approval and are audited. Overdue ETA is highlighted. Cancelled jobs with parts consumed require a stock return or loss decision (reversal movement) before cancelling.

## M6. Repair Warranty

- Default period from settings, overridden per job or per service (service warranty beats default).
- Record: start (release date), end, coverage, conditions, status, original job link.
- Lookup: by IMEI, serial, tracking number or customer phone. Result states: **Covered** (with days remaining), **Expired**, **Voided**, **None found**. Lookup is logged.
- Void with reason. Reminder notification X days before expiry (setting), scheduled daily.
- Warranty claim: from the lookup result, create a new repair job flagged `warranty_claim` linked to the original, with charges defaulting to zero for covered items.

## M7. POS and Transactions

- Types: repair (created by M5), parts sale, accessories sale, other services, service packages, miscellaneous charges.
- Cart: search by name, SKU, barcode, or service code. Barcode scan adds quantity 1 per scan. Items can be products, services, packages or custom miscellaneous lines.
- Totals: subtotal, line and order discounts (rule-based, over-limit needs manager authorization), tax (per configured rate), grand total, paid, balance.
- Payments: one or many payment lines per transaction, partial allowed when a customer is attached (walk-in requires full payment unless setting allows), cash with tendered and change, non-cash with reference number when required.
- Completion: stock deduction happens at sale in the same DB transaction. Transaction number issued. Receipt printed or reprinted (reprints are logged and marked "REPRINT").
- Void: only by an authorized user with reason and re-authentication. Writes void record, reverses stock (restock or damage, chosen), reverses payments with cash movements out of the drawer, and keeps the original rows. A voided transaction stays visible and labeled.
- Refund: partial or full, per payment method, linked to returned items. Cash refunds require an open drawer.
- Balances: transactions with a balance appear in the outstanding balances list. Later payments attach to the same transaction.
- BR: no deletion of transactions. Edits after completion are not allowed. Corrections are void and re-ring or refund. Selling price and cost per line are snapshotted.

## M8. Cash Management

- Open drawer: opening balance entered, cannot open a second drawer for the same cashier and branch.
- During shift: cash sales, cash-in, cash-out (reason required), cash expenses, cash refunds, cash supplier payments all create `cash_movements`.
- Close: cashier enters counted cash (optionally by denomination). System shows expected, counted and variance. Variance beyond tolerance (setting) requires a note. Status `closed`.
- Reconcile: manager reviews and marks `reconciled`. Unreconciled drawers older than the cutoff trigger notifications.
- Non-cash totals shown separately by payment method.
- Expenses: category, payee, amount, date, receipt photo, payment method. Cash expenses require an open drawer.
- BR: movements are immutable. Corrections are new movements with reasons.

## M9. Products and Inventory

- Product form per spec (SKU, barcode, name, category, brand, compatible device models, description, cost, price, reorder level, unit, image, supplier, status). SKU auto-suggested.
- Stock overview per branch with consolidated view for all-branch roles, low stock and out of stock filters, valuation (quantity x average cost).
- Operations (all via `InventoryService`): receiving (via purchase receipt or direct receipt with reason), issuance (internal use), adjustments (request then manager approval), damaged, returned items (customer return to stock, return to supplier), physical count (draft, count, review variances, post), transfers.
- Transfer workflow: Request (source branch) → Approve (manager) → Release (source stock out, status in transit) → Receive (destination counts quantities, stock in). Discrepancy on receipt produces a flagged record requiring manager resolution. Cancel allowed before release. Each step writes movements and audit entries and notifies the next actor.
- Low stock: when `quantity_on_hand <= reorder_level` after a movement, queue a notification (deduplicated per product and branch until restocked).
- BR: negative stock is blocked unless explicitly authorized. Cost method is moving average. Every movement references a source document.

## M10. Suppliers and Purchasing

- Supplier records and product catalog (supplier SKU, last cost).
- PO: draft → ordered (approval for amounts above a setting) → partially received → received, or cancelled.
- Receiving: against a PO (or direct), per branch, quantity and cost per line, supplier invoice number. Posting updates stock and average cost and updates PO received quantities. Over-receiving is blocked by default.
- Supplier payments: partial or full, method and reference, PO payment status (unpaid, partial, paid). Supplier statement and purchase history reports.
- BR: PO snapshot of supplier details. Receipts are immutable. Returns to supplier use a `return_out` movement.

## M11. Service Catalog

- Fields: code, name, category, description, standard price, estimated minutes, default technician (optional), warranty days (optional), active.
- Used by repairs (labor lines) and POS (service lines). Packages bundle services and products with a package price.
- Admins create and edit services in the UI. Price changes affect new lines only. Inactive services cannot be added to new transactions but remain on old records.
- Seed list: the ten examples in the brief plus a few common repair types.

## M12. Central Dashboard and Branch Dashboards

- KPI cards: sales today, month, year, repair transactions, pending repairs, completed repairs, active customers (transacted in the last 90 days, setting), inventory value, low-stock items, outstanding balances.
- Charts: daily sales trend, monthly comparison (this year vs last), sales by branch, sales by transaction type, repair status distribution, top-selling parts, most profitable services (by actual margin), branch performance comparison, inventory distribution per branch.
- Branch overview table with the nine columns requested. Row click opens the branch dashboard (same components scoped to one branch).
- Filters: date range, branch, transaction type, payment method, staff, repair status. Filters are query-string driven, shareable, validated server-side, and constrained to the user's branches.
- All figures come from SQL aggregates. Seeder data is realistic but the screens contain no hardcoded numbers.
- Definitions: **Sales** = grand total of non-voided transactions by `transacted_at`. **Net collections** = posted payments minus refunds by payment date. **Outstanding balance** = sum of `balance` on non-voided transactions. Dashboards label which one each card uses.

## M13. Reports

- Each report has filters, on-screen table with totals, print view, Excel export, PDF export. Large exports run on the queue and notify the user when ready.
- Financial reports separate gross sales, discounts, tax, refunds, expenses and net collections. Profit uses recorded costs (line unit costs, expenses). Where cost data is missing the report flags it instead of assuming zero.
- Repair reports include average completion time (received to ready, and received to released), technician throughput, warranty claims.
- Inventory reports as listed in the brief. Fast and slow movers use units sold over a configurable window.

## M14. Notification Center

- Types: repair assigned, repair status updated, repair ready for pickup, low inventory, transfer requested, transfer approved/released/received, pending cash reconciliation, warranty expiring.
- In-app list with read/unread, mark all read, deep links, bell badge. Delivery targets are selected by role and branch. Users can mute types per branch. Email and SMS channels are interfaces only in v1.

## M15. Security and Operations (cross-cutting)

- Session timeout, throttling, headers, audit, upload rules, backup, as in the architecture document.
- Artisan commands: `audit:verify`, `inventory:reconcile` (ledger vs stock), `cash:reconcile-check`, `warranty:remind`, `stock:low-alert`.
