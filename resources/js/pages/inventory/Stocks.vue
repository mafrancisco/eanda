<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { History, Search } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatMoney } from '@/lib/format';
import { index } from '@/routes/inventory/stocks';
import { index as movementsIndex } from '@/routes/inventory/movements';
import type { Paginated } from '@/types';

type State = 'in' | 'low' | 'out';
type Row = {
    id: number;
    sku: string;
    name: string;
    unit: string;
    reorder_level: number;
    available: number;
    on_hand: number | null;
    reserved: number | null;
    avg_cost: string | null;
    value: string | null;
    state: State;
    breakdown: { code: string; quantity: number }[] | null;
};

const props = defineProps<{
    products: Paginated<Row>;
    summary: {
        products: number;
        units: number;
        value: string | null;
        low: number;
        out: number;
    };
    filters: { search?: string; category?: string | number; status?: string };
    categories: { value: number; label: string }[];
    scope: { consolidated: boolean; branch: string | null };
    can: { detail: boolean; cost: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Stock overview', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    category: props.filters.category ?? null,
    status: props.filters.status ?? null,
});

const columns = [
    { key: 'name', label: 'Product' },
    { key: 'state', label: 'Level' },
    ...(props.can.detail
        ? [
              { key: 'on_hand', label: 'On hand', class: 'text-right' },
              {
                  key: 'reserved',
                  label: 'Reserved',
                  class: 'text-right',
                  hideOnMobile: true,
              },
          ]
        : []),
    { key: 'available', label: 'Available', class: 'text-right' },
    {
        key: 'reorder_level',
        label: 'Reorder at',
        class: 'text-right',
        hideOnMobile: true,
    },
    ...(props.can.cost
        ? [
              {
                  key: 'avg_cost',
                  label: 'Avg cost',
                  class: 'text-right',
                  hideOnMobile: true,
              },
              { key: 'value', label: 'Value', class: 'text-right' },
          ]
        : []),
    ...(props.can.detail
        ? [{ key: 'actions', label: '', class: 'text-right' }]
        : []),
];

const stateLabel: Record<State, string> = {
    in: 'In stock',
    low: 'Low',
    out: 'Out of stock',
};
const stateClass: Record<State, string> = {
    in: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    low: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    out: 'bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300',
};
</script>

<template>
    <Head title="Stock overview" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Stock overview"
            :description="
                scope.consolidated
                    ? 'All branches combined.'
                    : `Stock in ${scope.branch}. Use the branch switcher to look at another branch.`
            "
        >
            <template v-if="can.detail" #actions>
                <Button variant="outline" as-child>
                    <Link :href="movementsIndex()">Movement history</Link>
                </Button>
            </template>
        </PageHeader>

        <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
            <Card>
                <CardContent class="p-4">
                    <p class="text-xs text-muted-foreground">Products</p>
                    <p class="text-2xl font-semibold">{{ summary.products }}</p>
                </CardContent>
            </Card>
            <Card v-if="can.detail">
                <CardContent class="p-4">
                    <p class="text-xs text-muted-foreground">Units on hand</p>
                    <p class="text-2xl font-semibold">{{ summary.units }}</p>
                </CardContent>
            </Card>
            <Card v-if="can.cost">
                <CardContent class="p-4">
                    <p class="text-xs text-muted-foreground">Stock value</p>
                    <p class="text-2xl font-semibold">
                        {{ formatMoney(summary.value) }}
                    </p>
                </CardContent>
            </Card>
            <Card>
                <CardContent class="p-4">
                    <p class="text-xs text-muted-foreground">Low stock</p>
                    <p class="text-2xl font-semibold text-amber-600">
                        {{ summary.low }}
                    </p>
                </CardContent>
            </Card>
            <Card>
                <CardContent class="p-4">
                    <p class="text-xs text-muted-foreground">Out of stock</p>
                    <p class="text-2xl font-semibold text-red-600">
                        {{ summary.out }}
                    </p>
                </CardContent>
            </Card>
        </div>

        <div class="flex flex-col gap-2 sm:flex-row">
            <div class="relative flex-1">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    placeholder="Search name, SKU, barcode or brand"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.category"
                class="sm:w-52"
                placeholder="All categories"
                :options="categories"
            />
            <NativeSelect
                v-model="filters.status"
                class="sm:w-44"
                placeholder="All levels"
                :options="[
                    { value: 'in', label: 'In stock' },
                    { value: 'low', label: 'Low stock' },
                    { value: 'out', label: 'Out of stock' },
                    { value: 'reorder', label: 'Needs reordering' },
                ]"
            />
        </div>

        <DataTable
            :columns="columns"
            :rows="products"
            empty-title="No products found"
            empty-description="Add products in the catalog, or change the filters."
        >
            <template #cell-name="{ row }">
                <p class="font-medium">{{ row.name }}</p>
                <p class="text-xs text-muted-foreground">{{ row.sku }}</p>
                <p
                    v-if="row.breakdown?.length"
                    class="mt-0.5 text-xs text-muted-foreground"
                >
                    {{
                        row.breakdown
                            .map(
                                (b: { code: string; quantity: number }) =>
                                    `${b.code} ${b.quantity}`,
                            )
                            .join(' · ')
                    }}
                </p>
            </template>
            <template #cell-state="{ row }">
                <span
                    class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="stateClass[row.state as State]"
                    >{{ stateLabel[row.state as State] }}</span
                >
            </template>
            <template #cell-avg_cost="{ row }">{{
                formatMoney(row.avg_cost)
            }}</template>
            <template #cell-value="{ row }">{{
                formatMoney(row.value)
            }}</template>
            <template #cell-actions="{ row }">
                <Button
                    variant="ghost"
                    size="icon-sm"
                    as-child
                    :aria-label="`Movement history for ${row.name}`"
                >
                    <Link :href="movementsIndex({ query: { product: row.id } })"
                        ><History
                    /></Link>
                </Button>
            </template>
        </DataTable>
    </div>
</template>
