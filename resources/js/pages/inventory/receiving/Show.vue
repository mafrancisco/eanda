<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import DataTable from '@/components/app/DataTable.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Card, CardContent } from '@/components/ui/card';
import { formatDateTime, formatMoney } from '@/lib/format';
import { index } from '@/routes/inventory/receiving';

const props = defineProps<{
    receipt: {
        id: number;
        receipt_number: string;
        received_at: string;
        branch: string;
        supplier: string | null;
        supplier_invoice_no: string | null;
        reason: string | null;
        notes: string | null;
        by: string;
        items: {
            id: number;
            sku: string;
            name: string;
            quantity: number;
            unit_cost: string | null;
            line_total: string | null;
        }[];
    };
    can: { cost: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Stock receiving', href: index() }] },
});

const columns = [
    { key: 'name', label: 'Product' },
    { key: 'quantity', label: 'Quantity', class: 'text-right' },
    ...(props.can.cost
        ? [
              { key: 'unit_cost', label: 'Unit cost', class: 'text-right' },
              { key: 'line_total', label: 'Total', class: 'text-right' },
          ]
        : []),
];
</script>

<template>
    <Head :title="receipt.receipt_number" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="receipt.receipt_number"
            :description="`Received at ${receipt.branch} on ${formatDateTime(receipt.received_at)} by ${receipt.by}.`"
        />

        <Card>
            <CardContent class="grid gap-3 p-4 text-sm sm:grid-cols-2">
                <div>
                    <p class="text-xs text-muted-foreground">Supplier</p>
                    <p>{{ receipt.supplier ?? '—' }}</p>
                </div>
                <div>
                    <p class="text-xs text-muted-foreground">
                        Supplier invoice
                    </p>
                    <p>{{ receipt.supplier_invoice_no ?? '—' }}</p>
                </div>
                <div class="sm:col-span-2">
                    <p class="text-xs text-muted-foreground">Reason</p>
                    <p>{{ receipt.reason ?? '—' }}</p>
                </div>
                <div v-if="receipt.notes" class="sm:col-span-2">
                    <p class="text-xs text-muted-foreground">Notes</p>
                    <p>{{ receipt.notes }}</p>
                </div>
            </CardContent>
        </Card>

        <DataTable :columns="columns" :rows="receipt.items">
            <template #cell-name="{ row }">
                <p class="font-medium">{{ row.name }}</p>
                <p class="text-xs text-muted-foreground">{{ row.sku }}</p>
            </template>
            <template #cell-unit_cost="{ row }">{{
                formatMoney(row.unit_cost)
            }}</template>
            <template #cell-line_total="{ row }">{{
                formatMoney(row.line_total)
            }}</template>
        </DataTable>
    </div>
</template>
