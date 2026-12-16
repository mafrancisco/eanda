# A. System Architecture Document

Status: DRAFT for review. No application code exists yet.

## 1. Environment findings (Phase 1 inspection)

| Item              | Found                                                              | Note                                                                                                 |
| ----------------- | ------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------- |
| Project directory | Empty, not a git repo                                              | Greenfield. `git init` in Phase 2.                                                                   |
| PHP               | 8.5.0                                                              | Laravel 13 needs PHP 8.3+. Some third-party packages may lag on 8.5 deprecations (risk R2).          |
| Composer          | 2.9.2                                                              | OK                                                                                                   |
| Node / npm        | 25.2.1 / 11.8.0                                                    | Odd-numbered, non-LTS. Recommend Node 22 or 24 LTS for the build toolchain (risk R3).                |
| MySQL             | Server running via Homebrew, client 9.6                            | Target is MySQL 8+. Confirm server version in Phase 2.                                               |
| PHP extensions    | `pdo_mysql`, `gd`, `mbstring`, `bcmath` present. `intl` not listed | `intl` is needed only if we use `NumberFormatter`. Decide in Phase 2.                                |
| Laravel           | 13.x current stable                                                | `spatie/laravel-permission` 8.6 and `inertiajs/inertia-laravel` 3.8 both declare Laravel 13 support. |

## 2. Goals and constraints

- One organization with many branches today. Every tenant table carries `organization_id`, so a later SaaS split needs no schema rewrite.
- All authorization is enforced on the backend. Vue hides controls for usability only.
- Money, stock and audit data must be correct and traceable before the UI is polished.
- Inertia pages now. Domain logic lives in services that an `/api/v1` layer can reuse later (Sanctum).

## 3. Stack decisions

| Concern                 | Decision                                                                                   | Why                                                                                                                                                         |
| ----------------------- | ------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Backend                 | Laravel 13, PHP 8.3+                                                                       | Required.                                                                                                                                                   |
| Frontend                | Vue 3 (`<script setup>`, TypeScript), Inertia 3                                            | Required. TypeScript catches prop mismatches between controllers and pages.                                                                                 |
| Starter                 | Official Laravel Vue starter kit as the base (Tailwind 4, Lucide, dark mode, Fortify auth) | Saves auth and layout work. To verify in Phase 2: that the kit supports username login, and that it fits Laravel 13. Fallback: Breeze-style manual install. |
| Styling                 | Tailwind CSS 4 plus a small in-house component library (`resources/js/components/ui`)      | Required. Reusable cards, tables, dialogs, toasts.                                                                                                          |
| Icons                   | `lucide-vue-next`                                                                          | Required.                                                                                                                                                   |
| Charts                  | Chart.js via `vue-chartjs`                                                                 | Lighter than ApexCharts, good dark-mode theming.                                                                                                            |
| Database                | MySQL 8+, InnoDB, utf8mb4                                                                  | Required.                                                                                                                                                   |
| RBAC                    | `spatie/laravel-permission` with the Teams feature disabled                                | See section 5.                                                                                                                                              |
| API auth (future)       | Laravel Sanctum                                                                            | Token auth for mobile. Installed in Phase 2, routes added later.                                                                                            |
| Excel export            | `maatwebsite/excel`                                                                        | Verify Laravel 13 compatibility in Phase 2. Fallback: `openspout/openspout`.                                                                                |
| PDF                     | `barryvdh/laravel-dompdf`                                                                  | Reports and A4 documents. Verify compatibility. Fallback: browser print CSS.                                                                                |
| Receipts                | Server-rendered HTML with `@media print` CSS, 58 mm, 80 mm and A4 templates                | No printer driver dependency.                                                                                                                               |
| Queue / cache / session | `database` driver at start, Redis optional later                                           | No extra infrastructure needed.                                                                                                                             |
| Backups                 | `spatie/laravel-backup`                                                                    | Phase 7.                                                                                                                                                    |
| Tests                   | Pest 4 with a MySQL test database                                                          | Locking and constraint behavior must be tested on MySQL, not SQLite.                                                                                        |
| Static analysis / style | Larastan (level 6+), Laravel Pint, ESLint, vue-tsc                                         | Quality gates in CI.                                                                                                                                        |

## 4. Layered architecture

