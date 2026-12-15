# memory.md: project context for session resume

Read this file first in any new session. Update it at the end of every work session and every phase.

## Project

Multi-branch cellphone repair shop management system. Workspace: `/Users/mafrancisco/Documents/e-ranon`. Owner brief covers 21 sections (modules: organization, branches, users/RBAC, customers, repairs, warranty, POS, cash, inventory, suppliers/PO, services, dashboards, reports, notifications, settings). Full brief is summarized in `.kiro/specs/repair-shop-platform/requirements.md`.

## Stack (approved)

Laravel 13 (PHP 8.5 local, needs 8.3+), Vue 3 + TypeScript, Inertia 3, Tailwind 4, Lucide, Chart.js (vue-chartjs), MySQL 8+, Spatie Permission 8.x (Teams off), Sanctum (future API), Pest, Larastan, Pint. Excel: maatwebsite/excel. PDF: dompdf. Verify each package against Laravel 13 / PHP 8.5 at install.

## Document map

- `docs/01-architecture.md` architecture, tenancy, domain designs, security, risks, assumptions
- `docs/02-erd-and-schema.md` ERDs and all tables
- `docs/03-roles-permissions.md` permission matrix
- `docs/04-navigation.md` menu and screens
- `docs/05-module-specs.md` module rules
- `docs/06-roadmap.md` phases, tests, definition of done
- `docs/decisions.md` decisions D1-D12 and questions Q1-Q12
- `.kiro/specs/repair-shop-platform/{requirements,design,tasks}.md` Kiro spec. **tasks.md is the single checklist.**

## Approval status

- Phase 1 plan APPROVED by owner. Open questions Q1-Q12 were not individually answered, so the defaults in `docs/decisions.md` apply:
  Super Admin = top admin inside this business; one role set per user across branches; tax configurable default 0% prices inclusive; 58/80/A4 print by CSS; walk-in needs full payment; transfer approved by source branch manager or owner; Linux VPS no Redis; passcode cleared on release/cancel; no data import; LTS Node.

## Key rules to never break

- Every tenant table has `organization_id`; branch data has `branch_id`. Foreign-branch records return 404. Backend enforces all access.
- Only `InventoryService` writes `inventory_stocks` / `inventory_movements`. Only `DocumentNumberService` issues numbers. Every movement has a required source reference.
- Append-only: audit_logs, inventory_movements, cash_movements, repair_status_histories, login_histories (service + MySQL triggers).
- Money is DECIMAL(14,2) with bcmath, never floats. Revenue is not profit.
- Snapshots of business/branch/item price and cost on transactions and repair jobs.
- Repair job owns one transaction. Repair parts deduct stock immediately.
- No placeholder buttons, no hardcoded business data, no mock data in completed modules.
- Do not silently change requirements. Ask before major architecture changes.
- After each phase: report features, files changed, tests, remaining tasks. Tick tasks.md. Update this file.

## Environment (checked in session 1)

- macOS, zsh. PHP 8.5.0, Composer 2.9.2, Node 25.2.1 (non-LTS), npm 11.8.0.
- MySQL server 9.6.0 running via Homebrew, `mysql -u root` works without password locally.
- PHP ext: pdo_mysql, gd, mbstring, bcmath present. `intl` not confirmed.
- No nvm/fnm/volta. Homebrew available. Plan: install `node@24` via brew (keg-only) and use via PATH.
- Directory was empty at start. Not a git repo yet.

## Progress log

| Date      | Phase              | Status         | Notes                                                              |
| --------- | ------------------ | -------------- | ------------------------------------------------------------------ |
| session 1 | Phase 1 planning   | DONE, approved | 8 deliverables written (docs/ and .kiro/specs/).                   |
| session 2 | Phase 2 foundation | DONE           | 98 tests pass. Pint, Larastan, vp check, vue-tsc, build all clean. |
| session 2 | Phase 3 core ops   | NEXT           | 3.1 to 3.14 done. Next 3.15.                                       |

## Next steps (Phase 3, see tasks.md 3.15 onward)

