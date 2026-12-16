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
import { create, index, show } from '@/routes/inventory/counts';
import type { Paginated } from '@/types';

type Status = 'draft' | 'counting' | 'review' | 'posted' | 'cancelled';
type Row = {
    id: number;
    count_number: string;
    status: Status;
    branch: string;
    products: number;
    counted: number;
    by: string;
    at: string;
};

const props = defineProps<{
    counts: Paginated<Row>;
    filters: { search?: string; status?: string };
    can: { start: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Physical counts', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    status: props.filters.status ?? null,
});

const columns = [
    { key: 'count_number', label: 'Count' },
    { key: 'status', label: 'Status' },
    { key: 'progress', label: 'Counted', class: 'text-right' },
    { key: 'by', label: 'Started by', hideOnMobile: true },
];

const labels: Record<Status, string> = {
    draft: 'Draft',
    counting: 'Counting',
    review: 'Waiting for review',
    posted: 'Posted',
    cancelled: 'Cancelled',
};
const classes: Record<Status, string> = {
    draft: 'bg-zinc-100 text-zinc-700 dark:bg-zinc-500/15 dark:text-zinc-300',
    counting:
        'bg-blue-100 text-blue-800 dark:bg-blue-500/15 dark:text-blue-300',
    review: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    posted: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    cancelled:
        'bg-zinc-100 text-zinc-500 dark:bg-zinc-500/15 dark:text-zinc-400',
};
</script>

<template>
    <Head title="Physical counts" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Physical counts"
            description="Count the shelves and bring the system in line. Counts in progress are listed first."
        >
            <template v-if="can.start" #actions>
                <Button as-child>
                    <Link :href="create()"><Plus /> New count</Link>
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
                    placeholder="Search count number"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.status"
                class="sm:w-52"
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
            :rows="counts"
            empty-title="No counts found"
            empty-description="Start a count to see it here."
        >
            <template #cell-count_number="{ row }">
                <Link
                    :href="show(row.id)"
                    class="font-medium hover:underline"
                    >{{ row.count_number }}</Link
                >
                <p class="text-xs text-muted-foreground">
                    {{ formatDateTime(row.at) }} · {{ row.branch }}
                </p>
            </template>
            <template #cell-status="{ row }">
                <span
                    class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="classes[row.status as Status]"
                    >{{ labels[row.status as Status] }}</span
                >
            </template>
            <template #cell-progress="{ row }"
                >{{ row.counted }} of {{ row.products }}</template
            >
        </DataTable>
    </div>
</template>
