<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus, Search } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDateTime, formatMoney } from '@/lib/format';
import { index as posIndex } from '@/routes/pos';
import { index, show } from '@/routes/transactions';
import type { Paginated } from '@/types';

type Status = 'open' | 'completed' | 'voided';
type Row = {
    id: number;
    transaction_number: string;
    type: string;
    status: Status;
    customer: string | null;
    cashier: string;
    branch: string;
    grand_total: string;
    amount_paid: string;
    balance: string;
    at: string;
};

const props = defineProps<{
    transactions: Paginated<Row>;
    filters: {
        search?: string;
        status?: string;
        payment?: string;
        from?: string;
        to?: string;
    };
    seesAll: boolean;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Transactions', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    status: props.filters.status ?? null,
    payment: props.filters.payment ?? null,
    from: props.filters.from ?? null,
    to: props.filters.to ?? null,
});

const columns = [
    { key: 'transaction_number', label: 'Transaction' },
    { key: 'customer', label: 'Customer', hideOnMobile: true },
    { key: 'status', label: 'Status' },
    { key: 'grand_total', label: 'Total', class: 'text-right' },
    { key: 'balance', label: 'Balance', class: 'text-right' },
    { key: 'cashier', label: 'Cashier', hideOnMobile: true },
];

const statusLabel: Record<Status, string> = {
    open: 'Open (repair)',
    completed: 'Completed',
    voided: 'Voided',
};
const statusClass: Record<Status, string> = {
    open: 'bg-blue-100 text-blue-800 dark:bg-blue-500/15 dark:text-blue-300',
    completed:
        'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    voided: 'bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300',
};
const typeLabel: Record<string, string> = {
    repair: 'Repair',
    parts_sale: 'Parts sale',
    accessories_sale: 'Accessories',
    service: 'Service',
    package: 'Package',
    misc: 'Miscellaneous',
};
</script>

<template>
    <Head title="Transactions" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Transactions"
            :description="
                seesAll
                    ? 'Every sale and repair bill in your branches.'
                    : 'The sales you rang up.'
            "
        >
            <template #actions>
                <Button as-child
                    ><Link :href="posIndex()"><Plus /> New sale</Link></Button
                >
            </template>
        </PageHeader>

        <div class="flex flex-col gap-2 lg:flex-row">
            <div class="relative flex-1">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    placeholder="Search number or customer"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.status"
                class="lg:w-44"
                placeholder="Any status"
                :options="
                    (Object.keys(statusLabel) as Status[]).map((s) => ({
                        value: s,
                        label: statusLabel[s],
                    }))
                "
            />
            <NativeSelect
                v-model="filters.payment"
                class="lg:w-40"
                placeholder="Any payment"
                :options="[
                    { value: 'unpaid', label: 'Unpaid' },
                    { value: 'partial', label: 'Part paid' },
                    { value: 'paid', label: 'Paid' },
                ]"
            />
            <Input
                v-model="filters.from"
                type="date"
                class="lg:w-40"
                aria-label="From date"
            />
            <Input
                v-model="filters.to"
                type="date"
                class="lg:w-40"
                aria-label="To date"
            />
        </div>

        <DataTable
            :columns="columns"
            :rows="transactions"
            empty-title="No transactions found"
            empty-description="Nothing matches these filters."
        >
            <template #cell-transaction_number="{ row }">
                <Link
                    :href="show(row.id)"
                    class="font-medium hover:underline"
                    >{{ row.transaction_number }}</Link
                >
                <p class="text-xs text-muted-foreground">
                    {{ typeLabel[row.type] ?? row.type }} ·
                    {{ formatDateTime(row.at) }}
                </p>
            </template>
            <template #cell-customer="{ row }">{{
                row.customer ?? 'Walk-in'
            }}</template>
            <template #cell-status="{ row }">
                <span
                    class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="statusClass[row.status as Status]"
                    >{{ statusLabel[row.status as Status] }}</span
                >
            </template>
            <template #cell-grand_total="{ row }">{{
                formatMoney(row.grand_total)
            }}</template>
            <template #cell-balance="{ row }">
                <span
                    :class="
                        Number(row.balance) > 0 && row.status !== 'voided'
                            ? 'font-medium text-amber-700 dark:text-amber-400'
                            : 'text-muted-foreground'
                    "
                >
                    {{
                        row.status === 'voided' ? '—' : formatMoney(row.balance)
                    }}
                </span>
            </template>
        </DataTable>
    </div>
</template>
