<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Pencil, Plus, Power, Search } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatMoney } from '@/lib/format';
import { create, edit, index, status } from '@/routes/catalog/products';
import { index as categoriesIndex } from '@/routes/catalog/product-categories';
import { index as devicesIndex } from '@/routes/catalog/devices';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    sku: string;
    barcode: string | null;
    name: string;
    brand: string | null;
    category: string;
    selling_price: string;
    cost_price: string | null;
    is_active: boolean;
    image_url: string | null;
};

const props = defineProps<{
    products: Paginated<Row>;
    filters: { search?: string; category?: string | number; status?: string };
    categories: { value: number; label: string }[];
    can: { manage: boolean; viewCost: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Products', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    category: props.filters.category ?? null,
    status: props.filters.status ?? null,
});

const columns = [
    { key: 'name', label: 'Product' },
    { key: 'category', label: 'Category', hideOnMobile: true },
    { key: 'selling_price', label: 'Price', class: 'text-right' },
    ...(props.can.viewCost
        ? [
              {
                  key: 'cost_price',
                  label: 'Default cost',
                  class: 'text-right',
                  hideOnMobile: true,
              },
          ]
        : []),
    { key: 'status', label: 'Status' },
    ...(props.can.manage
        ? [{ key: 'actions', label: '', class: 'text-right' }]
        : []),
];

function toggle(row: Row): void {
    router.patch(
        status.url(row.id),
        { is_active: !row.is_active },
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head title="Products" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Products"
            description="Parts and accessories shared by every branch. Stock is tracked per branch."
        >
            <template #actions>
                <Button variant="outline" as-child>
                    <Link :href="categoriesIndex()">Categories</Link>
                </Button>
                <Button variant="outline" as-child>
                    <Link :href="devicesIndex()">Device models</Link>
                </Button>
                <Button v-if="can.manage" as-child>
                    <Link :href="create()"><Plus /> Add product</Link>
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
                class="sm:w-40"
                placeholder="All statuses"
                :options="[
                    { value: 'active', label: 'Active' },
                    { value: 'inactive', label: 'Inactive' },
                ]"
            />
        </div>

        <DataTable
            :columns="columns"
            :rows="products"
            empty-title="No products found"
            empty-description="Add a product, or change the filters."
        >
            <template #cell-name="{ row }">
                <div class="flex items-center gap-3">
                    <img
                        v-if="row.image_url"
                        :src="row.image_url"
                        :alt="row.name"
                        class="size-10 rounded-md border object-cover"
                    />
                    <div>
                        <p class="font-medium">{{ row.name }}</p>
                        <p class="text-xs text-muted-foreground">
                            {{ row.sku
                            }}{{ row.barcode ? ` · ${row.barcode}` : '' }}
                        </p>
                    </div>
                </div>
            </template>
            <template #cell-selling_price="{ row }">{{
                formatMoney(row.selling_price)
            }}</template>
            <template #cell-cost_price="{ row }">{{
                formatMoney(row.cost_price)
            }}</template>
            <template #cell-status="{ row }">
                <StatusBadge :active="row.is_active" />
            </template>
            <template #cell-actions="{ row }">
                <div class="flex justify-end gap-1">
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        as-child
                        :aria-label="`Edit ${row.name}`"
                    >
                        <Link :href="edit(row.id)"><Pencil /></Link>
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        :aria-label="
                            row.is_active
                                ? `Deactivate ${row.name}`
                                : `Activate ${row.name}`
                        "
                        @click="toggle(row)"
                    >
                        <Power
                            :class="
                                row.is_active
                                    ? 'text-destructive'
                                    : 'text-emerald-600'
                            "
                        />
                    </Button>
                </div>
            </template>
        </DataTable>
    </div>
</template>
