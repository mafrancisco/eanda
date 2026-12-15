<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus, Search } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import RepairStatusBadge from '@/components/app/RepairStatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDate, formatDateTime } from '@/lib/format';
import { create, index, show } from '@/routes/repairs';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    tracking_number: string;
    customer: string;
    phone: string;
    device: string;
    technician: string | null;
    branch: string;
    status: { code: string; label: string; color: string };
    priority: string;
    received_at: string;
    estimated_completion_at: string | null;
    is_overdue: boolean;
};

const props = defineProps<{
    jobs: Paginated<Row>;
    filters: {
        search?: string;
        status?: string;
        technician?: string;
        branch?: string | number;
        priority?: string;
        overdue?: string | boolean;
        from?: string;
        to?: string;
    };
    statuses: { value: string; label: string }[];
    technicians: { value: string; label: string }[];
    branches: { value: number; label: string }[];
    can: { create: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Repairs', href: index() }] },
});

const { filters, reset } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    status: props.filters.status ?? null,
    technician: props.filters.technician ?? null,
    branch: props.filters.branch ?? null,
    priority: props.filters.priority ?? null,
    overdue: props.filters.overdue ? '1' : null,
    from: props.filters.from ?? null,
    to: props.filters.to ?? null,
});

const columns = [
    { key: 'tracking_number', label: 'Job' },
    { key: 'customer', label: 'Customer' },
    { key: 'device', label: 'Device', hideOnMobile: true },
    { key: 'status', label: 'Status' },
    { key: 'technician', label: 'Technician', hideOnMobile: true },
    { key: 'received_at', label: 'Received', hideOnMobile: true },
    { key: 'estimated_completion_at', label: 'Due', hideOnMobile: true },
];
</script>

<template>
    <Head title="Repairs" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Repairs"
            description="Devices received for repair in your branches."
        >
            <template #actions>
                <Button v-if="can.create" as-child>
                    <Link :href="create()"><Plus /> Receive device</Link>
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
                    placeholder="Search job number, customer, phone, IMEI, serial or model"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.status"
                class="sm:w-60"
                placeholder="All statuses"
                :options="statuses"
            />
        </div>

        <div
            class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center"
        >
            <NativeSelect
                v-model="filters.technician"
                class="sm:w-48"
                placeholder="All technicians"
                aria-label="Technician"
                :options="technicians"
            />
            <NativeSelect
                v-if="branches.length > 1"
                v-model="filters.branch"
                class="sm:w-48"
                placeholder="All branches"
                aria-label="Branch"
                :options="branches"
            />
            <NativeSelect
                v-model="filters.priority"
                class="sm:w-40"
                placeholder="Any priority"
                aria-label="Priority"
                :options="[
                    { value: 'normal', label: 'Normal' },
                    { value: 'urgent', label: 'Urgent' },
                ]"
            />
            <label class="flex items-center gap-2 text-sm">
                Received
                <Input
                    v-model="filters.from"
                    type="date"
                    class="w-40"
                    aria-label="Received from"
                />
                to
                <Input
                    v-model="filters.to"
                    type="date"
                    class="w-40"
                    aria-label="Received to"
                />
            </label>
            <label class="flex items-center gap-2 text-sm">
                <input
                    v-model="filters.overdue"
                    type="checkbox"
                    class="size-4"
                    true-value="1"
                    :false-value="null"
                />
                Overdue only
            </label>
            <Button variant="ghost" size="sm" @click="reset"
                >Clear filters</Button
            >
        </div>

        <DataTable
            :columns="columns"
            :rows="jobs"
            empty-title="No repair jobs found"
            empty-description="Receive a device, or change the search."
        >
            <template #cell-tracking_number="{ row }">
                <Link
                    :href="show(row.id)"
                    class="font-medium hover:underline"
                    >{{ row.tracking_number }}</Link
                >
                <span
                    v-if="row.priority === 'urgent'"
                    class="ml-2 rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800 dark:bg-red-500/15 dark:text-red-300"
                    >Urgent</span
                >
            </template>
            <template #cell-customer="{ row }">
                <p class="font-medium">{{ row.customer }}</p>
                <p class="text-xs text-muted-foreground">{{ row.phone }}</p>
            </template>
            <template #cell-status="{ row }">
                <RepairStatusBadge :status="row.status" />
            </template>
            <template #cell-technician="{ row }">{{
                row.technician ?? 'Unassigned'
            }}</template>
            <template #cell-received_at="{ row }">{{
                formatDateTime(row.received_at)
            }}</template>
            <template #cell-estimated_completion_at="{ row }">
                <span
                    :class="
                        row.is_overdue ? 'font-medium text-destructive' : ''
                    "
                    >{{ formatDate(row.estimated_completion_at) }}</span
                >
                <span
                    v-if="row.is_overdue"
                    class="ml-1 text-xs text-destructive"
                    >Overdue</span
                >
            </template>
        </DataTable>
    </div>
</template>
