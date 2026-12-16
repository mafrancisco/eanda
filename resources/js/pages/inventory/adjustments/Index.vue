<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus, Search } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDateTime } from '@/lib/format';
import { create, index, show } from '@/routes/inventory/adjustments';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    adjustment_number: string;
    reason: { value: string; label: string };
    status: 'pending' | 'approved' | 'rejected';
    branch: string;
    lines: number;
    by: string;
    at: string;
};

const props = defineProps<{
    adjustments: Paginated<Row>;
    filters: { search?: string; status?: string; reason?: string };
    reasons: { value: string; label: string }[];
    can: { create: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Adjustments', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    status: props.filters.status ?? null,
    reason: props.filters.reason ?? null,
});

const columns = [
    { key: 'adjustment_number', label: 'Adjustment' },
    { key: 'reason', label: 'Reason' },
    { key: 'status', label: 'Status' },
    { key: 'lines', label: 'Lines', class: 'text-right', hideOnMobile: true },
    { key: 'by', label: 'By', hideOnMobile: true },
];

const statusClass = {
    pending:
        'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    approved:
        'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    rejected: 'bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300',
};
const statusLabel = {
    pending: 'Waiting for approval',
    approved: 'Posted',
    rejected: 'Rejected',
};
</script>

<template>
    <Head title="Adjustments" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Adjustments and damages"
            description="Damaged, used, returned, lost or found stock, and count corrections."
        >
            <template v-if="can.create" #actions>
                <Button as-child>
                    <Link :href="create()"><Plus /> New adjustment</Link>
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
                    placeholder="Search adjustment number"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.reason"
                class="sm:w-52"
                placeholder="All reasons"
                :options="reasons"
            />
            <NativeSelect
                v-model="filters.status"
                class="sm:w-52"
                placeholder="All statuses"
                :options="[
                    { value: 'pending', label: 'Waiting for approval' },
                    { value: 'approved', label: 'Posted' },
                    { value: 'rejected', label: 'Rejected' },
                ]"
            />
        </div>

        <DataTable
            :columns="columns"
            :rows="adjustments"
            empty-title="No adjustments found"
            empty-description="Nothing matches these filters."
        >
            <template #cell-adjustment_number="{ row }">
                <Link
                    :href="show(row.id)"
                    class="font-medium hover:underline"
                    >{{ row.adjustment_number }}</Link
                >
                <p class="text-xs text-muted-foreground">
                    {{ formatDateTime(row.at) }} · {{ row.branch }}
                </p>
            </template>
            <template #cell-reason="{ row }">{{ row.reason.label }}</template>
            <template #cell-status="{ row }">
                <span
                    class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="statusClass[row.status as Row['status']]"
                    >{{ statusLabel[row.status as Row['status']] }}</span
                >
            </template>
        </DataTable>
    </div>
</template>
