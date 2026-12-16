<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Search, X } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDateTime, formatMoney } from '@/lib/format';
import { index } from '@/routes/inventory/movements';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    at: string;
    branch: string;
    product: { id: number; name: string; sku: string };
    type: { value: string; label: string };
    quantity: number;
    balance_after: number;
    unit_cost: string | null;
    total_cost: string | null;
    reference: string;
    by: string;
    notes: string | null;
};

const props = defineProps<{
    movements: Paginated<Row>;
    filters: {
        search?: string;
        product?: string | number;
        type?: string;
        from?: string;
        to?: string;
    };
    types: { value: string; label: string }[];
    product: { id: number; name: string; sku: string } | null;
    can: { cost: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Movement history', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    product: props.filters.product ?? null,
    type: props.filters.type ?? null,
    from: props.filters.from ?? null,
    to: props.filters.to ?? null,
});

const columns = [
    { key: 'at', label: 'When' },
    { key: 'product', label: 'Product' },
    { key: 'type', label: 'Type' },
    { key: 'quantity', label: 'Qty', class: 'text-right' },
    { key: 'balance_after', label: 'Balance', class: 'text-right' },
    ...(props.can.cost
        ? [
              {
                  key: 'unit_cost',
                  label: 'Unit cost',
                  class: 'text-right',
                  hideOnMobile: true,
              },
          ]
        : []),
    { key: 'reference', label: 'Document', hideOnMobile: true },
    { key: 'by', label: 'By', hideOnMobile: true },
];
</script>

<template>
    <Head title="Movement history" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Movement history"
            description="Every change to stock, newest first. Entries cannot be edited or deleted."
        />

        <div class="flex flex-col gap-2 lg:flex-row">
            <div class="relative flex-1">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    placeholder="Search name, SKU or barcode"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.type"
                class="lg:w-52"
                placeholder="All types"
                :options="types"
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

        <div
            v-if="product && filters.product"
            class="flex items-center gap-2 text-sm"
        >
            <span class="text-muted-foreground">Showing only</span>
            <span class="rounded-full bg-muted px-2 py-0.5 font-medium"
                >{{ product.name }} ({{ product.sku }})</span
            >
            <Button
                variant="ghost"
                size="icon-sm"
                aria-label="Show every product"
                @click="filters.product = null"
                ><X
            /></Button>
        </div>

        <DataTable
            :columns="columns"
            :rows="movements"
            empty-title="No movements found"
            empty-description="Nothing matches these filters."
        >
            <template #cell-at="{ row }">
                <p class="whitespace-nowrap">{{ formatDateTime(row.at) }}</p>
                <p class="text-xs text-muted-foreground">{{ row.branch }}</p>
            </template>
            <template #cell-product="{ row }">
                <p class="font-medium">{{ row.product.name }}</p>
                <p class="text-xs text-muted-foreground">
                    {{ row.product.sku }}
                </p>
            </template>
            <template #cell-type="{ row }">
                {{ row.type.label }}
                <p
                    v-if="row.notes"
                    class="max-w-56 truncate text-xs text-muted-foreground"
                    :title="row.notes"
                >
                    {{ row.notes }}
                </p>
            </template>
            <template #cell-quantity="{ row }">
                <span
                    class="font-medium"
                    :class="
                        row.quantity > 0 ? 'text-emerald-600' : 'text-red-600'
                    "
                    >{{ row.quantity > 0 ? '+' : '' }}{{ row.quantity }}</span
                >
            </template>
            <template #cell-unit_cost="{ row }">{{
                formatMoney(row.unit_cost)
            }}</template>
        </DataTable>
    </div>
</template>
