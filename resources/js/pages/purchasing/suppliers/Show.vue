<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Pencil, Search, Trash2 } from '@lucide/vue';
import { useDebounceFn } from '@vueuse/core';
import { ref, watch } from 'vue';
import ConfirmDialog from '@/components/app/ConfirmDialog.vue';
import DataTable from '@/components/app/DataTable.vue';
import FormField from '@/components/app/FormField.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDateTime, formatMoney } from '@/lib/format';
import { show as receiptShow } from '@/routes/inventory/receiving';
import { search as productSearch } from '@/routes/inventory/products';
import { edit, index } from '@/routes/suppliers';
import {
    remove as removeProduct,
    save as saveProduct,
} from '@/routes/suppliers/products';

type Line = {
    product_id: number;
    sku: string;
    name: string;
    supplier_sku: string | null;
    last_cost: string | null;
    lead_time_days: number | null;
};

const props = defineProps<{
    supplier: {
        id: number;
        code: string;
        name: string;
        contact_person: string | null;
        phone: string | null;
        email: string | null;
        address: string | null;
        payment_terms: string | null;
        notes: string | null;
        is_active: boolean;
        catalog: Line[];
    };
    receipts: {
        id: number;
        receipt_number: string;
        received_at: string;
        branch: string;
        units: number;
        supplier_invoice_no: string | null;
    }[];
    can: { manage: boolean; cost: boolean; history: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Suppliers', href: index() }] },
});

// Adding or changing a line in the catalog.
const form = useForm({
    product_id: null as number | null,
    supplier_sku: '',
    last_cost: '',
    lead_time_days: '' as number | string,
});
const picked = ref<{ name: string; sku: string } | null>(null);
const query = ref('');
const results = ref<
    { id: number; sku: string; name: string; cost_price: string | null }[]
>([]);
const removing = ref<Line | null>(null);
const confirming = ref(false);

function askRemove(line: Line): void {
    removing.value = line;
    confirming.value = true;
}

const find = useDebounceFn(async () => {
    if (query.value.trim().length < 2) {
        results.value = [];

        return;
    }

    const response = await fetch(
        `${productSearch.url()}?${new URLSearchParams({ q: query.value })}`,
        { headers: { Accept: 'application/json' } },
    );
    results.value = response.ok ? (await response.json()).products : [];
}, 300);
watch(query, find);

function choose(p: {
    id: number;
    sku: string;
    name: string;
    cost_price: string | null;
}): void {
    form.product_id = p.id;
    form.last_cost = form.last_cost || (p.cost_price ?? '');
    picked.value = { name: p.name, sku: p.sku };
    query.value = '';
    results.value = [];
}

function editLine(line: Line): void {
    form.product_id = line.product_id;
    form.supplier_sku = line.supplier_sku ?? '';
    form.last_cost = line.last_cost ?? '';
    form.lead_time_days = line.lead_time_days ?? '';
    picked.value = { name: line.name, sku: line.sku };
}

function reset(): void {
    form.reset();
    form.clearErrors();
    picked.value = null;
}

function saveLine(): void {
    form.transform((d) => ({
        ...d,
        lead_time_days: d.lead_time_days === '' ? null : d.lead_time_days,
    })).post(saveProduct.url(props.supplier.id), {
        preserveScroll: true,
        onSuccess: reset,
    });
}

function confirmRemove(): void {
    if (!removing.value) {
        return;
    }

    router.delete(
        removeProduct.url({
            supplier: props.supplier.id,
            product: removing.value.product_id,
        }),
        {
            preserveScroll: true,
            onFinish: () => {
                confirming.value = false;
                removing.value = null;
            },
        },
    );
}

const columns = [
    { key: 'name', label: 'Product' },
    { key: 'supplier_sku', label: 'Their SKU', hideOnMobile: true },
    ...(props.can.cost
        ? [{ key: 'last_cost', label: 'Last cost', class: 'text-right' }]
        : []),
    {
        key: 'lead_time_days',
        label: 'Lead time',
        class: 'text-right',
        hideOnMobile: true,
    },
    ...(props.can.manage
        ? [{ key: 'actions', label: '', class: 'text-right' }]
        : []),
];
</script>

