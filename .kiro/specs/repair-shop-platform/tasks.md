# Implementation Checklist

Legend: `[ ]` open, `[x]` done. Requirement IDs refer to `requirements.md`. Each phase ends with a report (features, files, tests, remaining).

## Phase 1: Architecture and planning

- [x] 1.1 Inspect project directory and toolchain
- [x] 1.2 Architecture document (`docs/01-architecture.md`)
- [x] 1.3 ERD and table structure (`docs/02-erd-and-schema.md`)
- [x] 1.4 Roles and permission matrix (`docs/03-roles-permissions.md`)
- [x] 1.5 Navigation and menu (`docs/04-navigation.md`)
- [x] 1.6 Module specifications (`docs/05-module-specs.md`)
- [x] 1.7 Roadmap (`docs/06-roadmap.md`) and decisions (`docs/decisions.md`)
- [x] 1.8 Kiro specs (requirements, design, tasks)
- [x] 1.9 Owner review: plan approved. Defaults in `docs/decisions.md` apply to open questions.
- [x] 1.10 `memory.md` created for context retrieval (update every session and phase)

## Phase 2: Core foundation (R1, R2, R3, R15, R16, R17)

- [x] 2.1 Switch to an LTS Node, `git init`, `.gitignore`, `.editorconfig`
- [x] 2.2 Install Laravel 13 with Vue/Inertia starter kit, TypeScript, Tailwind 4, Lucide
- [x] 2.3 Configure MySQL (dev and test databases), `.env.example`, utf8mb4
- [x] 2.4 Install Pest, Larastan, Pint, ESLint, vue-tsc, CI workflow
- [x] 2.5 Install Spatie Permission, Sanctum. Verify each package on Laravel 13 and PHP 8.5
- [x] 2.6 Migrations: organizations, branches, settings, users changes, branch_user, document_sequences, login_histories, audit_logs, permission tables
- [x] 2.7 Append-only triggers and hash-chain `AuditLogger` plus `audit:verify`
- [x] 2.8 `BelongsToOrganization`, `BelongsToBranch` scopes, `BranchContext`, `SetCurrentBranch` middleware
- [x] 2.9 Username login, throttling, inactive-user block, session timeout, login history, forced password change
- [x] 2.10 Roles and permissions seeder (matrix from docs/03), policies
- [x] 2.11 Organization profile and settings UI (logo upload, receipt, tax, discount, hours), `Settings` service
- [x] 2.12 Branch CRUD, activation rules, branch settings
- [x] 2.13 User management: CRUD, activate, deactivate, reset password, branch assignment
- [x] 2.14 Roles and permission editor
- [x] 2.15 Audit trail and login history viewers
- [x] 2.16 App shell: sidebar from permissions, branch switcher, dark mode, toasts, confirm dialog, DataTable, empty and loading states
- [x] 2.17 Foundation demo seeder (organization, 3 branches, users per role)
- [x] 2.18 Tests: auth, throttling, permissions per role, branch isolation, audit chain, settings snapshot basics
- [x] 2.19 Phase 2 report

## Phase 3: Core business operations (R4, R5, R6, R11)

- [x] 3.1 Migrations and factories: customers, device brands and models, devices, product categories, products, compatibilities, service categories, services, packages, repair tables, warranties
- [x] 3.2 `DocumentNumberService` with concurrency test
- [x] 3.3 Customer module: CRUD, search, duplicate warning, profile with history tabs
- [x] 3.4 Product catalog and categories (stock is Phase 4)
- [x] 3.5 Service catalog and packages
- [x] 3.6 Repair intake (customer quick-add, device, photos, passcode encryption)
- [x] 3.7 Status transition map, `ChangeRepairStatus` action, history, role limits
- [x] 3.8 Technician assignment, My Jobs board, job board filters and search
- [x] 3.9 Diagnosis, procedure notes, customer approval, labor and additional charges
- [x] 3.10 Passcode reveal gating and audit
- [x] 3.11 Warranty creation on release, lookup page, claim job creation
- [x] 3.12 Printables: service order, claim stub (58 mm, 80 mm, A4) using snapshots
- [x] 3.13 Repair notifications (assigned, status, ready) via notification center skeleton
- [x] 3.14 Demo seeder: customers, devices, repairs in all statuses
- [x] 3.15 Tests: workflow transitions, permissions, isolation, uploads, numbering
- [x] 3.16 Phase 3 report (`docs/reports/phase-3.md`)

