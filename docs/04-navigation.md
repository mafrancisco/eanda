# E. Application Navigation and Menu Structure

Menu items are rendered from permissions returned by the backend. The backend still rejects direct URL access. Collapsible sidebar on desktop, drawer on mobile, bottom action bar for POS and technician screens on small screens.

## Global chrome

- **Top bar:** branch switcher (assigned branches, plus "All branches" for users with `branches.access-all`), global search (customer, repair tracking number, IMEI, product), notification bell, dark/light toggle, user menu (profile, change password, sessions, logout).
- **Footer of sidebar:** business name and logo from settings.

## Sidebar

| Group              | Item                        | Route (web)                          | Visible to                                                            |
| ------------------ | --------------------------- | ------------------------------------ | --------------------------------------------------------------------- |
|                    | Dashboard                   | `/dashboard` (role-specific content) | All                                                                   |
| **Operations**     | Repairs: Job Board          | `/repairs`                           | Owner, Manager, Cashier, Technician                                   |
|                    | New Repair Intake           | `/repairs/create`                    | Owner, Manager, Cashier                                               |
|                    | My Jobs                     | `/repairs/mine`                      | Technician                                                            |
|                    | Warranty Lookup             | `/warranties/lookup`                 | Owner, Manager, Cashier, Technician                                   |
|                    | Customers                   | `/customers`                         | Owner, Manager, Cashier, Technician                                   |
| **Sales**          | POS                         | `/pos`                               | Owner, Manager, Cashier                                               |
|                    | Transactions                | `/transactions`                      | Owner, Manager, Cashier                                               |
|                    | Cash Drawer                 | `/cash/drawer`                       | Owner, Manager, Cashier                                               |
|                    | Cash Movements and Expenses | `/cash/movements`, `/cash/expenses`  | Owner, Manager, Cashier                                               |
|                    | Reconciliation              | `/cash/reconciliation`               | Owner, Manager                                                        |
| **Inventory**      | Stock Overview              | `/inventory/stocks`                  | Owner, Manager, Inventory, Cashier and Technician (availability only) |
|                    | Products                    | `/inventory/products`                | Owner, Manager, Inventory                                             |
|                    | Stock Receiving             | `/inventory/receiving`               | Owner, Manager, Inventory                                             |
|                    | Adjustments and Damages     | `/inventory/adjustments`             | Owner, Manager, Inventory                                             |
|                    | Transfers                   | `/inventory/transfers`               | Owner, Manager, Inventory                                             |
|                    | Physical Count              | `/inventory/counts`                  | Owner, Manager, Inventory                                             |
|                    | Movement History            | `/inventory/movements`               | Owner, Manager, Inventory                                             |
| **Purchasing**     | Suppliers                   | `/suppliers`                         | Owner, Manager, Inventory                                             |
|                    | Purchase Orders             | `/purchasing/orders`                 | Owner, Manager, Inventory                                             |
|                    | Supplier Payments           | `/purchasing/payments`               | Owner, Manager                                                        |
| **Catalog**        | Services and Packages       | `/catalog/services`                  | Owner (manage), others view                                           |
|                    | Product Categories          | `/catalog/product-categories`        | Owner, Inventory                                                      |
| **Analytics**      | Central Dashboard           | `/admin/dashboard`                   | Owner, Super Admin                                                    |
|                    | Branch Dashboards           | `/branches/{branch}/dashboard`       | Owner, Super Admin, Manager (own)                                     |
|                    | Reports hub                 | `/reports`                           | Owner, Manager, Inventory (inventory), Technician (own)               |
| **Administration** | Branches                    | `/admin/branches`                    | Owner, Super Admin                                                    |
|                    | Users and Staff             | `/admin/users`                       | Owner, Super Admin, Manager (branch)                                  |
|                    | Roles and Permissions       | `/admin/roles`                       | Super Admin                                                           |
|                    | Audit Trail                 | `/admin/audit`                       | Owner, Super Admin, Manager                                           |
|                    | Login History               | `/admin/login-history`               | Owner, Super Admin, Manager                                           |
|                    | Settings                    | `/settings`                          | Owner, Super Admin (Manager: branch settings)                         |
|                    | Notification Center         | `/notifications`                     | All                                                                   |

## Reports hub tree

- **Financial:** Daily, Weekly, Monthly, Annual Sales, Sales per Branch, Sales per Cashier, Profit and Revenue Summary, Payment Method Summary, Outstanding Balances, Expense Report.
- **Repairs:** Jobs Received, Jobs Completed, Pending, Cancelled, Technician Performance, Average Completion Time, Warranty Claims.
- **Inventory:** Current Inventory, Valuation, Low Stock, Out of Stock, Stock Movement, Transfers, Purchase History, Fast and Slow Moving.

## Settings tabs

Business Profile and Logo, Receipts and Invoices (design, header, footer, paper size), Tax and Discounts, Payment Methods, Repair Statuses and Warranty, Categories (product, service, expense), Numbering Formats, Roles and Permissions, Branch Settings, Notification Rules, System Preferences (timezone, currency, session timeout, negative stock policy, low-stock behavior).

## Key screens

1. **Repair intake:** step form (customer search or quick-add, device, problem and condition, accessories checklist, photos, estimate and down payment), ends with print of service order and claim stub.
2. **Repair detail:** header with status and timeline, tabs for Overview, Diagnosis, Parts and Labor, Photos, Payments, Warranty, History. Status change dialog with required remarks.
3. **POS:** search and barcode field, item grid, cart, customer picker, discount, payment split dialog, receipt preview. Drawer-closed state blocks cash sales.
4. **Transfer detail:** stepper (Requested, Approved, Released, Received) with actions available to the correct role at each step.
5. **Central dashboard:** KPI cards, filter bar, charts, branch overview table linking to branch dashboards.

## Cross-cutting UI components

`DataTable` (server-side search, sort, filter, pagination, column toggle, export), `StatCard`, `ChartCard`, `StatusBadge`, `ConfirmDialog`, `AuthorizeDialog` (manager re-auth), `FormField`, `MoneyInput`, `DateRangePicker`, `BranchSwitcher`, `EmptyState`, `Skeleton`/loading overlay, `Toast`, `PrintLayout`, `FileUpload`, `SearchSelect` (async customers, products).
