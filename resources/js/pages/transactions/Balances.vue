<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Search } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDateTime, formatMoney } from '@/lib/format';
import { index as balancesIndex } from '@/routes/balances';
import { show } from '@/routes/transactions';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    transaction_number: string;
    type: string;
    status: string;
    customer: string | null;
    phone: string | null;
    branch: string;
    grand_total: string;
    amount_paid: string;
    balance: string;
    days: number;
    at: string;
    repair_job_id: number | null;
};

const props = defineProps<{
    balances: Paginated<Row>;
    filters: { search?: string; older_than?: string };
    summary: { count: number; total: string };
    canPay: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Outstanding balances', href: balancesIndex() }],
    },
});

const { filters } = useFilters(balancesIndex.url(), {
    search: props.filters.search ?? null,
    older_than: props.filters.older_than ?? null,
});

const columns = [
    { key: 'customer', label: 'Customer' },
    { key: 'transaction_number', label: 'Transaction', hideOnMobile: true },
    {
        key: 'grand_total',
        label: 'Total',
        class: 'text-right',
        hideOnMobile: true,
    },
    {
        key: 'amount_paid',
        label: 'Paid',
        class: 'text-right',
        hideOnMobile: true,
    },
    { key: 'balance', label: 'Owes', class: 'text-right' },
    { key: 'days', label: 'Age', class: 'text-right' },
];
</script>

<template>
    <Head title="Outstanding balances" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Outstanding balances"
            description="What customers still owe, oldest first. Open one to take a payment."
        />

        <Card>
            <CardContent class="flex flex-wrap gap-8 p-4 text-sm">
                <div>
                    <p class="text-xs text-muted-foreground">Owed in total</p>
                    <p class="text-2xl font-semibold">
                        {{ formatMoney(summary.total) }}
                    </p>
                </div>
                <div>
                    <p class="text-xs text-muted-foreground">Open balances</p>
                    <p class="text-2xl font-semibold">{{ summary.count }}</p>
                </div>
            </CardContent>
        </Card>

        <div class="flex flex-col gap-2 sm:flex-row">
            <div class="relative flex-1">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                /><Input
                    v-model="filters.search"
                    placeholder="Search customer, phone or number"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.older_than"
                class="sm:w-52"
                placeholder="Any age"
                :options="[
                    { value: 7, label: 'Older than 7 days' },
                    { value: 14, label: 'Older than 14 days' },
                    { value: 30, label: 'Older than 30 days' },
                    { value: 60, label: 'Older than 60 days' },
                ]"
            />
        </div>

        <DataTable
            :columns="columns"
            :rows="balances"
            empty-title="Nobody owes anything"
            empty-description="Every transaction in view is paid."
        >
            <template #cell-customer="{ row }">
                <Link
                    :href="show(row.id)"
                    class="font-medium hover:underline"
                    >{{ row.customer ?? 'Walk-in' }}</Link
                >
                <p class="text-xs text-muted-foreground">
                    {{ row.phone }} · {{ row.transaction_number }} ·
                    {{ formatDateTime(row.at) }}
                </p>
                <p
                    v-if="row.status === 'open'"
                    class="text-xs text-blue-700 dark:text-blue-400"
                >
                    Repair still in progress
                </p>
            </template>
            <template #cell-transaction_number="{ row }">{{
                row.transaction_number
            }}</template>
            <template #cell-grand_total="{ row }">{{
                formatMoney(row.grand_total)
            }}</template>
            <template #cell-amount_paid="{ row }">{{
                formatMoney(row.amount_paid)
            }}</template>
            <template #cell-balance="{ row }"
                ><span class="font-medium text-amber-700 dark:text-amber-400">{{
                    formatMoney(row.balance)
                }}</span></template
            >
            <template #cell-days="{ row }"
                ><span :class="row.days > 30 ? 'font-medium text-red-600' : ''"
                    >{{ row.days }} d</span
                ></template
            >
        </DataTable>
    </div>
</template>