```
Browser (Vue 3 + Inertia pages)
   |  Inertia visits / XHR
Routes (web.php now, api/v1.php later)
   |
Middleware: auth, throttle, EnsureActiveUser, SetCurrentBranch, HandleInertiaRequests
   |
Controllers (thin: authorize, validate via FormRequest, call Action/Service, return Inertia/Resource)
   |
Form Requests (validation + authorize())      Policies (per model; branch-aware)
   |
Actions / Services (all business rules, wrapped in DB transactions)
   |
Eloquent Models (relationships, casts, global scopes) -> MySQL
   |
Events -> Listeners (audit, notifications) -> Queue
```

### Directory layout (target)

```
app/
  Actions/            single-purpose use cases, e.g. Repair/ChangeRepairStatus, Pos/RecordPayment
  Services/           multi-step domain services: InventoryService, DocumentNumberService,
                      CashDrawerService, TransactionService, RepairService, TransferService, ReportService
  Models/             + Concerns/BelongsToOrganization, BelongsToBranch, HasAuditTrail
  Policies/
  Http/Controllers/   by module (Repair/, Pos/, Inventory/, Admin/ ...)
  Http/Requests/
  Http/Resources/     JSON shapes shared by Inertia props and future API
  Enums/              RepairStatus, TransactionType, TransactionStatus, MovementType, TransferStatus ...
  Notifications/
  Support/            Money, BranchContext, SnapshotBuilder
database/migrations, seeders, factories
resources/js/
  pages/ (by module)  components/ui, components/domain  layouts/  composables/  types/
tests/Feature, tests/Unit
docs/, .kiro/specs/
```

Rules: controllers contain no business logic. Only services write to `inventory_stocks`. Only `InventoryService` writes `inventory_movements`. Only `DocumentNumberService` issues numbers.

## 5. Multi-branch and tenancy model

- **Organization scope.** `BelongsToOrganization` trait adds a global scope on `organization_id` taken from the authenticated user, and fills it on create.
- **Branch scope.** `BelongsToBranch` trait adds a global scope limiting rows to `auth()->user()->accessibleBranchIds()`. Users with the permission `branches.access-all` (Super Admin, Owner) see every branch of their organization.
- **Active branch.** A user with several branches picks an active branch (stored in session, validated against their assignments on every request by `SetCurrentBranch`). Create operations default to it. List pages can filter to "All my branches" where the role allows.
- **Policies** check both permission and branch membership. A record from a branch the user is not assigned to returns 404, not 403, to avoid leaking existence.
- **Roles.** Roles are organization-wide (Spatie without Teams). Branch access comes from the `branch_user` pivot. Assumption A1 in section 9: a user holds the same role in every branch they are assigned to.
- **Catalog sharing.** Products, services, customers, suppliers and categories are organization-level (no `branch_id`). Stock, transactions, repairs, cash and expenses are branch-level.
- **Historical accuracy (rule 12).** Transactions, repair jobs and purchase orders store snapshots: business name, address, logo path, branch name, branch code, tax rate, and per-line item name, price and cost. Receipts for old transactions render from snapshots, so later setting changes never rewrite history.

## 6. Core domain designs

### 6.1 Document numbering

`document_sequences(organization_id, branch_id, type, period_key, last_number)` with a unique key. `DocumentNumberService::next()` runs inside the caller's transaction using `SELECT ... FOR UPDATE`. Format is configurable. Defaults:

- Repair job: `{BRANCH}-RJ-{YYMMDD}-{NNNN}` e.g. `MNL-RJ-260115-0007`
- Transaction: `{BRANCH}-TX-{YYMMDD}-{NNNNN}`
- Others: `PO`, `TR` (transfer), `SC` (stock count), `AD` (adjustment), `RC` (receiving), `EX` (expense).
  Unique indexes on the number columns are the final guard.

### 6.2 Money

`DECIMAL(14,2)` columns. PHP side uses a `Money` value object over `bcmath` strings, never floats. Rounding is half-up at line level, and totals are sums of rounded lines. Tax can be inclusive or exclusive per organization setting (open question Q3).

### 6.3 Inventory

