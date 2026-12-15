# Requirements: Multi-Branch Cellphone Repair Shop Management System

Format: user story plus testable acceptance criteria (EARS). "The system" is the Laravel/Vue application. Details live in `docs/05-module-specs.md`. IDs are stable and referenced by `tasks.md`.

## R1. Organization and settings

Story: As an owner, I configure business identity once so every document and screen uses it.

1. The system shall store name, logo, address, contact, email, website, registration info, currency (default PHP), timezone (default Asia/Manila), operating hours, receipt header/footer, default warranty, and tax and discount settings.
2. When a receipt, invoice, report or printable document is generated, the system shall render the configured business information and logo.
3. When a transaction or repair job is created, the system shall store a snapshot of the business and branch details, and later renders of that document shall use the snapshot.
4. The system shall contain no hardcoded business name, logo, branch name, price or statistic.

## R2. Branch management

1. The system shall allow authorized users to add, edit, activate and deactivate branches with unique codes, address, contacts, manager and operating hours.
2. If a branch has open repairs, open drawers, in-transit transfers or open purchase orders, then the system shall refuse deactivation.
3. The system shall keep inventory, transactions, cash, expenses and staff assignments separate per branch, and expose consolidated views to users with all-branch access.

## R3. Users, roles, access

1. The system shall provide the roles Super Administrator, Business Owner/Administrator, Branch Manager, Cashier, Technician and Inventory Staff with the default permissions in `docs/03-roles-permissions.md`.
2. Each employee shall have a unique username and password and one or more branch assignments.
3. When a user requests a record from a branch they are not assigned to, the system shall respond 404 and not reveal the record.
4. The system shall allow authorized users to activate, deactivate and reset accounts. When an account is deactivated, the system shall end its sessions.
5. The system shall record every login attempt (success, failure, lockout, logout) with IP and user agent.
6. The system shall record sensitive actions in an append-only, hash-chained audit trail.
7. If login fails 5 times within a minute for the same username and IP, then the system shall throttle further attempts.
8. The system shall enforce every restriction on the backend regardless of frontend state.

## R4. Customers

1. The system shall register customers with code, name, phone, email, address and notes, and search by name or phone.
2. The system shall show a customer's transactions, repairs and warranties, and flag repeat customers.
3. When a new customer's normalized phone matches an existing one, the system shall warn before saving.

## R5. Repair jobs

1. When a repair is registered, the system shall issue a unique tracking number and capture customer, device, condition, accessories, problem, damage, optional passcode, receiving staff, technician, branch, ETA, diagnosis, estimate, down payment and balance.
2. The system shall support the ten statuses and only allow transitions defined in the workflow, subject to role permission.
3. When status changes, the system shall write a history row with previous status, new status, user, time and remarks, and shall reject a change with no remarks where remarks are required.
4. The system shall store the device passcode encrypted, show it only to users with the permission, audit each reveal, and clear it when the job is released or cancelled.
5. The system shall record diagnoses, procedures, parts, labor, additional charges and up to 10 photos per job.
6. When a technician records a spare part, the system shall deduct the branch stock in the same database transaction and fail if stock is insufficient unless negative stock is authorized.
7. The system shall print a service order and a claim stub.
8. The system shall search jobs by tracking number, customer name or phone, and IMEI/serial.
9. When a job is released with an unpaid balance, the system shall block it unless a user with override permission supplies a reason.
10. The system shall present notification hooks for SMS and email as future channel interfaces.

## R6. Warranty

1. When a repair is released, the system shall create a warranty with start, end, coverage and conditions from configured defaults.
2. The system shall provide a lookup by IMEI, serial, tracking number or phone that returns Covered, Expired, Voided or None.
3. A warranty claim shall create a new repair job linked to the original job.
4. The system shall notify users before warranties expire.

## R7. POS and transactions

