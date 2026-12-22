<?php

namespace App\Support;

use App\Enums\RoleName;

/**
 * Catalog of permissions for modules that are implemented, and the default
 * grant per system role (see docs/03-roles-permissions.md). Permissions are
 * added here phase by phase so the role editor never shows inert options.
 */
final class Permissions
{
    public const ACCESS_ALL_BRANCHES = 'branches.access-all';

    /** @return array<string, array<string, string>> group => [permission => label] */
    public static function catalog(): array
    {
        return [
            'Organization' => [
                'organization.manage' => 'Manage business profile and system settings',
                'roles.manage' => 'Manage roles and permissions',
            ],
            'Branches' => [
                'branches.view' => 'View branch records',
                'branches.manage' => 'Create, edit, activate and deactivate branches',
                'branches.settings' => 'Edit branch contact details and branch settings',
                self::ACCESS_ALL_BRANCHES => 'Access every branch of the organization',
            ],
            'Users' => [
                'users.view' => 'View staff accounts',
                'users.manage' => 'Create, edit, activate, deactivate and reset staff accounts',
                'users.assign-branches' => 'Assign staff to any branch',
            ],
            'Customers' => [
                'customers.view' => 'View customers and their history',
                'customers.create' => 'Register customers',
                'customers.update' => 'Edit customer details',
                'customers.delete' => 'Delete customers without repair history',
            ],
            'Repairs' => [
                'repairs.view' => 'View repair jobs assigned to you',
                'repairs.view-all' => 'View every repair job in your branches',
                'repairs.create' => 'Receive devices for repair (intake)',
                'repairs.update' => 'Edit job details after intake (problem, condition, IMEI, due date, priority)',
                'repairs.assign' => 'Choose or change the assigned technician',
                'repairs.update-status' => 'Move any repair job through its workflow',
                'repairs.work-status' => 'Move your assigned jobs through diagnosis, repair and testing',
                'repairs.send-to-diagnosis' => 'Send a received device to diagnosis',
                'repairs.cancel' => 'Cancel repair jobs before work starts',
                'repairs.cancel-started' => 'Cancel repair jobs after work has started',
                'repairs.view-device-credentials' => 'Reveal the device passcode (every reveal is audited)',
                'repairs.print' => 'Print service orders and claim stubs',
                'repairs.diagnose' => 'Record diagnoses and procedure notes',
                'repairs.record-labor' => 'Add labor and additional charges from the service catalog',
                'repairs.custom-charges' => 'Add custom (non-catalog) charges to a repair',
                'repairs.approve-estimate' => 'Record customer re-approval after the estimate changed',
                'repairs.release' => 'Hand the repaired device to the customer',
                'repairs.override-balance' => 'Release a device with an unpaid balance (with a reason)',
            ],
            'Warranties' => [
                'warranties.lookup' => 'Look up repair warranties and start warranty claims',
                'warranties.manage' => 'Void or extend warranties and set warranty days on release',
            ],
            'Pricing' => [
                'prices.override' => 'Change a catalog price when adding a line',
            ],
            'Catalog' => [
                'products.view' => 'View products, prices and compatible devices',
                'products.manage' => 'Create and edit products, categories and device models',
                'products.view-cost' => 'See product cost prices',
                'products.set-cost' => 'Change product cost prices',
                'services.view' => 'View services and packages',
                'services.manage' => 'Create and edit services, categories and packages',
            ],
            'Inventory' => [
                'inventory.view' => 'View stock availability',
                'inventory.history' => 'View on-hand quantities, the stock movement history and valuation',
                'inventory.receive' => 'Receive stock directly, with a reason',
                'inventory.issue' => 'Issue stock for internal use or record damaged stock',
                'inventory.adjust' => 'Request a stock adjustment',
                'inventory.adjust-approve' => 'Approve or reject stock adjustments',
                'inventory.allow-negative' => 'Let stock go below zero where the branch allows it',
                'inventory.count' => 'Run a physical stock count',
                'inventory.count-post' => 'Post a stock count and apply its variances',
                'transfers.request' => 'Request a stock transfer between branches',
                'transfers.approve' => 'Approve or reject transfers out of your branch',
                'transfers.release' => 'Release approved transfers from your branch',
                'transfers.receive' => 'Receive transfers into your branch',
            ],
            'Suppliers and purchasing' => [
                'suppliers.view' => 'View suppliers and their product catalog',
                'suppliers.manage' => 'Create and edit suppliers',
                'purchase-orders.create' => 'Create and edit purchase orders',
                'purchase-orders.approve' => 'Approve purchase orders',
                'purchase-orders.receive' => 'Receive goods against purchase orders',
                'supplier-payments.record' => 'Record payments to suppliers',
            ],
            'Sales and cash' => [
                'pos.use' => 'Ring up sales at the point of sale',
                'transactions.view' => 'View transactions, receipts and outstanding balances',
                'transactions.reprint' => 'Reprint receipts and invoices (each reprint is logged)',
                'payments.accept' => 'Accept payments, including a repair down payment or balance',
                'discounts.apply' => 'Give a discount up to the cashier limit',
                'discounts.override-limit' => 'Authorize a discount above the cashier limit',
                'transactions.void' => 'Void a transaction (needs the approver\'s password and a reason)',
                'refunds.process' => 'Refund part or all of a transaction (needs the approver\'s password and a reason)',
                'cash-drawer.open-close' => 'Open and close your own cash drawer',
                'cash-movements.record' => 'Record cash taken out of or put into the drawer',
                'cash-drawer.view-variance' => 'See expected cash and the variance when closing a drawer',
                'cash-drawer.reconcile' => 'Review and reconcile closed drawers',
                'expenses.record' => 'Record expenses',
                'expenses.approve' => 'Approve and void expenses',
            ],
            'Dashboards and reports' => [
                'dashboard.central' => 'See the central dashboard for every branch',
                'dashboard.branch' => 'See the dashboard of your branches',
                'reports.financial' => 'Run sales, collections, balances and expense reports',
                'reports.repairs' => 'Run repair reports (without repairs.view-all, only your own jobs)',
                'reports.inventory' => 'Run inventory and purchasing reports',
                'reports.export' => 'Export reports to Excel and PDF',
                'reports.profit' => 'See cost, margin and profit figures in reports and dashboards',
            ],
            'Monitoring' => [
                'audit.view' => 'View the audit trail',
                'login-history.view' => 'View login history',
            ],
        ];
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::catalog())));
    }

    /** @return array<string, list<string>> role => permissions */
    public static function roleDefaults(): array
    {
        $all = self::all();

        return [
            RoleName::SuperAdmin->value => $all,
            RoleName::Owner->value => array_values(array_diff($all, ['roles.manage'])),
            RoleName::BranchManager->value => [
                'branches.view', 'branches.settings',
                'users.view', 'users.manage',
                'audit.view', 'login-history.view',
                'customers.view', 'customers.create', 'customers.update',
                'products.view', 'products.view-cost', 'services.view',
                'repairs.view', 'repairs.view-all', 'repairs.create', 'repairs.update', 'repairs.assign',
                'repairs.update-status', 'repairs.cancel', 'repairs.cancel-started', 'repairs.release', 'repairs.override-balance',
                'repairs.diagnose', 'repairs.record-labor', 'repairs.custom-charges', 'repairs.approve-estimate', 'prices.override',
                'repairs.view-device-credentials',
                'warranties.lookup', 'warranties.manage', 'repairs.print',
                'inventory.view', 'inventory.history', 'inventory.receive', 'inventory.issue', 'inventory.adjust', 'inventory.adjust-approve', 'inventory.allow-negative',
                'inventory.count', 'inventory.count-post', 'transfers.request', 'transfers.approve', 'transfers.release', 'transfers.receive',
                'suppliers.view', 'purchase-orders.create', 'purchase-orders.approve', 'purchase-orders.receive', 'supplier-payments.record',
                'pos.use', 'transactions.view', 'transactions.reprint', 'payments.accept', 'discounts.apply', 'discounts.override-limit', 'transactions.void', 'refunds.process',
                'cash-drawer.open-close', 'cash-movements.record', 'cash-drawer.view-variance', 'cash-drawer.reconcile', 'expenses.record', 'expenses.approve',
                'dashboard.branch', 'reports.financial', 'reports.repairs', 'reports.inventory', 'reports.export', 'reports.profit',
            ],
            RoleName::Cashier->value => ['customers.view', 'customers.create', 'customers.update', 'products.view', 'services.view', 'repairs.view', 'repairs.view-all', 'repairs.create', 'repairs.update', 'repairs.send-to-diagnosis', 'repairs.cancel', 'repairs.release', 'repairs.approve-estimate', 'warranties.lookup', 'repairs.print', 'inventory.view',
                'pos.use', 'transactions.view', 'transactions.reprint', 'payments.accept', 'discounts.apply',
                'cash-drawer.open-close', 'cash-movements.record', 'cash-drawer.view-variance', 'expenses.record',
            ],
            RoleName::Technician->value => ['customers.view', 'products.view', 'services.view', 'repairs.view', 'repairs.update', 'repairs.work-status', 'repairs.diagnose', 'repairs.record-labor', 'repairs.view-device-credentials', 'warranties.lookup', 'repairs.print', 'inventory.view',
                'reports.repairs',
            ],
            RoleName::InventoryStaff->value => [
                'products.view', 'products.manage', 'products.view-cost',
                'inventory.view', 'inventory.history', 'inventory.receive', 'inventory.issue', 'inventory.adjust', 'inventory.count',
                'transfers.request', 'transfers.release', 'transfers.receive',
                'suppliers.view', 'purchase-orders.create', 'purchase-orders.receive',
                'expenses.record',
                'reports.inventory', 'reports.export',
            ],
        ];
    }
}