- `inventory_stocks(branch_id, product_id, quantity_on_hand, quantity_reserved, average_cost)` unique on `(branch_id, product_id)`. It is a cache of the ledger.
- `inventory_movements` is an append-only ledger. Columns include `movement_type`, signed `quantity`, `balance_after`, `unit_cost`, and a **required** polymorphic `reference` (rule 9). Every movement has a source document: receiving, transfer, repair part, transaction line, adjustment, stock count, or return.
- `InventoryService::move()` locks the stock row (`lockForUpdate`), rejects negatives unless the branch setting `allow_negative_stock` is on and the user has `inventory.allow-negative`, updates the stock, and writes the movement in one transaction.
- Cost method: moving weighted average, recorded per movement so profit uses actual cost (rule 14). Alternative FIFO is heavier and is not proposed for v1.
- Transfers: `requested -> approved -> in_transit (released, stock out of source) -> received (stock into destination)`, plus `rejected` and `cancelled`. Release and receive each write movements. Partial receipt records a discrepancy that must be resolved by an adjustment.

### 6.4 Repair workflow

- `RepairStatus` enum with a transition map (labels, colors and the allowed transitions are all code-defined so reporting stays reliable. The planned `repair_statuses` table was dropped in session 4 because nothing used it).
- `ChangeRepairStatus` action: locks the job, validates the transition and permission, writes `repair_status_histories` (previous, new, user, timestamp, remarks), fires notifications. Completion/release requires balance paid (or manager override with reason), creates the warranty record, and finalizes the linked transaction.
- Each repair job owns one `transaction` (type `repair`), created at intake. Parts, labor and extra charges become `transaction_items`. The down payment is a `payment` against it. This keeps one payment trail (rule 8).
- Parts consumed: `repair_parts` creates an `inventory_movement` (type `repair_consumption`) immediately when the technician records the part. Removing a part writes a reversing movement, not a delete (rule 6).
- **Device PIN.** Stored with Laravel `encrypted` cast. Visible only with `repairs.view-device-credentials`. Each reveal is written to the audit log. Cleared on release or cancellation. Never included in receipts, logs or Inertia shared props.

### 6.5 POS, payments, voids, refunds

- A transaction moves `draft -> open -> partially_paid -> paid`, with side states `voided` and `refunded` / `partially_refunded`. Totals (`subtotal`, `discount_total`, `tax_total`, `grand_total`, `amount_paid`, `balance`) are computed by `TransactionService` only.
- A payment is immutable. Corrections are a refund row or a void row with `authorized_by`, reason and timestamp. Authorization uses a manager PIN/password re-entry dialog, not just a role check.
- Discounts above the cashier's limit require manager authorization (`discount_rules`).
- Barcode scanners act as keyboard input. The POS search field handles Enter-terminated scans.

### 6.6 Cash management

- `cash_drawers` is one row per branch, per cashier, per open session (opening balance, opened/closed times, counted cash, expected cash, variance, status).
- `cash_movements` is the ledger for the drawer: opening float, cash sale payment, cash-in, cash-out, expense, refund, closing adjustment. Each row links to its source payment or expense.
- Cash payments create a movement automatically in the same DB transaction. Closing computes `expected = opening + cash in - cash out`, compares with the actual count, stores variance, and moves the drawer to `reconciled` after manager review.
- A payment cannot be accepted by a cashier who has no open drawer, if the payment method is cash.

### 6.7 Audit trail

- `audit_logs` is append-only: no update or delete through the app, and MySQL triggers reject `UPDATE`/`DELETE` on `audit_logs`, `inventory_movements`, `repair_status_histories`, `payments`' financial columns and `cash_movements`. Each row carries a `prev_hash` and `row_hash` (SHA-256 chain) so tampering is detectable by a verification command.
- Written by an `Auditable` trait and by explicit `AuditLogger::record()` calls for sensitive events (void, refund, price override, stock adjustment, PIN reveal, role change, login failures).

### 6.8 Notifications

Laravel database notifications plus broadcast-free polling (Inertia partial reload every 60 s). `notification_preferences(user_id, branch_id nullable, type, channel, enabled)` supports role- and branch-based customization. Email/SMS channels are defined as interfaces, not implemented in v1 (the brief calls them future integrations). Scheduled jobs: low stock, warranty expiry, unreconciled drawers.

### 6.9 Reporting

