# B. Entity Relationship Diagram and C. Database Table Structure

## B. ERD (by domain, Mermaid)

### B1. Tenancy, users, access

```mermaid
erDiagram
  organizations ||--o{ branches : has
  organizations ||--o{ users : employs
  branches ||--o{ branch_user : ""
  users ||--o{ branch_user : ""
  users ||--o{ login_histories : logs
  users ||--o{ audit_logs : acts
  users }o--o{ roles : "model_has_roles"
  roles }o--o{ permissions : "role_has_permissions"
  organizations ||--o{ organization_settings : configures
  branches ||--o{ branch_settings : configures
  branches ||--o| users : "manager_id"
  users ||--o{ notification_preferences : sets
```

### B2. Customers and repairs

```mermaid
erDiagram
  customers ||--o{ devices : owns
  customers ||--o{ repair_jobs : requests
  devices ||--o{ repair_jobs : "subject of"
  branches ||--o{ repair_jobs : receives
  users ||--o{ repair_jobs : "receiver / technician"
  repair_jobs ||--o{ repair_status_histories : tracks
  repair_jobs ||--o{ repair_diagnoses : has
  repair_jobs ||--o{ repair_parts : consumes
  repair_jobs ||--o{ repair_labor : charges
  repair_jobs ||--o{ repair_photos : attaches
  repair_jobs ||--o| repair_warranties : grants
  repair_warranties }o--o| repair_jobs : "original_repair_job_id"
  repair_jobs ||--|| transactions : "billed by"
  products ||--o{ repair_parts : used_as
  services ||--o{ repair_labor : performed_as
  repair_statuses ||--o{ repair_status_histories : "new/previous"
```

### B3. Sales, payments, cash

```mermaid
erDiagram
  branches ||--o{ transactions : records
  customers ||--o{ transactions : buys
  users ||--o{ transactions : "cashier"
  transactions ||--|{ transaction_items : contains
  transactions ||--o{ payments : "paid by"
  payment_methods ||--o{ payments : via
  transactions ||--o{ transaction_voids : "voided by"
  payments ||--o{ refunds : "refunded by"
  cash_drawers ||--o{ cash_movements : ledger
  payments ||--o| cash_movements : "cash payment"
  expenses ||--o| cash_movements : "cash expense"
  expense_categories ||--o{ expenses : classifies
  branches ||--o{ cash_drawers : has
  transaction_items }o--o| products : sells
  transaction_items }o--o| services : sells
  discount_rules ||--o{ transactions : applied
```

### B4. Inventory and purchasing

```mermaid
erDiagram
  product_categories ||--o{ products : groups
  device_brands ||--o{ device_models : has
  products }o--o{ device_models : "product_compatibilities"
  suppliers ||--o{ products : "default supplier"
  suppliers ||--o{ supplier_products : catalog
  products ||--o{ supplier_products : ""
  branches ||--o{ inventory_stocks : holds
  products ||--o{ inventory_stocks : "stocked as"
  inventory_stocks ||--o{ inventory_movements : "ledger"
  inventory_movements }o--|| movement_references : "polymorphic reference"
  suppliers ||--o{ purchase_orders : receives
  purchase_orders ||--|{ purchase_order_items : lists
  purchase_orders ||--o{ purchase_receipts : "received by"
  purchase_receipts ||--|{ purchase_receipt_items : lists
  purchase_orders ||--o{ supplier_payments : "paid by"
  branches ||--o{ inventory_transfers : "from / to"
  inventory_transfers ||--|{ inventory_transfer_items : lists
  branches ||--o{ inventory_adjustments : records
  inventory_adjustments ||--|{ inventory_adjustment_items : lists
  branches ||--o{ stock_counts : performs
  stock_counts ||--|{ stock_count_items : lists
  service_categories ||--o{ services : groups
```

`movement_references` is not a table. It stands for the polymorphic `reference_type/reference_id` pair that points to one of: `purchase_receipts`, `inventory_transfers`, `inventory_adjustments`, `stock_counts`, `repair_parts`, `transaction_items`, `refunds`.

---

## C. Table Structure

### Conventions

- PK `id` BIGINT UNSIGNED AUTO_INCREMENT. FKs are BIGINT UNSIGNED with `ON UPDATE CASCADE`. Delete behavior is `RESTRICT` unless stated.
- `org` = `organization_id` NOT NULL FK, indexed, first column of composite indexes. `branch` = `branch_id` NOT NULL FK.
- `ts` = `created_at`, `updated_at`. `sd` = `deleted_at` (soft delete).
- Money: DECIMAL(14,2). Quantity: INT (signed in ledger). Rates: DECIMAL(7,4).
- Enums are VARCHAR with a PHP backed enum, so adding values needs no ALTER.
- "Append-only" tables get MySQL triggers blocking UPDATE and DELETE.
- `snap` = JSON snapshot column.

