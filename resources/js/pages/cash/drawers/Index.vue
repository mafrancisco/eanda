<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { index, show } from '@/routes/cash-drawers';
import type { Paginated } from '@/types';

type Status = 'open' | 'closed' | 'reconciled';
type Row = {
    id: number;
    business_date: string;
    cashier: string;
    branch: string;
    status: Status;
    opened_at: string;
    closed_at: string | null;
    opening_balance: string;
    counted_cash: string | null;
    variance: string | null;
    mine: boolean;
};

const props = defineProps<{
    drawers: Paginated<Row>;
    filters: { status?: string; from?: string; to?: string };
    seesAll: boolean;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Cash drawers', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    status: props.filters.status ?? null,
    from: props.filters.from ?? null,
    to: props.filters.to ?? null,
});

const columns = [
    { key: 'business_date', label: 'Day' },
    { key: 'cashier', label: 'Cashier', hideOnMobile: true },
    { key: 'status', label: 'Status' },
    {
        key: 'opening_balance',
        label: 'Opened with',
        class: 'text-right',
        hideOnMobile: true,
    },
    { key: 'counted_cash', label: 'Counted', class: 'text-right' },
    { key: 'variance', label: 'Variance', class: 'text-right' },
];
const label: Record<Status, string> = {
    open: 'Open',
    closed: 'Closed, to reconcile',
    reconciled: 'Reconciled',
};
const klass: Record<Status, string> = {
    open: 'bg-blue-100 text-blue-800 dark:bg-blue-500/15 dark:text-blue-300',
    closed: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    reconciled:
        'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
};
</script>

<template>
    <Head title="Cash drawers" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Cash drawers"
            :description="
                seesAll
                    ? 'Every drawer in your branches. Closed ones wait for a manager to reconcile.'
                    : 'Your own drawers.'
            "
        />

        <div class="flex flex-col gap-2 sm:flex-row">
            <NativeSelect
                v-model="filters.status"
                class="sm:w-56"
                placeholder="Any status"
                :options="
                    (Object.keys(label) as Status[]).map((s) => ({
                        value: s,
                        label: label[s],
                    }))
                "
            />
            <Input
                v-model="filters.from"
                type="date"
                class="sm:w-44"
                aria-label="From day"
            />
            <Input
                v-model="filters.to"
                type="date"
                class="sm:w-44"
                aria-label="To day"
            />
        </div>

        <DataTable
            :columns="columns"
            :rows="drawers"
            empty-title="No drawers found"
            empty-description="Open a drawer from the point of sale."
        >
            <template #cell-business_date="{ row }">
                <Link
                    :href="show(row.id)"
                    class="font-medium hover:underline"
                    >{{ formatDate(row.business_date) }}</Link
                >
                <p class="text-xs text-muted-foreground">
                    {{ row.branch }} · opened
                    {{ formatDateTime(row.opened_at) }}
                </p>
            </template>
            <template #cell-status="{ row }">
                <span
                    class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="klass[row.status as Status]"
                    >{{ label[row.status as Status] }}</span
                >
            </template>
            <template #cell-opening_balance="{ row }">{{
                formatMoney(row.opening_balance)
            }}</template>
            <template #cell-counted_cash="{ row }">{{
                row.counted_cash === null ? '—' : formatMoney(row.counted_cash)
            }}</template>
            <template #cell-variance="{ row }">
                <span v-if="row.variance === null" class="text-muted-foreground"
                    >—</span
                >
                <span
                    v-else
                    :class="
                        Number(row.variance) === 0
                            ? 'text-muted-foreground'
                            : 'font-medium text-red-600'
                    "
                    >{{ formatMoney(row.variance) }}</span
                >
            </template>
        </DataTable>
    </div>
</template>
