<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import ProductLines from '@/components/inventory/ProductLines.vue';
import type { Line } from '@/components/inventory/ProductLines.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { index, store } from '@/routes/inventory/receiving';

const props = defineProps<{
    branches: { value: number; label: string }[];
    currentBranchId: number | null;
    suppliers: { value: number; label: string }[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Stock receiving', href: index() },
            { title: 'Receive stock', href: '#' },
        ],
    },
});

const lines = ref<Line[]>([]);
const form = useForm({
    branch_id: (props.currentBranchId ?? props.branches[0]?.value ?? null) as
        | number
        | null,
    supplier_id: null as number | null,
    supplier_invoice_no: '',
    reason: '',
    notes: '',
});

const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const ready = computed(
    () =>
        lines.value.length > 0 &&
        lines.value.every((l) => Number(l.quantity) > 0 && l.unit_cost !== ''),
);

function submit(): void {
    form.transform((data) => ({
        ...data,
        items: lines.value.map((l) => ({
            product_id: l.product_id,
            quantity: l.quantity,
            unit_cost: l.unit_cost,
        })),
    })).post(store.url(), { preserveScroll: true });
}
</script>

<template>
    <Head title="Receive stock" />

    <form class="flex flex-col gap-6 p-4 md:p-6" @submit.prevent="submit">
        <PageHeader
            title="Receive stock"
            description="Record goods that arrived at a branch. This adds to stock and updates the average cost. A receipt cannot be edited afterwards."
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Details</CardTitle></CardHeader
            >
            <CardContent class="grid max-w-3xl gap-4 sm:grid-cols-2">
                <FormField
                    label="Receive into"
                    for="branch_id"
                    :error="form.errors.branch_id"
                    required
                >
                    <NativeSelect
                        id="branch_id"
                        v-model="form.branch_id"
                        :options="branches"
                    />
                </FormField>
                <FormField
                    label="Supplier"
                    for="supplier_id"
                    :error="form.errors.supplier_id"
                >
                    <NativeSelect
                        id="supplier_id"
                        v-model="form.supplier_id"
                        placeholder="No supplier"
                        :options="suppliers"
                    />
                </FormField>
                <FormField
                    label="Supplier invoice number"
                    for="supplier_invoice_no"
                    :error="form.errors.supplier_invoice_no"
                >
                    <Input
                        id="supplier_invoice_no"
                        v-model="form.supplier_invoice_no"
                        maxlength="60"
                    />
                </FormField>
                <FormField
                    label="Why is this stock arriving?"
                    for="reason"
                    :error="form.errors.reason"
                    hint="For example: delivery without a purchase order, opening stock, bought from a walk-in seller."
                    class="sm:col-span-2"
                    required
                >
                    <Input id="reason" v-model="form.reason" maxlength="500" />
                </FormField>
                <FormField
                    label="Notes"
                    for="notes"
                    :error="form.errors.notes"
                    class="sm:col-span-2"
                >
                    <textarea
                        id="notes"
                        v-model="form.notes"
                        rows="2"
                        maxlength="1000"
                        :class="textarea"
                    />
                </FormField>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Products</CardTitle></CardHeader
            >
            <CardContent>
                <ProductLines
                    v-model="lines"
                    :branch-id="form.branch_id"
                    cost
                    cost-label="Unit cost"
                    cost-hint="The cost is what you paid for one unit. It sets the new average cost."
                    :errors="form.errors"
                />
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing || !ready">
                <Spinner v-if="form.processing" />
                Receive stock
            </Button>
            <Button
                type="button"
                variant="outline"
                @click="router.visit(index())"
                >Cancel</Button
            >
        </div>
    </form>
</template>
