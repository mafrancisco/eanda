<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowRight, Plus, Search } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDateTime } from '@/lib/format';
import { create, index, show } from '@/routes/inventory/transfers';
import type { Paginated } from '@/types';

type Status =
    | 'requested'
    | 'approved'
    | 'rejected'
    | 'cancelled'
    | 'in_transit'
    | 'received';
type Row = {
    id: number;
    transfer_number: string;
    status: Status;
    from: string;
    to: string;
    lines: number;
    discrepancy: boolean;
    by: string;
    at: string;
};

const props = defineProps<{
    transfers: Paginated<Row>;
    filters: { search?: string; status?: string; direction?: string };
    canFilterDirection: boolean;
    can: { request: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Transfers', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    status: props.filters.status ?? null,
    direction: props.filters.direction ?? null,
});

const columns = [
    { key: 'transfer_number', label: 'Transfer' },
    { key: 'route', label: 'From and to' },
    { key: 'status', label: 'Status' },
    { key: 'lines', label: 'Lines', class: 'text-right', hideOnMobile: true },
    { key: 'by', label: 'Requested by', hideOnMobile: true },
];

const labels: Record<Status, string> = {
    requested: 'Waiting for approval',
    approved: 'Approved, not sent',
    rejected: 'Rejected',
    cancelled: 'Cancelled',
    in_transit: 'On its way',
    received: 'Received',
};
const classes: Record<Status, string> = {
    requested:
        'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    approved:
        'bg-blue-100 text-blue-800 dark:bg-blue-500/15 dark:text-blue-300',
    in_transit:
        'bg-indigo-100 text-indigo-800 dark:bg-indigo-500/15 dark:text-indigo-300',
    received:
        'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    rejected: 'bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300',
    cancelled:
        'bg-zinc-100 text-zinc-600 dark:bg-zinc-500/15 dark:text-zinc-400',
};
</script>

<template>
    <Head title="Transfers" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Stock transfers"
            description="Stock moving between branches. Unfinished transfers are listed first."
        >
            <template v-if="can.request" #actions>
                <Button as-child>
                    <Link :href="create()"><Plus /> Request transfer</Link>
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
                    placeholder="Search transfer number"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-if="canFilterDirection"
                v-model="filters.direction"
                class="sm:w-44"
                placeholder="In and out"
                :options="[
                    { value: 'outgoing', label: 'Sending out' },
                    { value: 'incoming', label: 'Coming in' },
                ]"
            />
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
        </div>

        <DataTable
            :columns="columns"
            :rows="transfers"
            empty-title="No transfers found"
            empty-description="Nothing matches these filters."
        >
            <template #cell-transfer_number="{ row }">
                <Link
                    :href="show(row.id)"
                    class="font-medium hover:underline"
                    >{{ row.transfer_number }}</Link
                >
                <p class="text-xs text-muted-foreground">
                    {{ formatDateTime(row.at) }}
                </p>
            </template>
            <template #cell-route="{ row }">
                <span class="inline-flex items-center gap-1.5">
                    {{ row.from }}
                    <ArrowRight class="size-3.5 text-muted-foreground" />
                    {{ row.to }}
                </span>
            </template>
            <template #cell-status="{ row }">
                <span
                    class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="classes[row.status as Status]"
                    >{{ labels[row.status as Status] }}</span
                >
                <p
                    v-if="row.discrepancy"
                    class="mt-1 text-xs font-medium text-red-600"
                >
                    Came up short
                </p>
            </template>
        </DataTable>
    </div>
</template>
