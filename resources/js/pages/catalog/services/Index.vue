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
import { index as packagesIndex } from '@/routes/catalog/packages';
import { index as categoriesIndex } from '@/routes/catalog/service-categories';
import { create, edit, index, status } from '@/routes/catalog/services';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    code: string;
    name: string;
    category: string | null;
    standard_price: string;
    estimated_minutes: number | null;
    warranty_days: number | null;
    is_active: boolean;
};

const props = defineProps<{
    services: Paginated<Row>;
    filters: { search?: string; category?: string | number; status?: string };
    categories: { value: number; label: string }[];
    can: { manage: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Services', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    category: props.filters.category ?? null,
    status: props.filters.status ?? null,
});

const columns = [
    { key: 'name', label: 'Service' },
    { key: 'category', label: 'Category', hideOnMobile: true },
    { key: 'standard_price', label: 'Price', class: 'text-right' },
    { key: 'estimated_minutes', label: 'Duration', hideOnMobile: true },
    { key: 'warranty_days', label: 'Warranty', hideOnMobile: true },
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
    <Head title="Services" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Services"
            description="Repair and other services with standard prices. Price changes affect new lines only."
        >
            <template #actions>
                <Button variant="outline" as-child
                    ><Link :href="categoriesIndex()">Categories</Link></Button
                >
                <Button variant="outline" as-child
                    ><Link :href="packagesIndex()">Packages</Link></Button
                >
                <Button v-if="can.manage" as-child>
                    <Link :href="create()"><Plus /> Add service</Link>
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
                    placeholder="Search name or code"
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
            :rows="services"
            empty-title="No services found"
            empty-description="Add a service, or change the filters."
        >
            <template #cell-name="{ row }">
                <p class="font-medium">{{ row.name }}</p>
                <p class="text-xs text-muted-foreground">{{ row.code }}</p>
            </template>
            <template #cell-category="{ row }">{{
                row.category ?? '—'
            }}</template>
            <template #cell-standard_price="{ row }">{{
                formatMoney(row.standard_price)
            }}</template>
            <template #cell-estimated_minutes="{ row }">{{
                row.estimated_minutes ? `${row.estimated_minutes} min` : '—'
            }}</template>
            <template #cell-warranty_days="{ row }">{{
                row.warranty_days !== null
                    ? `${row.warranty_days} days`
                    : 'Default'
            }}</template>
            <template #cell-status="{ row }"
                ><StatusBadge :active="row.is_active"
            /></template>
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
