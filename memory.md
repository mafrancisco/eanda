# memory.md: project context for session resume

Read this file first in any new session. Update it at the end of every work session and every phase.

## Project

Multi-branch cellphone repair shop management system. Workspace: `/Users/mafrancisco/Documents/e-ranon`. The owner brief covers 21 sections (organization, branches, users/RBAC, customers, repairs, warranty, POS, cash, inventory, suppliers/PO, services, dashboards, reports, notifications, settings), summarized in `.kiro/specs/repair-shop-platform/requirements.md`.

## Where things stand

- **Phase 1 (planning):** done, approved by the owner.
- **Phase 2 (foundation):** done.
- **Phase 3 (core business operations):** done, report in `docs/reports/phase-3.md` (3.16). The three open items were resolved in session 4: `repairs.update` built, Q13 answered no, `repair_statuses` dropped. **Next: nightly backups, then Phase 4a or 4b.**
- 450 tests pass (about 50 s). See `git log` for the latest commit.
- The dev database `eranon` holds only seeded demo data. Rebuild it any time with `php artisan migrate:fresh --seed` (about 5 s).
- **Session 4:** deployed to production (https://eanda.shop, demo data), login page branding, Phase 3 report, `repairs.update` built, `repair_statuses` dropped.

| Session | Work                                                                | Result                                       |
| ------- | ------------------------------------------------------------------- | -------------------------------------------- |
| 1       | Phase 1 planning                                                    | 8 deliverables in `docs/` and `.kiro/specs/` |
| 2       | Phase 2 foundation                                                  | Committed, 98 tests                          |
| 3       | Phase 3 tasks 3.1 to 3.15, GitHub push, production server inspected | Committed and pushed, 334 tests              |

- **Phase 4a (inventory) in progress, started session 4.** Done: 4a.1 (all inventory migrations, permissions) and 4a.2 (`InventoryService`, `inventory:reconcile`, concurrency tests). 4a.3 done (stock overview `/inventory/stocks`, movement history, valuation, `inventory.history` permission, Inventory sidebar group). 4a.4 and 4a.5 done: direct receiving (`/inventory/receiving`, `PurchaseReceipt`, `StockReceivingService`) and adjustments with approval (`/inventory/adjustments`, `StockAdjustmentService`, `AdjustmentReason`). 4a.6 done: transfers (`/inventory/transfers`, `InventoryTransfer`, `StockTransferService`, `StockNotifier`, stock notifications incl. pending adjustments). 4a.7 done: physical counts (`/inventory/counts`, `StockCount`, `StockCountService`, `InventoryService::setOnHand`). 4a.8 done: suppliers and catalog (`/suppliers`, `SupplierController`, `SupplierProduct`, product form has a usual supplier). 4a.9 done: purchase orders (`/purchasing/orders`, `PurchaseOrderService`, `PurchaseOrderController`, approval threshold setting, receiving against an order, supplier payments). 4a.10 done: repair parts (`RecordRepairPart`, `ReverseRepairPart`, parts panel on the job page; parts are billed at selling price through `RepairTotals::parts`, free on warranty claims, returned parts go back at their original cost). 4a.11 done: low-stock alerts (`inventory:low-stock` every 5 minutes via the scheduler, `LowStockService`, `inventory_stocks.low_stock_notified_at`; one summary per branch to staff with `purchase-orders.create`; products with reorder level 0 are not watched; stock screen filter `status=reorder`). 4a.12 done: `Phase4aLedgerTest` (every flow, then stock equals ledger; negative blocking; organization isolation) and `PurchasingRepairConcurrencyTest` (parts, order receiving, payments). The parallel-process helpers now live in `tests/Pest.php`. 4a.13 done: `docs/reports/phase-4a.md`. **Phase 4a is complete and not deployed.** Open questions for the owner are in the report (demo stock data, a lost-part path, the purchase approval default). **Phase 4b started (owner chose to proceed).** 4b.1 done (schema, permissions, payment methods seeded per organization). 4b.2 done: `Money`, `SaleCalculator`, `TransactionService::checkout`, plus the services 4b.4 and 4b.8 need (`PaymentService`, `CashDrawerService`, `Reauthenticator`, `SnapshotBuilder`). Decisions: tax and the cashier discount limit stay in Settings (no tax_rates or discount_rules tables); a manager may approve with their own password; the drawer tolerance is a setting. 4b.3 done: POS screen (`/pos`, quote endpoint so the screen shows the server's own totals, barcode Enter adds an exact match), transactions list and detail, drawer open. 4b.4 done (later payments on a transaction). 4b.5 done: each repair job owns one transaction (`RepairBilling`, created at intake, rebuilt from labor and parts through `RepairTotals::refresh`); down payment at intake and payments on the job page; release completes the bill; cancel voids it (blocked while money is held, until refunds exist in 4b.7); `down_payment` on the job now means net paid so far. 4b.6 done: receipt and invoice print pages (58, 80, A4) from the transaction snapshots, original vs REPRINT tracked by the browser's beforeprint event (`first_printed_at`, `reprint_count`). 4b.7 done: `TransactionReversalService` (void the whole sale, refund returned goods or money paid beyond the total; approver types their own password through `Reauthenticator`, 5 wrong tries lock for a minute; cash comes from the actor's open drawer; repair bills can be refunded by amount but not voided; goods that were never paid for cannot be refunded, void them). `Transaction::owing()` is the one balance formula, with `returned_total` for goods given back. 4b.8 and 4b.9 done: drawer screens (`/cash-drawers`: movements, non-cash totals, close, reconcile), expenses (`/expenses`: cash from the drawer, receipt photo, cashier limit setting, void), `cash:unreconciled` hourly reminder (setting `drawer_unreconciled_hours`), outstanding balances (`/balances`). 4b.10 to 4b.12 done: hardware check page (`/pos/hardware`) and checklist, sales concurrency and ledger tests (they found and fixed a drawer-open deadlock), `docs/reports/phase-4b.md`. A migration (`grant_phase_4_permissions`) gives existing roles the Phase 4 permissions, because the seeder only gives defaults to roles it creates. **Phase 4a and 4b are complete and not deployed.** Questions for the owner are in the 4b report (payment method editing, manager self-approval, demo data, BIR receipts). **Next: owner's choice of a browser walk-through and deploy, or Phase 5.** Run the full suite by itself (`timeout 280 vendor/bin/pest`), not chained with other commands: chained runs hung. Run Node tools with `PATH=/opt/homebrew/opt/node@24/bin:$PATH` (Node 25 is broken). Models for adjustments, transfers, counts, suppliers and purchasing are created when their features are built. Not deployed to production yet (no UI to use).

- **Phase 5 (dashboards, reports, exports) complete, not deployed.** Report: `docs/reports/phase-5.md`. Every figure comes from `App\Reports\Metrics`; reports are classes in `app/Reports/{Financial,Repairs,Inventory}` listed in `ReportRegistry`, run by `ReportRunner`, printed and exported through `ReportDocument` and `ReportExporter` (OpenSpout for Excel, dompdf for PDF). Filters: `ReportFilters` (shop-timezone days, at most 1,100). Large exports: `ExportReport` job, `ReportReadyNotification`, `reports:prune-exports` (7 days). Dashboards: `DashboardData` and `DashboardController` (overview for `dashboard.central`/`dashboard.branch`, else technician, inventory or cashier view). Charts are hand-written SVG (`components/charts`). `warranty:remind` runs hourly (setting `operations.warranty_reminder_days`, default 7, `repair_warranties.reminder_sent_at`). Permissions reach existing roles through `grant_phase_5_permissions`. Raw SQL rules: offsets go through `?` bindings, column names are `literal-string`; cast unsigned columns before subtracting (MySQL errors on negative unsigned results).
- **Demo data now covers three months.** `DatabaseSeeder` creates a `Database\Seeders\Concerns\DemoTimeline`; `DemoOperationsSeeder` (stock, purchase orders, transfers, drawers, sales, voids, refunds, expenses) and `DemoRepairSeeder` plan their steps onto it, then it runs them in time order. About 1,500 sales, 40 customers. `DemoSeederTest` takes about 22 s.

- **Phase 6 (QA) complete, deployed 2026-12-23** (pre-deploy dump `~/backups/eanda-pre-phase6-20261223-043440.sql.gz`). Report: `docs/reports/phase-6.md`; checklist: `docs/operations/security-checklist.md`. New: `RoleMatrixTest` (reads docs/03), `IsolationTest` (every record route, every list), `SecurityTest`, `CashReconcileTest`, `tests/Concurrency/CrossActionConcurrencyTest.php`; `DemoSeederTest` crawls every page as every role and checks money and stock. **Locks:** never lock an organizations, branches or users row as a mutex (foreign-key shared locks make deadlocks); use `App\Support\Mutex::lock()` on the `locks` table. Lock rows are created with their owner (`Mutex::names`). **CSP:** `SecurityHeaders` sends a nonce policy; inline `<script>` needs `nonce="{{ Vite::cspNonce() }}"`, no inline event handlers. **Indexes:** `Metrics::DATE_INDEX` and `BALANCE_INDEX` are forced in the sales and outstanding queries. New command `cash:reconcile-check`.

## Waiting on the owner

Nothing is blocking. Phase 6 is live. Next: Phase 7; owner to choose an off-server backup destination and try real devices. Owner answered the Phase 5 questions (see the report): low stock includes out of stock, warranty reminders go to the whole branch, production gets a clean state (demo data removed except the product inventory and `superadmin`), packages updated. Open questions remain in the 4a and 4b reports. Next: deploy Phase 5 when asked, then Phase 6.

## Git and GitHub

- Remote `origin` is `https://github.com/mafrancisco/eanda.git`, a **public** repository. Push works over HTTPS with credentials saved in the macOS keychain. SSH keys for GitHub are not set up, and the `gh` CLI is not installed.
- Branches: `main` (production line) and `orak` (working branch, checked out locally, tracking `origin/orak`). Work on `orak`.
- **Never commit server addresses, SSH key names, AWS account details or passwords.** They belong in `memory.local.md`, which is git-ignored. Before pushing, scan with `git log -p | grep` for the IP and key name.
- Before the first push, `git filter-repo` rewrote the two commits that had server details in `memory.md`. A local-only branch `backup/before-scrub` keeps the old history. **It contains the server details. Never push it.** Delete it (`git branch -D backup/before-scrub`) once the owner is happy.
- `git filter-repo` is installed at `/opt/homebrew/bin/git-filter-repo`.

## Stack (approved)

Laravel 13, Vue 3 + TypeScript, Inertia 3 (with Wayfinder route helpers), Tailwind 4, Lucide, MySQL 8+, Spatie Permission (Teams off), Sanctum (future API), Pest, Larastan level 7, Pint, vite-plus (`vp`) for frontend lint and format. Exports use `openspout/openspout` and `barryvdh/laravel-dompdf`. Charts are hand-written SVG (no chart library).

## Document map

- `docs/01-architecture.md` architecture, tenancy, domain designs, security, risks
- `docs/02-erd-and-schema.md` ERDs and tables
- `docs/03-roles-permissions.md` permission matrix
- `docs/04-navigation.md` menu and screens
- `docs/05-module-specs.md` module rules
- `docs/06-roadmap.md` phases, tests, definition of done
- `docs/decisions.md` decisions D1 to D12 and questions Q1 to Q13
- `.kiro/specs/repair-shop-platform/{requirements,design,tasks}.md`. **`tasks.md` is the single checklist.**

## Decisions in force

Questions Q1 to Q12 were not answered one by one, so the defaults in `docs/decisions.md` apply: Super Admin is the top admin inside this business; one role set per user across branches; tax configurable, default 0%, prices inclusive; 58 mm, 80 mm and A4 printing by CSS; walk-in sales need full payment; transfers approved by the source branch manager or owner; Linux VPS without Redis; passcode cleared on release or cancel; no data import; LTS Node.

**Q13 (answered in session 4: no):** warranty lookup only finds warranties in branches the user can access.

- **nginx header buffer:** the job page sends about 4.3 KB of response headers (Vite preload `Link`). Production needs `fastcgi_buffer_size 32k` or the page returns 502. Keep it if the nginx config is ever rebuilt.

## Inventory rules (Phase 4a)

- Only `InventoryService::move()` writes `inventory_stocks` and `inventory_movements`. Callers pass the saved document as the reference. Outgoing stock leaves at the current average cost. Incoming stock needs a unit cost.
- Moving several products in one operation: call `move()` in ascending product id order, so parallel requests lock rows in the same order.
- Never create stock rows with INSERT IGNORE. It deadlocked under parallel first receipts. The service uses upsert (ON DUPLICATE KEY UPDATE). The concurrency tests in `tests/Concurrency/InventoryConcurrencyTest.php` guard this.
- Negative stock needs the caller's request, the `inventory.allow-negative` permission and the branch setting `allow_negative_stock` (default off). The branch form has no toggle for it yet.
- `php artisan inventory:reconcile` replays the ledger and must report no problems.
- MySQL rejects a CHECK constraint on a column whose foreign key has ON UPDATE CASCADE. Use restrict for those columns.

## Working on this Mac

- **The Mac sleeps during long sessions**, which freezes commands and drops SSH, rsync and git connections (seen in session 4 as hangs at random steps). Run `nohup caffeinate -dimsu -t 7200 &` before deploying or long work. `pmset -g log | grep Sleep` shows it.
- `scripts/deploy.sh` now times out instead of hanging (SSH keepalives, rsync `--timeout`, a git fetch stall limit). If a deploy stops part-way, check `storage/framework/down` on the server, compare `public/build/manifest.json`, then rerun the script or its server steps.
- macOS has no `setsid`. Use `nohup ... &` to detach.

## Rules to never break

- Every tenant table has `organization_id`; branch data has `branch_id`. Records from another branch or organization return 404. The backend enforces all access.
- Only `DocumentNumberService` issues numbers. Only `InventoryService` (Phase 4a) will write stock and movements, and every movement needs a source reference.
- Append-only, enforced by MySQL triggers: `audit_logs`, `login_histories`, `repair_status_histories`. Later: `inventory_movements`, `cash_movements`.
- Money is DECIMAL(14,2) handled with bcmath, never floats. Revenue is not profit.
- Documents print from snapshots taken when they were created.
- No placeholder buttons, no hardcoded business data, no mock data in finished modules.
- Do not silently change requirements. Ask before major architecture changes.
- After each phase: report features, files, tests and remaining tasks. Tick `tasks.md`. Update this file.

## How the code is organized (conventions to keep)

- **Workflow changes go through actions** in `app/Actions/Repairs`: `ChangeRepairStatus`, `AssignRepairTechnician`, `AddRepairDiagnosis`, `AddRepairCharge`, `RemoveRepairCharge`, `ApproveEstimateChange`, `CreateWarrantyClaim`. Each locks the job row, checks rules and permission, writes, audits.
- **Services** in `app/Services`: `RepairIntakeService`, `RepairTotals`, `WarrantyService`, `CustomerService`, `ProductService`, `DocumentNumberService`, `RepairNotifier`, `NotificationPreferences`, `AuditLogger`, `SettingsService`, `BranchContext`.
- **Access:** repairs use `RepairJobPolicy` (view, print, viewPasscode, diagnose, recordCharges, approveEstimate). The catalog and warranty routes use `can:` middleware. Form requests return `Gate::inspect()` responses so hidden records give 404, not 403.
- **Permissions** are defined in `app/Support/Permissions.php` (catalog plus role defaults). Add a permission only when its feature ships. **The seeder only gives defaults to new roles**, so after adding a permission, grant it to the existing roles in the dev DB by hand, or rebuild with `migrate:fresh --seed`.
- Frontend pages live in `resources/js/pages`, shared pieces in `components/app` and `components/repairs`, and the sidebar in `resources/js/lib/navigation.ts`.

## Module notes (Phase 3)

- **Customers:** organization-wide, no `branch_id`. Codes `C-000001`. Phone numbers are normalized (`App\Support\PhoneNumber`). A duplicate phone needs `confirm_duplicate`. Customers with repair history can't be deleted.
- **Catalog:** products, categories (one parent level), device brands and models (`/catalog/devices`), services, packages. These are deactivated, never deleted. Cost needs `products.view-cost` to see it and `products.set-cost` to change it. `products.supplier_id` has no UI until 4a.
- **Repair numbers:** `{BRANCH}-RJ-{YYMMDD}-{NNNN}`, per branch per day. `DocumentNumberService::next()` locks the branch (or organization) row, then the sequence row, inside the caller's transaction. Concurrency tests live in `tests/Concurrency`.
- **Intake:** `RepairIntakeService` creates the customer and device if needed, the job, the first history row, up to 10 photos and the snapshots (`customer_snapshot`, `branch_snapshot`, `business_snapshot`) in one transaction. Photos go to the private `local` disk under `repairs/{org}/{job}`, re-encoded to PNG, served by `repairs.photos.show` after a policy check.
- **Review tests:** `tests/Feature/Phase3ReviewTest.php` walks every Phase 3 route for login, other-organization and other-branch access, and denial to a role without access. It fails if a new route has a parameter it doesn't know. It also checks role defaults against the documented matrix, all 100 status pairs, and disguised uploads. `tests/Concurrency/RepairIntakeConcurrencyTest.php` runs parallel intakes.
- **Status workflow:** the map is in `RepairStatus::next()` and the role limits in `App\Support\RepairWorkflow`. A reason is needed to cancel, mark unrepairable, fail a quality test, or approve (the approval note). Awaiting Approval needs a diagnosis. Cancelling is blocked while consumed parts exist.
    - Release needs the customer's typed name and a zero balance. A user with `repairs.override-balance` can release with a balance owing by giving a reason. Release clears the passcode, sets `released_at` and issues the warranty.
- **Visibility:** `repairs.view` alone means only jobs assigned to you, through `RepairJob::visibleTo()`. `repairs.view-all` means every job in your branches. My Jobs board: `/repairs/mine`.
- **Money on a job:** until a charge line exists, the estimate is the bill. After that, the charges are the bill. Balance = bill minus down payment, floored at zero (`RepairTotals`). Changing the estimate after approval sets `needsReapproval()`, which blocks Ready for Pickup and Release until `repairs.approve-estimate` records approval.
    - A catalog price change on a line needs `prices.override`. Custom or additional charges need `repairs.custom-charges`.
- **Passcode:** encrypted, never sent with a page. Revealed by POST `repairs.passcode.reveal` (`repairs.view-device-credentials`, throttled 10 a minute, audited without the value).
- **Warranty:** issued at release. The days come from, in order: the release override (needs `warranties.manage`), the longest service warranty on the charges, then the job's `warranty_days`. Zero means no warranty.
    - Only `active` and `voided` are stored. Covered and expired are derived from `end_date`, inclusive.
    - Claim jobs link back through `original_repair_job_id`, with estimate 0 and no warranty of their own. One open claim per warranty.
    - Lookup at `/warranties` is audited with the term masked to its last 4 characters. The void route is named `warranties.invalidate` because Wayfinder can't export a function named `void`.
- **Printing:** `GET repairs/{repair}/print/{service-order|claim-stub}?size=58mm|80mm|a4`. Blade views live in `resources/views/print`, data comes from `RepairPrintData`, and each print is audited. The barcode is Code 39 from `App\Support\Code39`, written in-house because Composer can't install packages. **It hasn't been tested with a real scanner yet.**
- **Notifications:** `RepairNotifier` runs after commit and never throws into the workflow. Types are in `NotificationType` (assigned, status changed, ready).
    - Recipients are the assigned technician and the staff member who received the job, plus branch staff with `repairs.release` for ready-for-pickup. The person making the change is never notified.
    - Preferences live at `/settings/notifications`. A branch setting beats the all-branches setting, and the default is on.
    - The bell polls every 60 s, reloading only the `notifications` shared prop.
    - Customer SMS or email goes through `App\Contracts\CustomerNotifier`, bound to a no-op in `AppServiceProvider`.
- **Demo data:** `DemoFoundationSeeder` (organization, 3 branches MNL, QC and MKT, 16 users), then `DemoCatalogSeeder`, then `DemoRepairSeeder`.
    - The repair seeder creates 37 jobs over 28 days in every status: warranties covered, expired, voided and none, a claim, an overdue job and a pending re-approval. Every step goes through the real actions as the right staff member, on a moving clock (`Database\Seeders\Concerns\ControlsClock`).
    - "Paid" is simulated by moving the balance into `down_payment` until 4b.
    - Logins (password `password`): `superadmin`, `owner`, `manager.mnl`, `cashier.mnl`, `tech.mnl`, `inventory.mnl`, the same for `qc` and `mkt`, `tech2.mnl`. `former.cashier` is inactive.

## Waiting for later phases

- **Phase 4a:** repair parts with stock deduction and reversal (`repair_parts` table ready). Add the foreign keys `repair_parts.inventory_movement_id` and `products.supplier_id`. Add notification types for low stock and transfers.
- **Phase 4b:** a linked transaction per repair job, created at intake, plus down payment and payments. Release finalizes the transaction. Add the foreign keys `repair_jobs.transaction_id` and `repair_parts.transaction_item_id`. Replace the demo seeder's simulated payment with real payments.

## Commands

```zsh
export PATH="/opt/homebrew/opt/node@24/bin:$PATH"   # Node 24 LTS, keg-only
timeout 60  vendor/bin/pint --parallel --test
timeout 150 vendor/bin/phpstan analyse --memory-limit=1G
timeout 60  npm run check            # vite-plus lint and format (not ESLint)
timeout 120 npm run types:check      # vue-tsc
timeout 290 vendor/bin/pest --parallel --processes=4   # about 80 s; never run two test commands at once (they share eranon_test)
timeout 150 php artisan migrate:fresh --seed   # rebuild dev demo data
php artisan audit:verify
```

- **Never run `migrate:fresh --env=testing`.** There is no `.env.testing`, so it wipes the dev DB. Tests use `eranon_test` through `phpunit.xml`.
- Run tests and seeds on their own with `timeout`. Long chained commands hung several times in session 3, even though each part finished in seconds alone.
- `composer ci:check` runs all the steps above, but it sometimes hangs. Use the direct commands.

## Open items and blockers

- **Composer crashes** (exit 139, a segfault inside curl_multi) on PHP 8.5.0 with Composer 2.9.2. Workaround that works: `php -d memory_limit=-1 -d disable_functions=curl_multi_init,curl_multi_exec /usr/local/bin/composer <command>`. `composer audit` was clean after the Phase 5 patch updates (Symfony 8.2.2, Guzzle 8.8.1, league/commonmark 2.11.1).
- **Not checked in a browser:** none of the Phase 3 screens has been clicked through in a browser yet. Printouts haven't been printed on a thermal printer.
- **Test data:** don't assert on random factory or hash values. 3.12 found flaky tests caused by that. Use fixed values.
- **Testing uploads:** `UploadedFile::fake()` reports a type based on the file name, so it can't test content checks. Use a real temp file with `new UploadedFile($path, $name, null, null, true)` (see `Phase3ReviewTest`).
- **Editing code with scripts:** Pint rewrites fully qualified class names into imports, so text replacements written against the earlier form silently match nothing. Check that every replacement applied.

## Environment

- **Local preview:** `php artisan serve` then open http://localhost:8000 (demo logins above). A second database, `eranon_preview`, holds a freshly seeded copy for screenshots: `DB_DATABASE=eranon_preview php artisan serve --port=8765`. Headless screenshots of signed-in pages: log in with curl into a cookie jar, then pass the cookies to Chrome over the DevTools protocol (a small Node script). Run `npm run build` first if frontend files changed. A server started by Kiro stops when the Kiro session ends.
- macOS, zsh. PHP 8.5.0, Composer 2.9.2, Node 24.24.0 via `node@24` (Node 25 also installed, not used), MySQL 9.6 via Homebrew (`mysql -u root`, no password).
- PHP extensions used: pdo_mysql, gd, mbstring, bcmath.
- AWS CLI profiles on this Mac belong to other projects. Details are in `memory.local.md`. Do not touch their resources.

## Deployment

- **Phase 5 deployed 2026-12-22 (commit `18413dc`):** migrations `grant_phase_5_permissions` and `add_reminder_sent_at_to_repair_warranties` ran; role permissions checked; schedules `warranty:remind` and `reports:prune-exports` listed; queue worker restarted; `storage/fonts` writable; dashboard, reports, print, Excel and PDF answer as the super administrator. Pre-deploy dump: `~/backups/eanda-pre-phase5-20261222-060744.sql.gz`.
- **Production clean start (2026-12-22, owner's request):** all demo data removed except the product inventory. Kept: the organization "E & A Cell Phone Repair", its 3 branches and settings, roles, payment methods, expense categories, 34 products and 6 categories, 2 stock rows with their 2 receipts, the open stock count LB-SC-261216-0001, and `superadmin` (the only user). Removed: 15 users, customers, devices, all repair jobs and their history, services, packages, service categories, the device catalog and its product links, the unedited demo product AUD-EAR, notifications, sessions, repair and customer numbering, the audit log and login history. The append-only triggers were dropped for the deletes and restored from their saved definitions (all 10 present, each still refuses). `audit:verify` and `inventory:reconcile` pass. Dump taken just before: `~/backups/eanda-pre-cleanup-20261222-063413.sql.gz`; trigger definitions saved as `~/backups/eanda-triggers-backup.sql`. **Production now has no demo logins.** Never run demo seeders there.
- **Deployed 2026-12-22 (commit `a282791`, `main`):** Phase 4a and 4b in full, the premium sign-in page and the favicon built from the logo or icon uploaded in Settings (`/brand/icon/{size}`, optional dedicated icon in Settings, Business). Migrations ran cleanly on MySQL 8.4. A named pre-deploy dump is at `~/backups/eanda-pre-phase4-20261222-021324.sql.gz` on the server. Smoke test: every new screen answers 200 as the super administrator; signed-out visitors are redirected; `inventory:reconcile` passes; the scheduler lists `inventory:low-stock` and `cash:unreconciled`. The production demo shop still has no sales, stock or drawers.
- **How the deploy went (repeat it this way):** run `nohup caffeinate -dimsu -t 7200 &`; pre-deploy dump (`BACKUP_DIR=/home/ubuntu/backups /usr/local/sbin/eanda-backup`, then copy the newest `eanda-db-*.sql.gz` to `eanda-pre-<name>-<time>.sql.gz`); fast-forward `main` to the working branch and push; run `scripts/deploy.sh`; then check services, `schedule:list`, `inventory:reconcile` and a signed-in smoke test of the main pages. In zsh keep SSH options in an array (`SSHO=(-i key -o ...)` and `"${SSHO[@]}"`), not a string.

- **Backups (session 4):** nightly at 19:00 UTC (03:00 Manila) via `/etc/cron.d/eanda-backup`, kept in `/home/ubuntu/backups` on the server. Restore drill passed. **Not off-server yet.** See `docs/operations/backups.md`. Check `last-backup.status` after each deploy.

- **Target:** one AWS EC2 server running Ubuntu 26.04 (small, under 1 GB RAM). SSH access only, with no AWS console access. Address, SSH command, server facts and the plan are in `memory.local.md` on the owner's Mac.
- **Status (session 4):** deployed from `main` with demo data at https://eanda.shop (DNS at GoDaddy, Elastic IP attached, Let's Encrypt) (every demo password replaced by one generated password, kept in `memory.local.md`). nginx, PHP 8.5 FPM, MySQL 8.4, queue worker and scheduler run. Update with `scripts/deploy.sh` (needs `DEPLOY_HOST` and `DEPLOY_KEY`, see `memory.local.md`).
- **Agreed approach:**
    1. Harden: firewall for SSH, HTTP and HTTPS; fail2ban; unattended upgrades; 2 GB swap.
    2. Install nginx, PHP 8.5 FPM, MySQL 8.4 (low-memory settings) and Composer.
    3. Clone from GitHub, write a production `.env` (fresh key, debug off, secrets only on the server) and migrate.
    4. Build assets on the Mac and copy them up, since the server has too little RAM to build.
    5. HTTPS with Let's Encrypt on an sslip.io hostname until there is a domain.
    6. A deploy script for updates.
    - Production does not run the demo seeders (`DatabaseSeeder` skips them when `APP_ENV=production`), so an administrator account has to be created.
