<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime, formatMoney } from '@/lib/format';
import { index as posIndex } from '@/routes/pos';
import { index } from '@/routes/transactions';

type Status = 'open' | 'completed' | 'voided';

defineProps<{
    transaction: {
        id: number;
        transaction_number: string;
        type: string;
        status: Status;
        branch: string;
        cashier: string;
        customer: {
            id: number;
            customer_code: string;
            full_name: string;
            phone: string;
        } | null;
        at: string;
        subtotal: string;
        discount_total: string;
        tax_total: string;
        grand_total: string;
        amount_paid: string;
        refunded_total: string;
        balance: string;
        discount_reason: string | null;
        notes: string | null;
        repair_job_id: number | null;
        prices_include_tax: boolean;
        items: {
            id: number;
            description: string;
            sku: string | null;
            quantity: number;
            unit_price: string;
            discount_amount: string;
            tax_amount: string;
            line_total: string;
        }[];
        payments: {
            id: number;
            payment_number: string;
            method: string;
            amount: string;
            tendered: string | null;
            change_given: string | null;
            reference_no: string | null;
            status: string;
            by: string;
            at: string;
        }[];
        void: {
            reason: string;
            by: string;
            authorized_by: string;
            at: string;
        } | null;
    };
    can: { pos: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Transactions', href: index() }] },
});

const statusLabel: Record<Status, string> = {
    open: 'Open',
    completed: 'Completed',
    voided: 'Voided',
};
const columns = [
    { key: 'description', label: 'Item' },
    { key: 'quantity', label: 'Qty', class: 'text-right' },
    { key: 'unit_price', label: 'Price', class: 'text-right' },
    {
        key: 'discount_amount',
        label: 'Discount',
        class: 'text-right',
        hideOnMobile: true,
    },
    { key: 'line_total', label: 'Total', class: 'text-right' },
];
</script>

<template>
    <Head :title="transaction.transaction_number" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="transaction.transaction_number"
            :description="`${statusLabel[transaction.status]} · ${transaction.branch} · ${formatDateTime(transaction.at)}`"
        >
            <template v-if="can.pos" #actions>
                <Button variant="outline" as-child
                    ><Link :href="posIndex()"><Plus /> New sale</Link></Button
                >
            </template>
        </PageHeader>

        <Alert v-if="transaction.void" variant="destructive">
            <AlertDescription>
                Voided by {{ transaction.void.by }}, approved by
                {{ transaction.void.authorized_by }} on
                {{ formatDateTime(transaction.void.at) }}:
                {{ transaction.void.reason }}
            </AlertDescription>
        </Alert>

        <Card>
            <CardContent class="grid gap-3 p-4 text-sm sm:grid-cols-3">
                <div>
                    <p class="text-xs text-muted-foreground">Customer</p>
                    <p>{{ transaction.customer?.full_name ?? 'Walk-in' }}</p>
                </div>
                <div>
                    <p class="text-xs text-muted-foreground">Cashier</p>
                    <p>{{ transaction.cashier }}</p>
                </div>
                <div v-if="transaction.discount_reason">
                    <p class="text-xs text-muted-foreground">
                        Discount or price reason
                    </p>
                    <p>{{ transaction.discount_reason }}</p>
                </div>
                <div v-if="transaction.notes" class="sm:col-span-3">
                    <p class="text-xs text-muted-foreground">Notes</p>
                    <p>{{ transaction.notes }}</p>
                </div>
            </CardContent>
        </Card>

        <DataTable :columns="columns" :rows="transaction.items">
            <template #cell-description="{ row }">
                <p class="font-medium">{{ row.description }}</p>
                <p v-if="row.sku" class="text-xs text-muted-foreground">
                    {{ row.sku }}
                </p>
            </template>
            <template #cell-unit_price="{ row }">{{
                formatMoney(row.unit_price)
            }}</template>
            <template #cell-discount_amount="{ row }">{{
                Number(row.discount_amount) > 0
                    ? `− ${formatMoney(row.discount_amount)}`
                    : '—'
            }}</template>
            <template #cell-line_total="{ row }">{{
                formatMoney(row.line_total)
            }}</template>
        </DataTable>

        <dl class="ml-auto grid w-full max-w-sm gap-1 text-sm">
            <div class="flex justify-between">
                <dt class="text-muted-foreground">Subtotal</dt>
                <dd>{{ formatMoney(transaction.subtotal) }}</dd>
            </div>
            <div
                v-if="Number(transaction.discount_total) > 0"
                class="flex justify-between"
            >
                <dt class="text-muted-foreground">Discount</dt>
                <dd>− {{ formatMoney(transaction.discount_total) }}</dd>
            </div>
            <div
                v-if="Number(transaction.tax_total) > 0"
                class="flex justify-between"
            >
                <dt class="text-muted-foreground">
                    Tax {{ transaction.prices_include_tax ? '(included)' : '' }}
                </dt>
                <dd>{{ formatMoney(transaction.tax_total) }}</dd>
            </div>
            <div class="flex justify-between border-t pt-1 font-semibold">
                <dt>Total</dt>
                <dd>{{ formatMoney(transaction.grand_total) }}</dd>
            </div>
            <div class="flex justify-between">
                <dt class="text-muted-foreground">Paid</dt>
                <dd>{{ formatMoney(transaction.amount_paid) }}</dd>
            </div>
            <div
                v-if="Number(transaction.refunded_total) > 0"
                class="flex justify-between"
            >
                <dt class="text-muted-foreground">Refunded</dt>
                <dd>{{ formatMoney(transaction.refunded_total) }}</dd>
            </div>
            <div
                v-if="transaction.status !== 'voided'"
                class="flex justify-between font-medium"
            >
                <dt>Balance</dt>
                <dd>{{ formatMoney(transaction.balance) }}</dd>
            </div>
        </dl>

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Payments</CardTitle></CardHeader
            >
            <CardContent>
                <p
                    v-if="!transaction.payments.length"
                    class="text-sm text-muted-foreground"
                >
                    No payments yet.
                </p>
                <div v-else class="divide-y text-sm">
                    <div
                        v-for="p in transaction.payments"
                        :key="p.id"
                        class="flex flex-wrap justify-between gap-2 py-2"
                        :class="{
                            'text-muted-foreground line-through':
                                p.status === 'reversed',
                        }"
                    >
                        <span>
                            <span class="font-medium">{{
                                formatMoney(p.amount)
                            }}</span>
                            · {{ p.method }}
                            <template v-if="p.reference_no">
                                · {{ p.reference_no }}</template
                            >
                            <template v-if="Number(p.change_given) > 0">
                                · change
                                {{ formatMoney(p.change_given) }}</template
                            >
                        </span>
                        <span class="text-muted-foreground"
                            >{{ p.payment_number }} · {{ p.by }} ·
                            {{ formatDateTime(p.at) }}</span
                        >
                    </div>
                </div>
            </CardContent>
        </Card>
    </div>
</template>
