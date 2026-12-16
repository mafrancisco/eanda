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
import { create, edit, index, show, status } from '@/routes/suppliers';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    code: string;
    name: string;
    contact_person: string | null;
    phone: string | null;
    payment_terms: string | null;
    products: number;
    is_active: boolean;
};

const props = defineProps<{
    suppliers: Paginated<Row>;
    filters: { search?: string; status?: string };
    can: { manage: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Suppliers', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    status: props.filters.status ?? null,
});

const columns = [
    { key: 'name', label: 'Supplier' },
    { key: 'contact', label: 'Contact', hideOnMobile: true },
    { key: 'payment_terms', label: 'Payment terms', hideOnMobile: true },
    { key: 'products', label: 'Products', class: 'text-right' },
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
    <Head title="Suppliers" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Suppliers"
            description="Who you buy from, and what each one sells."
        >
            <template v-if="can.manage" #actions>
                <Button as-child>
                    <Link :href="create()"><Plus /> Add supplier</Link>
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
                    placeholder="Search name, code, contact or phone"
                    class="pl-9"
                />
            </div>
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
            :rows="suppliers"
            empty-title="No suppliers found"
            empty-description="Add a supplier, or change the filters."
        >
            <template #cell-name="{ row }">
                <Link
                    :href="show(row.id)"
                    class="font-medium hover:underline"
                    >{{ row.name }}</Link
                >
                <p class="text-xs text-muted-foreground">{{ row.code }}</p>
            </template>
            <template #cell-contact="{ row }">
                {{ row.contact_person ?? '—' }}
                <p v-if="row.phone" class="text-xs text-muted-foreground">
                    {{ row.phone }}
                </p>
            </template>
            <template #cell-payment_terms="{ row }">{{
                row.payment_terms ?? '—'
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
