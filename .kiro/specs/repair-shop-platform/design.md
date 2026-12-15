# Design: Multi-Branch Cellphone Repair Shop Management System

This file summarizes the design and points to the detailed documents to avoid duplicating them.

| Topic                                                         | Document                       |
| ------------------------------------------------------------- | ------------------------------ |
| Architecture, stack, tenancy, domain designs, security, risks | `docs/01-architecture.md`      |
| ERD and complete table structure                              | `docs/02-erd-and-schema.md`    |
| Roles and permission matrix                                   | `docs/03-roles-permissions.md` |
| Navigation and screens                                        | `docs/04-navigation.md`        |
| Module specifications and business rules                      | `docs/05-module-specs.md`      |
| Roadmap and testing plan                                      | `docs/06-roadmap.md`           |
| Decisions and open questions                                  | `docs/decisions.md`            |

## Design summary

- **Stack:** Laravel 13, Vue 3 + TypeScript, Inertia 3, Tailwind 4, Lucide, Chart.js, MySQL 8+, Spatie Permission, Sanctum (future API), Pest.
- **Layers:** thin controllers, FormRequests, Policies, Actions/Services holding all rules and DB transactions, Eloquent models with organization and branch global scopes, Resources for JSON shape.
- **Tenancy:** `organization_id` on every tenant table, `branch_id` on branch-level data, `branch_user` pivot for access, 404 on foreign-branch records.
- **Ledgers:** `inventory_movements`, `cash_movements`, `repair_status_histories`, `audit_logs`, `login_histories` are append-only (service layer and MySQL triggers). Stock and drawer totals are derived caches protected by row locks and reconcile commands.
- **Documents:** numbering through `document_sequences` with row locks. Snapshots of business, branch, item name, price and cost at transaction time.
- **Repair billing:** each repair job owns one transaction. Parts and labor become lines. Payments, down payments and refunds use the same payment trail as POS.
- **Security:** encrypted device passcode with gated, audited reveal. Re-authentication for void and refund. Throttled login, hashed chained audit, private uploads.
- **Reporting:** one query class per report feeds screen, print, Excel and PDF. Dashboards use indexed aggregates over real data.

## Key sequences

1. **Sale:** validate cart → lock stock rows → check negatives → create transaction, lines (snapshots) → `InventoryService::move` per product → record payments (+ cash movement if cash) → commit → audit and receipt.
2. **Repair status change:** lock job → verify transition and permission → write history → side effects (warranty and billing finalization on release) → commit → notify.
3. **Transfer:** request → approve → release (source out, movements) → receive (destination in, movements, discrepancy flag) → complete.
4. **Drawer close:** lock drawer → sum movements → store expected, counted and variance → status closed → notify manager.

## Error handling

Domain exceptions (`InsufficientStockException`, `InvalidStatusTransition`, `DrawerNotOpen`, `AuthorizationRequired`) map to validation-style Inertia errors with user-readable messages. Unexpected errors roll back the DB transaction and log with a correlation ID.

## Testing strategy

See `docs/06-roadmap.md`. Pest on MySQL. Critical suites: pos, inventory ledger, transfers, repairs workflow, cash drawer, isolation, permissions, concurrency, security.