`ReportService` builds each report from a query class with a shared filter object (date range, branch ids already narrowed to the user's access, type, method, staff, status). The same query feeds the screen, print view, Excel export and PDF export. Dashboards use indexed aggregate queries first. If they get slow at scale, add daily summary tables later (risk R6).
Definitions: gross sales = sum of line totals before discount; net collections = payments received minus refunds; revenue != profit. Profit = recognized net sales minus recorded cost of parts and goods minus expenses, shown in separate lines.

### 6.10 Security controls

| Control         | Implementation                                                                                                                                                                                                          |
| --------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Authentication  | Username (and optional email) + password, bcrypt/argon2, `is_active` check, login throttling (5 attempts per username+IP per minute, then lockout), session regeneration, idle timeout, optional 2FA later via Fortify. |
| Authorization   | Spatie permissions + Policies + branch scopes. Test per role per endpoint.                                                                                                                                              |
| CSRF            | Laravel default, Inertia handles the XSRF header.                                                                                                                                                                       |
| Validation      | FormRequest on every write. Enum, `exists` rules scoped to organization and branch.                                                                                                                                     |
| SQL injection   | Eloquent / query builder bindings only. No raw interpolation.                                                                                                                                                           |
| Uploads         | Validated MIME and size, re-encoded images (GD) to strip payloads and EXIF, random filenames, stored on a private disk, served through authorized controllers. Logo on the public disk.                                 |
| Mass assignment | Explicit `$fillable`. `organization_id` and `branch_id` never come from the client.                                                                                                                                     |
| Sessions        | Database sessions, secure/HttpOnly/SameSite cookies, login history with IP and user agent, "log out other devices".                                                                                                     |
| Secrets         | `.env` only.                                                                                                                                                                                                            |
| Soft deletes    | On customers, products, services, suppliers, branches, users, expenses. Not on ledgers.                                                                                                                                 |
| Headers         | CSP, HSTS (production), X-Frame-Options, Referrer-Policy via middleware.                                                                                                                                                |
| Backups         | Nightly encrypted DB dump plus uploads, tested restore (Phase 7).                                                                                                                                                       |

## 7. API readiness

- Controllers return Inertia responses built from `JsonResource` classes. A future `routes/api.php` (`/api/v1`, Sanctum) reuses the same Actions, Resources and Policies.
- No business logic in controllers or Vue. Identifiers are sequential bigints internally. Public lookup (customer status check) uses the tracking number.

## 8. Quality strategy

- Pest feature tests for each critical workflow: payment, stock deduction, transfer, repair completion, void, drawer close.
- Dedicated isolation suite: for every branch-scoped endpoint, a user from branch B must get 404 on branch A records.
- Concurrency tests for stock and numbering using parallel processes against MySQL.
- GitHub Actions (or equivalent) runs Pint, Larastan, vue-tsc, ESLint, Pest.

## 9. Assumptions (change any of these and tell me)

- A1. A user has one role set across all of their assigned branches.
- A2. Customers, products, services, suppliers are shared across the organization.
- A3. One business organization is live now. The "Super Administrator" is an organization-level system admin. Multi-organization management UI is deferred, but the schema is ready.
- A4. Currency is PHP for all transactions. Currency is a setting for display, with no multi-currency conversion.
- A5. SMS and email sending are out of scope for v1. Notification channel interfaces are in place.
- A6. English UI only.

## 10. Technical risks

| ID  | Risk                                                                       | Mitigation                                                                                                                     |
| --- | -------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------ |
| R1  | Stock or cash drift from race conditions                                   | Row locks, ledger-only writes, reconciliation command, concurrency tests.                                                      |
| R2  | PHP 8.5 and Laravel 13 are new. Third-party packages may lag               | Verify each package during Phase 2 install. Pin versions. Fallbacks listed above.                                              |
| R3  | Node 25 is non-LTS                                                         | Use Node 22/24 LTS via nvm for builds.                                                                                         |
| R4  | Cross-branch data leaks                                                    | Global scopes plus policies plus an automated isolation test suite. Raw queries in reports must call the shared branch filter. |
| R5  | Scope size (about 75 tables, 20+ modules)                                  | Phased delivery with a working vertical slice per phase.                                                                       |
| R6  | Dashboard performance                                                      | Composite indexes first, summary tables only if measured need.                                                                 |
| R7  | Printing differences across thermal printers                               | Test 58/80 mm CSS on real hardware early in Phase 4.                                                                           |
| R8  | Device PIN storage is sensitive                                            | Encrypt, permission-gate, audit reveals, auto-purge, document the policy for the shop owner.                                   |
| R9  | Data-protection compliance (Philippine Data Privacy Act) for customer data | Retention note, access logs, export/erase procedure. Confirm with the owner.                                                   |