### 1. Tenancy and settings

| Table                 | Columns                                                                                                                                                                            | Keys / notes                                                                                                                                                                     |
| --------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| organizations         | id, name, legal_name, logo_path, address, phone, email, website, registration_info (JSON: TIN, DTI/SEC, permit), currency CHAR(3)='PHP', timezone='Asia/Manila', is_active, ts, sd | Row per business.                                                                                                                                                                |
| organization_settings | id, org, group, key, value JSON, ts                                                                                                                                                | UNIQUE(org, group, key). Holds receipt header/footer, operating hours, default warranty days, tax and discount defaults, receipt/invoice design, numbering formats, preferences. |
| branches              | id, org, code VARCHAR(10), name, address, phone, email, manager_id NULL→users, operating_hours JSON, is_active, ts, sd                                                             | UNIQUE(org, code). INDEX(org, is_active).                                                                                                                                        |
| branch_settings       | id, org, branch, key, value JSON, ts                                                                                                                                               | UNIQUE(branch, key). Overrides: receipt footer, `allow_negative_stock`, low-stock threshold behavior.                                                                            |
| document_sequences    | id, org, branch NULL, type, period_key, last_number                                                                                                                                | UNIQUE(org, branch, type, period_key).                                                                                                                                           |

### 2. Users and access

| Table                                                                            | Columns                                                                                                                                                                                   | Keys / notes                                                                                                  |
| -------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------- |
| users                                                                            | id, org, name, username, email NULL, phone, password, is_active, must_change_password, last_login_at, last_login_ip, default_branch_id NULL, remember_token, ts, sd                       | UNIQUE(org, username), UNIQUE(email) where not null. Username unique per org.                                 |
| branch_user                                                                      | id, user_id, branch_id, is_primary, assigned_at                                                                                                                                           | UNIQUE(user_id, branch_id).                                                                                   |
| roles, permissions, model_has_roles, model_has_permissions, role_has_permissions | Spatie standard                                                                                                                                                                           | `roles.organization_id` NULL for system roles is not used (Teams off).                                        |
| login_histories                                                                  | id, org, user_id NULL, username_attempted, status (success/failed/locked/logout), ip, user_agent, created_at                                                                              | INDEX(user_id, created_at). Append-only.                                                                      |
| audit_logs                                                                       | id, org, branch NULL, user_id NULL, event, auditable_type, auditable_id, old_values JSON, new_values JSON, reason NULL, ip, user_agent, prev_hash CHAR(64), row_hash CHAR(64), created_at | INDEX(org, branch, created_at), INDEX(auditable_type, auditable_id), INDEX(event). Append-only, hash chained. |
| notifications                                                                    | Laravel standard (uuid id, type, notifiable, data JSON, read_at, ts) plus `organization_id`, `branch_id` NULL inside `data` and as indexed columns                                        | INDEX(notifiable_id, read_at).                                                                                |
| notification_preferences                                                         | id, org, user_id, branch_id NULL, type, channel, enabled                                                                                                                                  | UNIQUE(user_id, branch_id, type, channel).                                                                    |

### 3. Customers and devices

| Table         | Columns                                                                                                                       | Keys / notes                                                                                                                                                             |
| ------------- | ----------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| customers     | id, org, customer_code, full_name, phone, phone_normalized, email NULL, address NULL, notes NULL, created_by, ts, sd          | UNIQUE(org, customer_code). INDEX(org, phone_normalized), INDEX(org, full_name). FULLTEXT(full_name). Repeat-customer flag is derived from the repair/transaction count. |
| device_brands | id, org, name, ts                                                                                                             | UNIQUE(org, name).                                                                                                                                                       |
| device_models | id, org, brand_id, name, ts                                                                                                   | UNIQUE(brand_id, name).                                                                                                                                                  |
| devices       | id, org, customer_id, brand_id NULL, model_id NULL, brand_text, model_text, imei NULL, serial_number NULL, color NULL, ts, sd | INDEX(org, imei), INDEX(customer_id). IMEI not unique, since a device can return many times and entry errors happen.                                                     |

### 4. Repairs

