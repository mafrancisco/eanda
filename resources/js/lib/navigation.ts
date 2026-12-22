import {
    Boxes,
    ChartColumn,
    HandCoins,
    Receipt,
    Wallet,
    ShoppingCart,
    ArrowLeftRight,
    PackagePlus,
    Truck,
    ListChecks,
    Handshake,
    ClipboardCheck,
    Banknote,
    Warehouse,
    Building2,
    Contact,
    ClipboardList,
    ShieldCheck,
    Smartphone,
    Wrench,
    History,
    KeyRound,
    LayoutGrid,
    ScrollText,
    Settings2,
    Users,
} from '@lucide/vue';
import { dashboard } from '@/routes';
import { index as auditIndex } from '@/routes/admin/audit';
import { index as branchesIndex } from '@/routes/admin/branches';
import { index as productsIndex } from '@/routes/catalog/products';
import { index as servicesIndex } from '@/routes/catalog/services';
import { index as customersIndex } from '@/routes/customers';
import { index as balancesIndex } from '@/routes/balances';
import { index as drawersIndex } from '@/routes/cash-drawers';
import { index as expensesIndex } from '@/routes/expenses';
import { index as posIndex } from '@/routes/pos';
import { index as reportsIndex } from '@/routes/reports';
import { index as transactionsIndex } from '@/routes/transactions';
import { index as purchaseOrdersIndex } from '@/routes/purchasing/orders';
import { index as suppliersIndex } from '@/routes/suppliers';
import { index as adjustmentsIndex } from '@/routes/inventory/adjustments';
import { index as countsIndex } from '@/routes/inventory/counts';
import { index as movementsIndex } from '@/routes/inventory/movements';
import { index as receivingIndex } from '@/routes/inventory/receiving';
import { index as transfersIndex } from '@/routes/inventory/transfers';
import { index as stocksIndex } from '@/routes/inventory/stocks';
import { index as valuationIndex } from '@/routes/inventory/valuation';
import { index as repairsIndex, mine as repairsMine } from '@/routes/repairs';
import { index as warrantiesIndex } from '@/routes/warranties';
import { index as loginHistoryIndex } from '@/routes/admin/login-history';
import { index as rolesIndex } from '@/routes/admin/roles';
import { edit as settingsEdit } from '@/routes/admin/settings';
import { index as usersIndex } from '@/routes/admin/users';
import type { NavGroup } from '@/types';

/**
 * Sidebar menu. Add entries only for modules that are implemented.
 * `permission` hides items in the UI; the server enforces access.
 */
export const navigation: NavGroup[] = [
    {
        title: 'Overview',
        items: [
            { title: 'Dashboard', href: dashboard(), icon: LayoutGrid },
            {
                title: 'Reports',
                href: reportsIndex(),
                activePrefix: '/reports',
                icon: ChartColumn,
                permission: [
                    'reports.financial',
                    'reports.repairs',
                    'reports.inventory',
                ],
            },
        ],
    },
    {
        title: 'Operations',
        items: [
            {
                title: 'My Jobs',
                href: repairsMine(),
                icon: ClipboardList,
                permission: 'repairs.work-status',
            },
            {
                title: 'Repairs',
                href: repairsIndex(),
                icon: Smartphone,
                permission: 'repairs.view',
            },
            {
                title: 'Warranties',
                href: warrantiesIndex(),
                icon: ShieldCheck,
                permission: 'warranties.lookup',
            },
            {
                title: 'Customers',
                href: customersIndex(),
                icon: Contact,
                permission: 'customers.view',
            },
            {
                title: 'Products',
                href: productsIndex(),
                activePrefix: '/catalog/product',
                icon: Boxes,
                permission: 'products.view',
            },
            {
                title: 'Services',
                href: servicesIndex(),
                activePrefix: '/catalog/service',
                icon: Wrench,
                permission: 'services.view',
            },
        ],
    },
    {
        title: 'Sales',
        items: [
            {
                title: 'Point of Sale',
                href: posIndex(),
                activePrefix: '/pos',
                icon: ShoppingCart,
                permission: 'pos.use',
            },
            {
                title: 'Transactions',
                href: transactionsIndex(),
                activePrefix: '/transactions',
                icon: Receipt,
                permission: 'transactions.view',
            },
            {
                title: 'Outstanding Balances',
                href: balancesIndex(),
                activePrefix: '/balances',
                icon: HandCoins,
                permission: 'transactions.view',
            },
            {
                title: 'Cash Drawers',
                href: drawersIndex(),
                activePrefix: '/cash-drawers',
                icon: Banknote,
                permission: 'cash-drawer.open-close',
            },
            {
                title: 'Expenses',
                href: expensesIndex(),
                activePrefix: '/expenses',
                icon: Wallet,
                permission: 'expenses.record',
            },
        ],
    },
    {
        title: 'Inventory',
        items: [
            {
                title: 'Stock Overview',
                href: stocksIndex(),
                icon: Warehouse,
                permission: 'inventory.view',
            },
            {
                title: 'Stock Receiving',
                href: receivingIndex(),
                icon: PackagePlus,
                permission: 'inventory.history',
            },
            {
                title: 'Adjustments',
                href: adjustmentsIndex(),
                icon: ClipboardCheck,
                permission: 'inventory.history',
            },
            {
                title: 'Transfers',
                href: transfersIndex(),
                icon: Truck,
                permission: 'inventory.history',
            },
            {
                title: 'Physical Count',
                href: countsIndex(),
                icon: ListChecks,
                permission: 'inventory.history',
            },
            {
                title: 'Movement History',
                href: movementsIndex(),
                icon: ArrowLeftRight,
                permission: 'inventory.history',
            },
            {
                title: 'Valuation',
                href: valuationIndex(),
                icon: Banknote,
                permission: 'products.view-cost',
            },
        ],
    },
    {
        title: 'Purchasing',
        items: [
            {
                title: 'Suppliers',
                href: suppliersIndex(),
                activePrefix: '/suppliers',
                icon: Handshake,
                permission: 'suppliers.view',
            },
            {
                title: 'Purchase orders',
                href: purchaseOrdersIndex(),
                activePrefix: '/purchasing/orders',
                icon: ClipboardList,
                permission: 'suppliers.view',
            },
        ],
    },
    {
        title: 'Administration',
        items: [
            {
                title: 'Branches',
                href: branchesIndex(),
                icon: Building2,
                permission: 'branches.view',
            },
            {
                title: 'Users & Staff',
                href: usersIndex(),
                icon: Users,
                permission: 'users.view',
            },
            {
                title: 'Roles & Permissions',
                href: rolesIndex(),
                icon: KeyRound,
                permission: 'roles.manage',
            },
            {
                title: 'Audit Trail',
                href: auditIndex(),
                icon: ScrollText,
                permission: 'audit.view',
            },
            {
                title: 'Login History',
                href: loginHistoryIndex(),
                icon: History,
                permission: 'login-history.view',
            },
            {
                title: 'Settings',
                href: settingsEdit('business'),
                activePrefix: '/admin/settings',
                icon: Settings2,
                permission: 'organization.manage',
            },
        ],
    },
];