1. The system shall support repair, parts sale, accessories sale, service, package and miscellaneous transactions.
2. The system shall search products and services by name, SKU, code or barcode, and accept barcode scanner input.
3. The system shall calculate subtotal, discount, tax and total, and track paid and balance.
4. The system shall accept partial and full payments in configurable payment methods (cash, GCash, Maya, bank transfer, other).
5. Every transaction shall have a unique number, a cashier and a branch. Every payment shall be traceable to a transaction, method, user and time.
6. If a discount exceeds the user's limit, then the system shall require manager authorization.
7. When a transaction is voided or refunded, the system shall require authorization and a reason, retain the original records, and create reversing records for payments and stock.
8. The system shall print receipts and mark reprints.
9. When items are sold, the system shall deduct stock in the same database transaction as the sale.

## R8. Cash management

1. The system shall record drawer opening balance, cash-in, cash-out, cash sales, non-cash payments and cash expenses as immutable movements.
2. When a drawer is closed, the system shall compute expected cash, record counted cash, and store the variance.
3. If a cashier has no open drawer, then the system shall refuse cash payments from that cashier.
4. The system shall support manager reconciliation and notify about unreconciled drawers.

## R9. Inventory

1. The system shall keep one organization-wide product catalog with all required product fields and branch-specific stock.
2. The system shall support receiving, issuing, adjusting (with approval), damaged, returned items, transfers, and physical counts through a single inventory service.
3. Every stock change shall create an append-only movement referencing a source document, with signed quantity, balance after and unit cost.
4. If a movement would make stock negative, then the system shall reject it unless negative stock is enabled and the user is authorized.
5. The transfer workflow shall be request, approve, release, receive, with history, and shall move stock only on release and receive.
6. When stock falls to or below the reorder level, the system shall notify the relevant users once until restocked.
7. The system shall produce the nine inventory reports and the valuation using moving average cost.

## R10. Suppliers and purchasing

1. The system shall manage suppliers, their product catalog, purchase orders, receipts, supplier payments and purchase history.
2. When a purchase receipt is posted, the system shall update the receiving branch's stock and average cost in one database transaction.
3. The system shall block receiving more than ordered unless a setting allows it.

## R11. Service catalog

1. The system shall let authorized users create and edit services (code, name, description, price, duration, technician, warranty, active) without code changes.
2. Inactive services shall be unavailable for new lines and remain on old records.

## R12. Central and branch dashboards

1. The system shall display the ten KPI cards and nine analytics views from database aggregates only.
2. The system shall provide a branch overview table with the nine required columns and drill-down to a branch dashboard.
3. The system shall provide the six filters, validate them server-side and limit them to the user's authorized branches.
4. The system shall show a role-appropriate dashboard to each role.

## R13. Reports

1. The system shall provide the listed financial, repair and inventory reports with filters, print view, Excel export and PDF export.
2. Financial reports shall separate gross sales, discounts, refunds, expenses and net collections, and shall calculate profit from recorded costs.
3. If cost data is missing, the report shall flag it and not assume zero.

## R14. Notifications

1. The system shall deliver in-app notifications for the eight listed event types, list them with read state, and allow per-role and per-branch preferences.

## R15. Settings and customization

1. The system shall provide settings for every item in section 14 of the brief, with changes taking effect without redeploying.

## R16. UI/UX

1. The interface shall be responsive, support light and dark mode, and include searchable server-side data tables, confirmation dialogs, toast notifications, loading indicators and empty states.
2. The system shall provide a role-specific landing dashboard.
3. No visible button or menu item shall be nonfunctional in a completed module.

## R17. Data integrity and security

1. The system shall use database transactions for payments, stock changes, transfers, repair completion and cash operations.
2. The system shall use foreign keys, unique constraints and indexes as defined in the schema, and soft delete where specified.
3. The system shall provide CSRF protection, input validation, password hashing, secure uploads (validated, re-encoded, private storage), session management and backup procedures.
4. Cancelled, voided and refunded records shall remain visible in history.

## R18. Delivery quality

1. The repository shall include migrations, factories, seeders with realistic demo data (created through the same services as production), and automated tests for each critical workflow, cross-branch isolation and concurrency on stock and numbering.
2. Technical decisions shall be documented in `docs/decisions.md`, and the task checklist shall be updated as work completes.