## Phase 4a: Inventory and purchasing (R9, R10)

- [x] 4a.1 Migrations: stocks, movements, adjustments, transfers, counts, suppliers, supplier_products, POs, receipts, supplier payments
- [x] 4a.2 `InventoryService` (move, locks, negative rule, average cost) and `inventory:reconcile`
- [x] 4a.3 Stock overview, movement history, valuation views
- [x] 4a.4 Receiving, issuance, damaged, returns
- [x] 4a.5 Adjustments with approval workflow
- [x] 4a.6 Transfers (request, approve, release, receive, discrepancy)
- [x] 4a.7 Physical count workflow
- [x] 4a.8 Suppliers and supplier catalog
- [x] 4a.9 Purchase orders, receiving into branch stock, supplier payments
- [x] 4a.10 Connect repair parts to inventory (deduct and reverse)
- [x] 4a.11 Low-stock notifications and scheduler
- [x] 4a.12 Tests: ledger equals stock, concurrency, negative blocking, transfer flow, receiving, isolation
- [x] 4a.13 Phase 4a report

## Phase 4b: POS, payments, cash (R7, R8)

- [x] 4b.1 Migrations: transactions, items, payment methods, payments, refunds, voids, discount rules, tax rates, cash drawers, cash movements, expense categories, expenses
- [x] 4b.2 `TransactionService`, `Money`, tax and discount calculators
- [x] 4b.3 POS screen: search, barcode, cart, customer, discounts, authorization dialog
- [x] 4b.4 Payments: partial and multi-method, change, references
- [x] 4b.5 Repair billing through the linked transaction (down payment, balance, release rule)
- [x] 4b.6 Receipts and invoices (58, 80, A4), reprint logging, snapshots
- [x] 4b.7 Void and refund with re-authentication and reversing records
- [x] 4b.8 Cash drawer open and close, movements, expenses, reconciliation
- [x] 4b.9 Outstanding balances view and later payments
- [x] 4b.10 Hardware check: thermal printing and barcode scanner
- [x] 4b.11 Tests: totals, payments, void and refund, drawer, concurrency, isolation, repair release
- [ ] 4b.12 Phase 4b report

## Phase 5: Central administration (R12, R13, R14)

- [ ] 5.1 Reporting infrastructure: filter object, query classes, branch narrowing
- [ ] 5.2 Central dashboard KPIs, charts, filters
- [ ] 5.3 Branch overview table and branch dashboards
- [ ] 5.4 Role-specific dashboards (cashier, technician, inventory, manager)
- [ ] 5.5 Financial reports (10)
- [ ] 5.6 Repair reports (7)
- [ ] 5.7 Inventory reports (6 plus fast and slow movers)
- [ ] 5.8 Print, Excel and PDF export (queued for large sets)
- [ ] 5.9 Notification center UI, preferences, warranty and reconciliation reminders
- [ ] 5.10 Full-volume demo seeder (3 months of data via services)
- [ ] 5.11 Tests: dashboard figures equal report totals, filters, isolation, exports
- [ ] 5.12 Phase 5 report

## Phase 6: Quality assurance

- [ ] 6.1 Functional test sweep of all modules
- [ ] 6.2 Database integrity tests and reconcile commands on seeded data
- [ ] 6.3 Role and permission matrix test (generated from docs/03)
- [ ] 6.4 Cross-branch isolation suite over every route
- [ ] 6.5 Transaction integrity and concurrency tests
- [ ] 6.6 Inventory accuracy audit
- [ ] 6.7 Security review (OWASP ASVS checklist, throttling, uploads, headers, injection probes)
- [ ] 6.8 Responsive, dark mode and print testing
- [ ] 6.9 Performance check with large data volume
- [ ] 6.10 Phase 6 report

## Phase 7: Deployment

- [ ] 7.1 Production `.env` template and config caching
- [ ] 7.2 Migration and seed strategy for production (no demo data)
- [ ] 7.3 Storage disks and permissions
- [ ] 7.4 HTTPS, security headers, trusted proxies
- [ ] 7.5 Queue worker and scheduler (supervisor/systemd, cron)
- [~] 7.6 Backups with spatie/laravel-backup, restore drill (done with a shell script instead: nightly local backup and restore drill. Still to do: copy off the server. See docs/operations/backups.md)
- [ ] 7.7 Deployment guide, operations runbook, owner user guide
- [ ] 7.8 Phase 7 report