| Table                   | Columns                                                                                                                                                                                                                                                                                                                                                                                                                                                                  | Keys / notes                                                                                                                                                                        |
| ----------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| repair_statuses         | id, org, code, label, color, sort_order, is_terminal, is_active                                                                                                                                                                                                                                                                                                                                                                                                          | UNIQUE(org, code). Codes map to the `RepairStatus` enum. Labels/colors editable.                                                                                                    |
| repair_jobs             | id, org, branch, tracking_number, customer_id, device_id, transaction_id NULL, received_by, technician_id NULL, status_code, received_at, estimated_completion_at NULL, completed_at NULL, released_at NULL, reported_problem, device_condition, physical_damage NULL, accessories_received NULL, device_passcode (encrypted) NULL, initial_diagnosis NULL, estimated_cost, down_payment, balance, warranty_days, priority, customer_snap snap, branch_snap snap, ts, sd | UNIQUE(org, tracking_number). INDEX(org, branch, status_code, received_at), INDEX(technician_id, status_code), INDEX(device_id). `down_payment`/`balance` are cached from payments. |
| repair_status_histories | id, org, branch, repair_job_id, previous_status, new_status, changed_by, remarks NULL, created_at                                                                                                                                                                                                                                                                                                                                                                        | INDEX(repair_job_id, created_at). Append-only.                                                                                                                                      |
| repair_diagnoses        | id, org, branch, repair_job_id, technician_id, diagnosis, procedure_notes NULL, recommended_action NULL, estimated_cost NULL, customer_approved_at NULL, approval_note NULL, ts                                                                                                                                                                                                                                                                                          | INDEX(repair_job_id).                                                                                                                                                               |
| repair_parts            | id, org, branch, repair_job_id, product_id, quantity, unit_cost, unit_price, transaction_item_id NULL, status (consumed/reversed), inventory_movement_id, recorded_by, reversed_by NULL, reversal_reason NULL, ts                                                                                                                                                                                                                                                        | INDEX(repair_job_id), INDEX(product_id).                                                                                                                                            |
| repair_labor            | id, org, branch, repair_job_id, service_id NULL, description, amount, kind (labor/additional), technician_id NULL, transaction_item_id NULL, ts                                                                                                                                                                                                                                                                                                                          | INDEX(repair_job_id).                                                                                                                                                               |
| repair_photos           | id, org, branch, repair_job_id, path, original_name, mime, size, caption NULL, stage (intake/progress/completed), uploaded_by, ts                                                                                                                                                                                                                                                                                                                                        | Private disk.                                                                                                                                                                       |
| repair_warranties       | id, org, branch, repair_job_id, original_repair_job_id NULL, device_id, start_date, end_date, coverage, conditions, status (active/expired/voided/claimed), voided_reason NULL, ts                                                                                                                                                                                                                                                                                       | INDEX(device_id, end_date), INDEX(org, end_date). Warranty lookup uses device IMEI or tracking number. A warranty-claim repair job points back through `original_repair_job_id`.    |

### 5. Catalog: products and services

| Table                                   | Columns                                                                                                                                                                                                                                     | Keys / notes                                                                                                                                   |
| --------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| product_categories                      | id, org, parent_id NULL, name, is_active, ts, sd                                                                                                                                                                                            | UNIQUE(org, parent_id, name).                                                                                                                  |
| products                                | id, org, sku, barcode NULL, name, category_id, brand NULL, description NULL, cost_price, selling_price, reorder_level, unit, image_path NULL, supplier_id NULL, is_serialized=false, is_service_part (usable in repairs), is_active, ts, sd | UNIQUE(org, sku), UNIQUE(org, barcode). INDEX(org, name). FULLTEXT(name). Prices here are defaults. Actual cost comes from stock average cost. |
| product_compatibilities                 | product_id, device_model_id                                                                                                                                                                                                                 | PK(product_id, device_model_id).                                                                                                               |
| service_categories                      | id, org, name, is_active, ts, sd                                                                                                                                                                                                            | UNIQUE(org, name).                                                                                                                             |
| services                                | id, org, code, name, category_id NULL, description NULL, standard_price, estimated_minutes NULL, default_technician_id NULL, warranty_days NULL, is_active, ts, sd                                                                          | UNIQUE(org, code).                                                                                                                             |
| service_packages, service_package_items | package: id, org, code, name, price, is_active. items: package_id, service_id NULL, product_id NULL, quantity                                                                                                                               | Bundles for "Service Packages" transaction type.                                                                                               |
| suppliers                               | id, org, code, name, contact_person, phone, email, address, payment_terms, notes, is_active, ts, sd                                                                                                                                         | UNIQUE(org, code).                                                                                                                             |
| supplier_products                       | id, supplier_id, product_id, supplier_sku NULL, last_cost, lead_time_days NULL                                                                                                                                                              | UNIQUE(supplier_id, product_id).                                                                                                               |

