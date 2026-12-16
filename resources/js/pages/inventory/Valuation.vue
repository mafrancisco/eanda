<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import DataTable from '@/components/app/DataTable.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Card, CardContent } from '@/components/ui/card';
import { formatMoney } from '@/lib/format';
import { index } from '@/routes/inventory/valuation';

type Line = { name: string; products: number; units: number; value: string };

defineProps<{
    byCategory: Line[];
    byBranch: Line[];
    total: { units: number; value: string };
    negativeStockRows: number;
    scope: { consolidated: boolean; branch: string | null };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Stock valuation', href: index() }] },
});

const columns = (label: string) => [
    { key: 'name', label },
    {
        key: 'products',
        label: 'Products',
        class: 'text-right',
        hideOnMobile: true,
    },
    { key: 'units', label: 'Units', class: 'text-right' },
    { key: 'value', label: 'Value', class: 'text-right' },
];
</script>

<template>
    <Head title="Stock valuation" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Stock valuation"
            :description="
                (scope.consolidated
                    ? 'All branches combined. '
                    : `Stock in ${scope.branch}. `) +
                'Value is quantity on hand times average cost.'
            "
        />

        <Alert v-if="negativeStockRows > 0" variant="destructive">
            <AlertDescription>
                {{ negativeStockRows }} product(s) have negative stock, which
                lowers the total. Correct them with a stock adjustment or count.
            </AlertDescription>
        </Alert>

        <div class="grid grid-cols-2 gap-3 lg:max-w-xl">
            <Card>
                <CardContent class="p-4">
                    <p class="text-xs text-muted-foreground">Total value</p>
                    <p class="text-2xl font-semibold">
                        {{ formatMoney(total.value) }}
                    </p>
                </CardContent>
            </Card>
            <Card>
                <CardContent class="p-4">
                    <p class="text-xs text-muted-foreground">Units on hand</p>
                    <p class="text-2xl font-semibold">{{ total.units }}</p>
                </CardContent>
            </Card>
        </div>

        <section class="space-y-2">
            <h2 class="text-base font-semibold">By category</h2>
            <DataTable
                :columns="columns('Category')"
                :rows="byCategory"
                row-key="name"
                empty-title="No stock yet"
                empty-description="Receive stock to see its value here."
            >
                <template #cell-value="{ row }">{{
                    formatMoney(row.value)
                }}</template>
            </DataTable>
        </section>

        <section v-if="byBranch.length" class="space-y-2">
            <h2 class="text-base font-semibold">By branch</h2>
            <DataTable
                :columns="columns('Branch')"
                :rows="byBranch"
                row-key="name"
            >
                <template #cell-value="{ row }">{{
                    formatMoney(row.value)
                }}</template>
            </DataTable>
        </section>
    </div>
</template>