1. Tests review for Phase 3 (3.15), then the Phase 3 report (3.16). Demo data (3.14, done): `php artisan migrate:fresh --seed` (about 5 s) builds the foundation, then `DemoCatalogSeeder` (8 brands, 22 models, 24 products, 12 services, 2 packages) and `DemoRepairSeeder` (24 customers, 37 jobs across 28 days in every status, warranties covered, expired, voided and none, one warranty claim, one overdue job, one pending re-approval). The repair seeder runs every step through the real actions as the right staff member on a moving clock (`Concerns\ControlsClock`), so history, audit chain and notifications are consistent. "Paid" is simulated by moving the balance into `down_payment` until 4b adds payments. Demo logins: superadmin, owner, manager.mnl, cashier.mnl, tech.mnl, inventory.mnl (same for qc and mkt), password "password". Notifications (3.13, done): `RepairNotifier` is called after commit from `ChangeRepairStatus`, `AssignRepairTechnician` and `RepairIntakeService`; it never throws into the workflow. Types in `NotificationType` (assigned, status changed, ready). Recipients: the technician and the receiving staff member, plus branch staff with `repairs.release` for ready-for-pickup; the actor is never notified. Preferences per user, type and branch (`notification_preferences`, branch beats all-branches, default on) at `/settings/notifications`. The bell polls every 60 s with `usePoll` and reloads only the `notifications` shared prop. SMS or email: `App\Contracts\CustomerNotifier`, bound to a no-op in `AppServiceProvider`. Later phases add types (low stock, transfers, cash, warranty expiry) to `NotificationType`. Printables (3.12, done): `GET repairs/{repair}/print/{service-order|claim-stub}?size=58mm|80mm|a4` renders Blade views in `resources/views/print`, data from `RepairPrintData`, audited as `repair_job.printed`, permission `repairs.print`. `repair_jobs.business_snapshot` holds business details and receipt texts at intake, so reprints do not change. Jobs with no snapshot use today's details. The barcode is Code 39 generated by `App\Support\Code39` (job numbers use only letters, digits and dashes); test it with a real scanner. Warranties (3.11, done): `WarrantyService` issues one at release (days = release override by `warranties.manage`, else the longest service warranty on the job's charges, else the job's `warranty_days`). Stored status is only `active` or `voided`; covered and expired are derived from `end_date` (inclusive). Claim jobs have `original_repair_job_id` set, estimate 0, `warranty_days` 0 (so no new warranty). One open claim per warranty. Lookup (`/warranties`) is limited to the user's branches (assumption, see below), is audited as `warranty.lookup` with the term masked to its last 4 characters. Void and extend use `warranties.manage` and need a reason. Route `warranties.invalidate` (Wayfinder cannot export a function named `void`). Passcode reveal is POST `repairs.passcode.reveal` (permission `repairs.view-device-credentials`, throttled 10/min, audits `repair_job.passcode_revealed` without the value, `no-store`). Diagnosis and charges are done (3.9): `AddRepairDiagnosis`, `AddRepairCharge`, `RemoveRepairCharge`, `ApproveEstimateChange`, totals in `RepairTotals`. Balance rule: the estimate is the bill until a charge line exists, then the charges are the bill, minus down payment, floored at zero. 4a adds parts to charges and 4b adds payments. `repair_jobs.approved_estimate` holds the last customer-approved estimate; a different `estimated_cost` blocks Ready for Pickup and Release until `repairs.approve-estimate` records re-approval. Moving AwaitingApproval to InProgress needs a note and stamps the approval. AwaitingApproval needs at least one diagnosis. Catalog price changes on a line need `prices.override`; custom or additional charges need `repairs.custom-charges`. Technician assignment is `AssignRepairTechnician` (needs `repairs.assign`, logs `repair_job.assigned`). `/repairs/mine` is the My Jobs board and `Technicians::forBranch()` lists eligible technicians. List filters: technician, branch, priority, overdue, received dates. Status changes go only through `App\Actions\Repairs\ChangeRepairStatus` (map in `RepairStatus::next()`, role limits in `RepairWorkflow`). Release already checks customer name and balance (override needs `repairs.override-balance` plus a reason), clears the passcode and sets `released_at`. Release does NOT yet create the warranty (3.11) or finalize the linked transaction (4b). Cancelling is blocked while consumed parts exist. Approval timestamp on diagnosis is 3.9. Intake (`RepairIntakeService`) writes the first history row. Down payment and the linked transaction are NOT created at intake yet. Add them in 4b (`repair_jobs.transaction_id`, `down_payment`, `balance` are ready).
   Repair permissions: `repairs.view` (own assigned jobs only), `repairs.view-all`, `repairs.create`, `repairs.assign`. `RepairJob::visibleTo($user)` and `RepairJobPolicy` enforce this. Add other repairs.* permissions only when their feature ships (update-status, diagnose, record-parts, view-device-credentials, release...).
   Photos live on the private `local` disk under `repairs/{org}/{job}`, re-encoded to PNG, served by `repairs.photos.show` after a policy check. Customers are organization-wide (no branch_id). `CustomerService` creates them and finds duplicate phones. Intake should reuse it for quick-add. When adding a permission, roles in the dev DB need it granted by hand (the seeder only gives defaults to new roles).
2. Frontend checks use `npm run check` (vite-plus), not ESLint. Use `export PATH="/opt/homebrew/opt/node@24/bin:$PATH"`.
3. Never run `migrate:fresh --env=testing`. There is no `.env.testing`, so it wipes the dev DB `eranon`. Tests use `eranon_test` through phpunit.xml. Restore dev data with `php artisan migrate:fresh --seed`.
4. Deferred foreign keys: `repair_jobs.transaction_id`, `repair_parts.transaction_item_id` and `inventory_movement_id`, `products.supplier_id`. Add them in 4a and 4b.
5. `repair_statuses` rows are not seeded yet. The `RepairStatus` enum is the source of codes, labels and colors. Seed rows in 3.14 or 3.7.
6. Catalog routes use `can:` middleware (products.* and services.*), not policies. Cost prices need `products.view-cost` to be seen and `products.set-cost` to be changed (Owner and Super Admin only by default). Categories, services and packages are deactivated, never deleted. Device brands and models are managed at `/catalog/devices`. `products.supplier_id` has no UI until 4a.
7. `DocumentNumberService::next()` locks the branch (or organization) row, then the sequence row. Call it inside the caller's DB transaction. Concurrency suite lives in `tests/Concurrency`.

## Open items / blockers

- **`composer require` and `composer show` crash (exit 139, segfault) on PHP 8.5.0 with Composer 2.9.2** since session 3. Scripts such as `composer ci:check` still work. Package installs planned for later phases (maatwebsite/excel, dompdf) are blocked until this is fixed: try `brew upgrade php composer`, or run Composer with another PHP version.
- Long chained shell commands sometimes hang in this session (seen 3 times). Run test and seed commands on their own with `timeout`.
- `composer ci:check` sometimes hangs (Composer instability on this PHP). Run the steps directly: `vendor/bin/pint --parallel --test`, `vendor/bin/phpstan analyse --memory-limit=1G`, `npm run check`, `npm run types:check`, `vendor/bin/pest` (about 45 s).
- Test data note: do not assert on random factory or hash values (flakes found in 3.12). Use fixed values.