### 6. Inventory

| Table                      | Columns                                                                                                                                                                                            | Keys / notes                                                                                                                                                                                                                                                                                                 |
| -------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| inventory_stocks           | id, org, branch, product_id, quantity_on_hand, quantity_reserved=0, average_cost, last_movement_at, ts                                                                                             | UNIQUE(branch, product_id). CHECK(quantity_on_hand >= 0) unless negative stock is enabled, enforced in the service (MySQL CHECK cannot read settings).                                                                                                                                                       |
| inventory_movements        | id, org, branch, product_id, movement_type, quantity (signed), balance_after, unit_cost, total_cost, reference_type, reference_id (both NOT NULL), notes NULL, created_by, created_at              | INDEX(branch, product_id, created_at), INDEX(reference_type, reference_id), INDEX(movement_type). Append-only. Types: `purchase_receipt, sale, repair_consumption, repair_reversal, transfer_out, transfer_in, adjustment_gain, adjustment_loss, damaged, return_in, return_out, count_adjustment, opening`. |
| inventory_adjustments      | id, org, branch, adjustment_number, reason (damaged/lost/found/correction/return), status (pending/approved/rejected), requested_by, approved_by NULL, approved_at NULL, notes, ts                 | UNIQUE(org, adjustment_number). Approval by Branch Manager.                                                                                                                                                                                                                                                  |
| inventory_adjustment_items | id, adjustment_id, product_id, quantity_change, unit_cost                                                                                                                                          |                                                                                                                                                                                                                                                                                                              |
| inventory_transfers        | id, org, transfer_number, from_branch_id, to_branch_id, status, requested_by, approved_by NULL, released_by NULL, received_by NULL, requested_at, approved_at, released_at, received_at, notes, ts | UNIQUE(org, transfer_number). CHECK(from_branch_id <> to_branch_id). INDEX(from_branch_id, status), INDEX(to_branch_id, status).                                                                                                                                                                             |
| inventory_transfer_items   | id, transfer_id, product_id, quantity_requested, quantity_released, quantity_received, unit_cost, discrepancy_note NULL                                                                            | UNIQUE(transfer_id, product_id).                                                                                                                                                                                                                                                                             |
| stock_counts               | id, org, branch, count_number, status (draft/counting/review/posted), started_by, posted_by NULL, posted_at NULL, notes, ts                                                                        |                                                                                                                                                                                                                                                                                                              |
| stock_count_items          | id, stock_count_id, product_id, system_quantity, counted_quantity NULL, variance, unit_cost                                                                                                        | Posting creates `count_adjustment` movements.                                                                                                                                                                                                                                                                |

### 7. Purchasing

| Table                  | Columns                                                                                                                                                                                                                                                        | Keys / notes                                                                                            |
| ---------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------- |
| purchase_orders        | id, org, branch, po_number, supplier_id, status (draft/ordered/partially_received/received/cancelled), ordered_at, expected_at, subtotal, tax_total, grand_total, amount_paid, payment_status, notes, created_by, approved_by NULL, supplier_snap snap, ts, sd | UNIQUE(org, po_number). INDEX(supplier_id, status).                                                     |
| purchase_order_items   | id, purchase_order_id, product_id, quantity_ordered, quantity_received, unit_cost, line_total                                                                                                                                                                  |                                                                                                         |
| purchase_receipts      | id, org, branch, receipt_number, purchase_order_id NULL, supplier_id, received_by, received_at, supplier_invoice_no NULL, notes, ts                                                                                                                            | UNIQUE(org, receipt_number). Each posting writes `purchase_receipt` movements and updates average cost. |
| purchase_receipt_items | id, purchase_receipt_id, purchase_order_item_id NULL, product_id, quantity, unit_cost                                                                                                                                                                          |                                                                                                         |
| supplier_payments      | id, org, branch, supplier_id, purchase_order_id NULL, payment_method_id, amount, paid_at, reference_no NULL, paid_by, notes, ts                                                                                                                                | Cash payments create a `cash_movements` row only if paid from the drawer.                               |

### 8. Sales and payments

