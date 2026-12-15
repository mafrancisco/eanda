<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Pencil, Plus, Search } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { create, edit, index, show } from '@/routes/customers';
import type { Paginated } from '@/types';

type CustomerRow = {
    id: number;
    customer_code: string;
    full_name: string;
    phone: string;
    email: string | null;
    repairs_count: number;
    is_repeat: boolean;
    can: { update: boolean };
};

defineOptions({
    layout: { breadcrumbs: [{ title: 'Customers', href: index() }] },
});

const props = defineProps<{
    customers: Paginated<CustomerRow>;
    filters: { search?: string | null };
    can: { create: boolean };
}>();

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
});

const columns = [
    { key: 'full_name', label: 'Customer' },
    { key: 'phone', label: 'Phone' },
    { key: 'email', label: 'Email', hideOnMobile: true },
    { key: 'repairs_count', label: 'Repairs', hideOnMobile: true },
    { key: 'actions', label: '', class: 'text-right' },
];
</script>

<template>
    <Head title="Customers" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Customers"
            description="People who bring devices for repair or buy from your branches."
        >
            <template #actions>
                <Button v-if="can.create" as-child>
                    <Link :href="create()"><Plus /> Add customer</Link>
                </Button>
            </template>
        </PageHeader>

        <div class="relative max-w-md">
            <Search
                class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
            />
            <Input
                v-model="filters.search"
                placeholder="Search name, phone, code or email"
                class="pl-9"
            />
        </div>

        <DataTable
            :columns="columns"
            :rows="customers"
            empty-title="No customers found"
            empty-description="Register a customer, or change the search."
        >
            <template #cell-full_name="{ row }">
                <Link
                    :href="show(row.id)"
                    class="font-medium hover:underline"
                    >{{ row.full_name }}</Link
                >
                <span
                    v-if="row.is_repeat"
                    class="ml-2 rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-800 dark:bg-indigo-500/15 dark:text-indigo-300"
                    >Repeat</span
                >
                <p class="text-xs text-muted-foreground">
                    {{ row.customer_code }}
                </p>
            </template>
            <template #cell-email="{ row }">{{ row.email ?? '—' }}</template>
            <template #cell-actions="{ row }">
                <div class="flex justify-end">
                    <Button
                        v-if="row.can.update"
                        variant="ghost"
                        size="icon-sm"
                        as-child
                        :aria-label="`Edit ${row.full_name}`"
                    >
                        <Link :href="edit(row.id)"><Pencil /></Link>
                    </Button>
                </div>
            </template>
        </DataTable>
    </div>
</template>
