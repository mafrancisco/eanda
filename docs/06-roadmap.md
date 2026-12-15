# G. Development Roadmap and Implementation Checklist

The working checklist lives in `.kiro/specs/repair-shop-platform/tasks.md` so there is a single place to tick off work. This file gives the phase view, dependencies and exit criteria.

## Phase overview

| Phase | Scope                                                                                                                                             | Depends on | Exit criteria                                                                                                                     |
| ----- | ------------------------------------------------------------------------------------------------------------------------------------------------- | ---------- | --------------------------------------------------------------------------------------------------------------------------------- |
| 1     | Architecture and planning (this document set)                                                                                                     | none       | You approve the plan and answer the open questions.                                                                               |
| 2     | Foundation: Laravel 13 install, MySQL, Inertia/Vue, auth, organization, branches, users, roles, settings, audit and login history, UI shell       | 1          | Login works for seeded roles. Branch scoping and isolation tests pass. Settings drive the layout and print header.                |
| 3     | Customers, catalog (products, categories, services), repair intake, status workflow, diagnosis, technician assignment, warranty, repair printouts | 2          | A repair can go Received → Released (without payments yet), with history, photos, and printable orders.                           |
| 4     | Inventory ledger, stock ops, transfers, suppliers and PO, POS, payments, receipts, cash drawer, expenses                                          | 3          | Stock and cash reconcile to ledgers after concurrency tests. Repair parts deduct stock. Repair billing runs through POS payments. |
| 5     | Central and branch dashboards, reports with print, Excel and PDF, notification center and scheduled jobs                                          | 4          | Dashboard numbers match report totals on seeded data.                                                                             |
| 6     | QA: functional, integrity, permissions, cross-branch isolation, concurrency, security, responsive                                                 | 5          | All suites green. Security checklist signed off.                                                                                  |
| 7     | Deployment: production config, HTTPS, queue worker, scheduler, backups, docs                                                                      | 6          | Restore drill succeeds. Deployment guide verified on a clean server.                                                              |

Phase 4 is split into two reviewable drops: **4a** inventory, suppliers, purchasing. **4b** POS, payments, cash. Repair parts need 4a, and repair billing needs 4b, so repair completion with money is finalized at the end of 4b.

Each phase ends with a report: completed features, files changed, tests run, remaining tasks.

## Dependency order inside the system

Organization → Branches → Users/Roles → Settings → Numbering → Customers/Catalog → Inventory ledger → Repairs (parts) → Transactions/Payments → Cash → Dashboards/Reports.

## Testing plan (summary)

- Unit: Money, numbering, status transition map, moving-average cost, tax and discount math.
- Feature: every action per role (allowed and forbidden), validation, workflows.
- Integrity: ledger vs stock reconciliation, drawer expected cash vs movements, transaction totals vs lines and payments, append-only triggers.
- Isolation: for each branch-scoped route, cross-branch access returns 404, lists exclude foreign rows, reports exclude foreign rows.
- Concurrency: simultaneous sales on the same stock row, simultaneous number issuance, two cashiers opening the same drawer.
- Security: throttling, CSRF, upload rejection, passcode reveal gating, SQL injection probes on search and filters.
- UI: responsive checks at 360, 768, 1280 px, dark mode, print previews at 58 mm, 80 mm and A4.

## Definition of done (every task)

Migration and factory present, policy and permission enforced, FormRequest validation, service-level DB transaction where money or stock changes, audit event for sensitive actions, Pest tests, UI with empty/loading/error states, no placeholder buttons, checklist ticked, decisions documented in `docs/decisions.md`.
