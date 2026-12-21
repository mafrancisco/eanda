<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus, Search } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { create, index, show } from '@/routes/purchasing/orders';
import type { Paginated } from '@/types';

type Status =
    | 'draft'
    | 'pending_approval'
    | 'ordered'
    | 'partially_received'
    | 'received'
    | 'cancelled';
type Payment = 'unpaid' | 'partial' | 'paid';
type Row = {
    id: number;
    po_number: string;
    status: Status;
    payment_status: Payment;
    supplier: string;
    branch: string;
    lines: number;
    grand_total: string;
    expected_at: string | null;
    at: string;
};

const props = defineProps<{
    orders: Paginated<Row>;
    filters: { search?: string; status?: string; payment?: string };
    can: { create: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Purchase orders', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    status: props.filters.status ?? null,
    payment: props.filters.payment ?? null,
});

const columns = [
    { key: 'po_number', label: 'Order' },
    { key: 'supplier', label: 'Supplier' },
    { key: 'status', label: 'Status' },
    { key: 'grand_total', label: 'Total', class: 'text-right' },
    { key: 'payment_status', label: 'Payment', hideOnMobile: true },
    { key: 'expected_at', label: 'Expected', hideOnMobile: true },
];

const labels: Record<Status, string> = {
    draft: 'Draft',
    pending_approval: 'Waiting for approval',
    ordered: 'Ordered',
    partially_received: 'Partly received',
    received: 'Received',
    cancelled: 'Cancelled',
};
const classes: Record<Status, string> = {
    draft: 'bg-zinc-100 text-zinc-700 dark:bg-zinc-500/15 dark:text-zinc-300',
    pending_approval:
        'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    ordered: 'bg-blue-100 text-blue-800 dark:bg-blue-500/15 dark:text-blue-300',
    partially_received:
        'bg-indigo-100 text-indigo-800 dark:bg-indigo-500/15 dark:text-indigo-300',
    received:
        'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    cancelled:
        'bg-zinc-100 text-zinc-500 dark:bg-zinc-500/15 dark:text-zinc-400',
};
const paymentLabels: Record<Payment, string> = {
    unpaid: 'Unpaid',
    partial: 'Part paid',
    paid: 'Paid',
};
</script>

<template>
    <Head title="Purchase orders" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Purchase orders"
            description="What has been ordered from suppliers. Orders that still need action are listed first."
        >
            <template v-if="can.create" #actions>
                <Button as-child>
                    <Link :href="create()"><Plus /> New order</Link>
                </Button>
            </template>
        </PageHeader>

        <div class="flex flex-col gap-2 sm:flex-row">
            <div class="relative flex-1">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    placeholder="Search order number or supplier"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.status"
                class="sm:w-56"
                placeholder="All statuses"
                :options="
                    (Object.keys(labels) as Status[]).map((s) => ({
                        value: s,
                        label: labels[s],
                    }))
                "
            />
            <NativeSelect
                v-model="filters.payment"
                class="sm:w-44"
                placeholder="Any payment"
                :options="
                    (Object.keys(paymentLabels) as Payment[]).map((s) => ({
                        value: s,
                        label: paymentLabels[s],
                    }))
                "
            />
        </div>

        <DataTable
            :columns="columns"
            :rows="orders"
            empty-title="No purchase orders found"
            empty-description="Nothing matches these filters."
        >
            <template #cell-po_number="{ row }">
                <Link
                    :href="show(row.id)"
                    class="font-medium hover:underline"
                    >{{ row.po_number }}</Link
                >
                <p class="text-xs text-muted-foreground">
                    {{ row.branch }} · {{ formatDateTime(row.at) }}
                </p>
            </template>
            <template #cell-status="{ row }">
                <span
                    class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="classes[row.status as Status]"
                    >{{ labels[row.status as Status] }}</span
                >
            </template>
            <template #cell-grand_total="{ row }">{{
                formatMoney(row.grand_total)
            }}</template>
            <template #cell-payment_status="{ row }">{{
                row.status === 'draft' ||
                row.status === 'pending_approval' ||
                row.status === 'cancelled'
                    ? '—'
                    : paymentLabels[row.payment_status as Payment]
            }}</template>
            <template #cell-expected_at="{ row }">{{
                row.expected_at ? formatDate(row.expected_at) : '—'
            }}</template>
        </DataTable>
    </div>
</template>