<template>
    <Head :title="supplier.name" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader :title="supplier.name" :description="supplier.code">
            <template #actions>
                <StatusBadge :active="supplier.is_active" />
                <Button v-if="can.manage" variant="outline" as-child>
                    <Link :href="edit(supplier.id)"><Pencil /> Edit</Link>
                </Button>
            </template>
        </PageHeader>

        <Card>
            <CardContent
                class="grid gap-3 p-4 text-sm sm:grid-cols-2 lg:grid-cols-3"
            >
                <div>
                    <p class="text-xs text-muted-foreground">Contact</p>
                    <p>{{ supplier.contact_person ?? '—' }}</p>
                </div>
                <div>
                    <p class="text-xs text-muted-foreground">Phone</p>
                    <p>{{ supplier.phone ?? '—' }}</p>
                </div>
                <div>
                    <p class="text-xs text-muted-foreground">Email</p>
                    <p>{{ supplier.email ?? '—' }}</p>
                </div>
                <div>
                    <p class="text-xs text-muted-foreground">Payment terms</p>
                    <p>{{ supplier.payment_terms ?? '—' }}</p>
                </div>
                <div class="sm:col-span-2">
                    <p class="text-xs text-muted-foreground">Address</p>
                    <p>{{ supplier.address ?? '—' }}</p>
                </div>
                <div v-if="supplier.notes" class="sm:col-span-2 lg:col-span-3">
                    <p class="text-xs text-muted-foreground">Notes</p>
                    <p>{{ supplier.notes }}</p>
                </div>
            </CardContent>
        </Card>

        <section class="space-y-3">
            <h2 class="text-base font-semibold">What they sell</h2>
            <DataTable
                :columns="columns"
                :rows="supplier.catalog"
                row-key="product_id"
                empty-title="Nothing in the catalog yet"
                empty-description="Add the products this supplier sells. Receiving stock from them keeps the last cost up to date."
            >
                <template #cell-name="{ row }">
                    <p class="font-medium">{{ row.name }}</p>
                    <p class="text-xs text-muted-foreground">{{ row.sku }}</p>
                </template>
                <template #cell-supplier_sku="{ row }">{{
                    row.supplier_sku ?? '—'
                }}</template>
                <template #cell-last_cost="{ row }">{{
                    formatMoney(row.last_cost)
                }}</template>
                <template #cell-lead_time_days="{ row }">{{
                    row.lead_time_days === null
                        ? '—'
                        : `${row.lead_time_days} days`
                }}</template>
                <template #cell-actions="{ row }">
                    <div class="flex justify-end gap-1">
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            :aria-label="`Edit ${row.name}`"
                            @click="editLine(row)"
                            ><Pencil
                        /></Button>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            :aria-label="`Remove ${row.name}`"
                            @click="askRemove(row)"
                            ><Trash2 class="text-destructive"
                        /></Button>
                    </div>
                </template>
            </DataTable>

            <Card v-if="can.manage">
                <CardHeader
                    ><CardTitle class="text-base"
                        >Add or change a product</CardTitle
                    ></CardHeader
                >
                <CardContent>
                    <form
                        class="grid max-w-3xl gap-4 sm:grid-cols-3"
                        @submit.prevent="saveLine"
                    >
                        <div class="relative sm:col-span-3">
                            <Search
                                class="absolute top-[0.65rem] left-3 size-4 text-muted-foreground"
                            />
                            <Input
                                v-model="query"
                                class="pl-9"
                                placeholder="Search a product to add it"
                                autocomplete="off"
                            />
                            <ul
                                v-if="results.length"
                                class="absolute z-10 mt-1 w-full overflow-hidden rounded-md border bg-popover shadow-md"
                            >
                                <li v-for="p in results" :key="p.id">
                                    <button
                                        type="button"
                                        class="w-full px-3 py-2 text-left text-sm hover:bg-muted"
                                        @click="choose(p)"
                                    >
                                        <span class="font-medium">{{
                                            p.name
                                        }}</span>
                                        <span
                                            class="block text-xs text-muted-foreground"
                                            >{{ p.sku }}</span
                                        >
                                    </button>
                                </li>
                            </ul>
                            <p v-if="picked" class="mt-2 text-sm">
                                Selected:
                                <span class="font-medium">{{
                                    picked.name
                                }}</span>
                                ({{ picked.sku }})
                            </p>
                            <p
                                v-if="form.errors.product_id"
                                class="mt-1 text-sm text-destructive"
                            >
                                {{ form.errors.product_id }}
                            </p>
                        </div>
                        <FormField
                            label="Their SKU"
                            for="supplier_sku"
                            :error="form.errors.supplier_sku"
                        >
                            <Input
                                id="supplier_sku"
                                v-model="form.supplier_sku"
                                maxlength="60"
                            />
                        </FormField>
                        <FormField
                            label="Cost per unit"
                            for="last_cost"
                            :error="form.errors.last_cost"
                            required
                        >
                            <Input
                                id="last_cost"
                                v-model="form.last_cost"
                                inputmode="decimal"
                            />
                        </FormField>
                        <FormField
                            label="Lead time (days)"
                            for="lead_time_days"
                            :error="form.errors.lead_time_days"
                        >
                            <Input
                                id="lead_time_days"
                                v-model="form.lead_time_days"
                                type="number"
                                min="0"
                                max="365"
                            />
                        </FormField>
                        <div class="flex gap-2 sm:col-span-3">
                            <Button
                                type="submit"
                                :disabled="form.processing || !form.product_id"
                            >
                                <Spinner v-if="form.processing" />
                                Save to catalog
                            </Button>
                            <Button
                                v-if="form.product_id"
                                type="button"
                                variant="outline"
                                @click="reset"
                                >Clear</Button
                            >
                        </div>
                    </form>
                </CardContent>
            </Card>
        </section>

        <section v-if="can.history" class="space-y-3">
            <h2 class="text-base font-semibold">Recent receipts</h2>
            <DataTable
                :columns="[
                    { key: 'receipt_number', label: 'Receipt' },
                    { key: 'units', label: 'Units', class: 'text-right' },
                    {
                        key: 'supplier_invoice_no',
                        label: 'Invoice',
                        hideOnMobile: true,
                    },
                ]"
                :rows="receipts"
                empty-title="No receipts yet"
                empty-description="Stock received from this supplier shows up here."
            >
                <template #cell-receipt_number="{ row }">
                    <Link
                        :href="receiptShow(row.id)"
                        class="font-medium hover:underline"
                        >{{ row.receipt_number }}</Link
                    >
                    <p class="text-xs text-muted-foreground">
                        {{ formatDateTime(row.received_at) }} · {{ row.branch }}
                    </p>
                </template>
                <template #cell-supplier_invoice_no="{ row }">{{
                    row.supplier_invoice_no ?? '—'
                }}</template>
            </DataTable>
        </section>

        <ConfirmDialog
            v-model:open="confirming"
            title="Remove from the catalog?"
            :description="`${removing?.name ?? ''} will no longer be listed for this supplier. Stock and past receipts are not affected.`"
            confirm-label="Remove"
            destructive
            @confirm="confirmRemove"
        />
    </div>
</template>