| Table             | Columns                                                                                                                                                                                                                                                                                                                                                                    | Keys / notes                                                                                                                                                                    |
| ----------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| transactions      | id, org, branch, transaction_number, type (repair/parts_sale/accessories_sale/service/package/misc), status, customer_id NULL, cashier_id, repair_job_id NULL, cash_drawer_id NULL, transacted_at, subtotal, discount_total, tax_total, grand_total, amount_paid, refunded_total, balance, total_cost (sum of line costs), notes, business_snap snap, branch_snap snap, ts | UNIQUE(org, transaction_number). INDEX(org, branch, transacted_at), (customer_id), (status), (cashier_id, transacted_at). No soft delete. Status changes only through services. |
| transaction_items | id, org, branch, transaction_id, item_type (product/service/package/charge), product_id NULL, service_id NULL, package_id NULL, description, sku_snapshot, quantity, unit_price, unit_cost, discount_amount, tax_rate, tax_amount, line_total, inventory_movement_id NULL                                                                                                  | INDEX(transaction_id), (product_id), (service_id).                                                                                                                              |
| payment_methods   | id, org, code, name, type (cash/ewallet/bank/card/other), requires_reference, is_active, sort_order                                                                                                                                                                                                                                                                        | UNIQUE(org, code). Seeded: Cash, GCash, Maya, Bank Transfer.                                                                                                                    |
| payments          | id, org, branch, payment_number, transaction_id, payment_method_id, amount, tendered NULL, change_given NULL, reference_no NULL, paid_at, received_by, cash_drawer_id NULL, kind (payment/down_payment/balance), status (posted/reversed), ts                                                                                                                              | UNIQUE(org, payment_number). INDEX(transaction_id), (branch, paid_at), (payment_method_id). Amounts immutable. Reversal is a separate `refunds`/void record.                    |
| refunds           | id, org, branch, refund_number, transaction_id, payment_id NULL, payment_method_id, amount, reason, authorized_by, requested_by, refunded_at, items_returned JSON NULL, cash_drawer_id NULL, ts                                                                                                                                                                            | Return-to-stock lines also write `return_in` movements.                                                                                                                         |
| transaction_voids | id, org, branch, transaction_id, reason, authorized_by, voided_by, voided_at                                                                                                                                                                                                                                                                                               | UNIQUE(transaction_id). Voiding writes reversing payments/stock records, never deletes.                                                                                         |
| discount_rules    | id, org, name, type (percent/fixed), value, max_without_approval NULL, applies_to, is_active                                                                                                                                                                                                                                                                               |                                                                                                                                                                                 |
| tax_rates         | id, org, name, rate, is_inclusive, is_default, is_active                                                                                                                                                                                                                                                                                                                   |                                                                                                                                                                                 |

### 9. Cash management

| Table              | Columns                                                                                                                                                                                                                                                       | Keys / notes                                                                                                                                         |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| cash_drawers       | id, org, branch, cashier_id, business_date, opened_at, closed_at NULL, opening_balance, expected_cash, counted_cash NULL, variance NULL, status (open/closed/reconciled), reconciled_by NULL, reconciled_at NULL, notes                                       | Partial uniqueness: one open drawer per cashier per branch (enforced via generated column unique index on `open_key`). INDEX(branch, business_date). |
| cash_movements     | id, org, branch, cash_drawer_id, type (opening/sale/cash_in/cash_out/expense/refund/supplier_payment/adjustment), direction (in/out), amount, payment_id NULL, expense_id NULL, refund_id NULL, supplier_payment_id NULL, reason NULL, created_by, created_at | INDEX(cash_drawer_id, created_at). Append-only.                                                                                                      |
| expense_categories | id, org, name, is_active                                                                                                                                                                                                                                      | UNIQUE(org, name).                                                                                                                                   |
| expenses           | id, org, branch, expense_number, expense_category_id, amount, expense_date, payee, description, payment_method_id, cash_drawer_id NULL, receipt_path NULL, status (posted/voided), created_by, approved_by NULL, ts, sd                                       | UNIQUE(org, expense_number). INDEX(branch, expense_date).                                                                                            |

### Index and constraint policy

- Every `branch` and `org` FK is indexed. Report-heavy tables have `(org, branch, <date>)` composite indexes.
- UNIQUE constraints on every human-readable number, scoped by organization.
- Foreign keys are real constraints everywhere. No cascade deletes on financial, inventory or audit data.
- Append-only triggers: `audit_logs`, `inventory_movements`, `repair_status_histories`, `cash_movements`, `login_histories`.
- Database seeding provides: one organization, 3 demo branches, users for each role per branch, roles and permissions, statuses, payment methods, tax, categories, about 60 products, 12 services, customers, repairs in every status, a month of transactions, stock movements, a transfer in each state, and drawer sessions. Demo data is produced through the same services that production uses, so ledgers stay consistent.
