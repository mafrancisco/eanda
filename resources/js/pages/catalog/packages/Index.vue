<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Pencil, Plus, Power } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { formatMoney } from '@/lib/format';
import { create, edit, index, status } from '@/routes/catalog/packages';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    code: string;
    name: string;
    price: string;
    items_count: number;
    is_active: boolean;
};

const props = defineProps<{
    packages: Paginated<Row>;
    can: { manage: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Packages', href: index() }] },
});

const columns = [
    { key: 'name', label: 'Package' },
    { key: 'items_count', label: 'Items', hideOnMobile: true },
    { key: 'price', label: 'Price', class: 'text-right' },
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
    <Head title="Service packages" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Service packages"
            description="Bundles of services and parts sold together at one price."
        >
            <template #actions>
                <Button v-if="can.manage" as-child>
                    <Link :href="create()"><Plus /> Add package</Link>
                </Button>
            </template>
        </PageHeader>

        <DataTable
            :columns="columns"
            :rows="packages"
            empty-title="No packages yet"
            empty-description="Create a package from existing services and products."
        >
            <template #cell-name="{ row }">
                <p class="font-medium">{{ row.name }}</p>
                <p class="text-xs text-muted-foreground">{{ row.code }}</p>
            </template>
            <template #cell-price="{ row }">{{
                formatMoney(row.price)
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
