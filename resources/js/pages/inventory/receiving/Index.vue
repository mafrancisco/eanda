<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus, Search } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDateTime, formatMoney } from '@/lib/format';
import { create, index, show } from '@/routes/inventory/receiving';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    receipt_number: string;
    received_at: string;
    branch: string;
    supplier: string | null;
    supplier_invoice_no: string | null;
    reason: string | null;
    units: number;
    value: string | null;
    by: string;
};

const props = defineProps<{
    receipts: Paginated<Row>;
    filters: { search?: string; from?: string; to?: string };
    can: { receive: boolean; cost: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Stock receiving', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    from: props.filters.from ?? null,
    to: props.filters.to ?? null,
});

const columns = [
    { key: 'receipt_number', label: 'Receipt' },
    { key: 'supplier', label: 'Supplier', hideOnMobile: true },
    { key: 'units', label: 'Units', class: 'text-right' },
    ...(props.can.cost
        ? [{ key: 'value', label: 'Value', class: 'text-right' }]
        : []),
    { key: 'by', label: 'Received by', hideOnMobile: true },
];
</script>

<template>
    <Head title="Stock receiving" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Stock receiving"
            description="Goods received into a branch. Receipts cannot be edited."
        >
            <template v-if="can.receive" #actions>
                <Button as-child>
                    <Link :href="create()"><Plus /> Receive stock</Link>
                </Button>
            </template>
        </PageHeader>

        <div class="flex flex-col gap-2 lg:flex-row">
            <div class="relative flex-1">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    placeholder="Search receipt or supplier invoice number"
                    class="pl-9"
                />
            </div>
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
            :rows="receipts"
            empty-title="No receipts found"
            empty-description="Receive stock to see it here."
        >
            <template #cell-receipt_number="{ row }">
                <Link
                    :href="show(row.id)"
                    class="font-medium hover:underline"
                    >{{ row.receipt_number }}</Link
                >
                <p class="text-xs text-muted-foreground">
                    {{ formatDateTime(row.received_at) }} · {{ row.branch }}
                </p>
            </template>
            <template #cell-supplier="{ row }">
                {{ row.supplier ?? '—' }}
                <p
                    v-if="row.supplier_invoice_no"
                    class="text-xs text-muted-foreground"
                >
                    Invoice {{ row.supplier_invoice_no }}
                </p>
            </template>
            <template #cell-value="{ row }">{{
                formatMoney(row.value)
            }}</template>
        </DataTable>
    </div>
</template>
