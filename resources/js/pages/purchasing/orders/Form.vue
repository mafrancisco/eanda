<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import ProductLines from '@/components/inventory/ProductLines.vue';
import type { Line } from '@/components/inventory/ProductLines.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { index, show, store, update } from '@/routes/purchasing/orders';

const props = defineProps<{
    order: {
        id: number;
        po_number: string;
        branch_id: number;
        branch: string;
        supplier_id: number;
        expected_at: string | null;
        notes: string | null;
        decision_note: string | null;
        items: Line[];
    } | null;
    branches: { value: number; label: string }[];
    currentBranchId: number | null;
    suppliers: { value: number; label: string }[];
}>();

const editing = props.order !== null;

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Purchase orders', href: index() },
            { title: 'Order', href: '#' },
        ],
    },
});

const lines = ref<Line[]>(props.order?.items ?? []);
const form = useForm({
    branch_id: (props.order?.branch_id ??
        props.currentBranchId ??
        props.branches[0]?.value ??
        null) as number | null,
    supplier_id: (props.order?.supplier_id ?? null) as number | null,
    expected_at: props.order?.expected_at ?? '',
    notes: props.order?.notes ?? '',
});

const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const ready = computed(
    () =>
        form.supplier_id !== null &&
        lines.value.length > 0 &&
        lines.value.every((l) => Number(l.quantity) > 0 && l.unit_cost !== ''),
);

const total = computed(() =>
    lines.value.reduce(
        (sum, l) => sum + Number(l.quantity || 0) * Number(l.unit_cost || 0),
        0,
    ),
);

function submit(): void {
    form.transform((data) => ({
        ...data,
        items: lines.value.map((l) => ({
            product_id: l.product_id,
            quantity: l.quantity,
            unit_cost: l.unit_cost,
        })),
    }));

    if (props.order) {
        form.put(update.url(props.order.id), { preserveScroll: true });
    } else {
        form.post(store.url(), { preserveScroll: true });
    }
}
</script>

<template>
    <Head
        :title="editing ? `Edit ${order?.po_number}` : 'New purchase order'"
    />

    <form class="flex flex-col gap-6 p-4 md:p-6" @submit.prevent="submit">
        <PageHeader
            :title="editing ? `Edit ${order?.po_number}` : 'New purchase order'"
            description="Saved as a draft first. Nothing is ordered from the supplier until you place it on the next page."
        />

        <Alert v-if="order?.decision_note" variant="destructive">
            <AlertDescription
                >Sent back: {{ order.decision_note }}</AlertDescription
            >
        </Alert>

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Details</CardTitle></CardHeader
            >
            <CardContent class="grid max-w-3xl gap-4 sm:grid-cols-2">
                <FormField
                    v-if="!editing"
                    label="Deliver to"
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
                <FormField v-else label="Deliver to" for="branch_name">
                    <Input
                        id="branch_name"
                        :model-value="order?.branch"
                        disabled
                    />
                </FormField>
                <FormField
                    label="Supplier"
                    for="supplier_id"
                    :error="form.errors.supplier_id"
                    required
                >
                    <NativeSelect
                        id="supplier_id"
                        v-model="form.supplier_id"
                        placeholder="Choose a supplier"
                        :options="suppliers"
                    />
                </FormField>
                <FormField
                    label="Expected on"
                    for="expected_at"
                    :error="form.errors.expected_at"
                >
                    <Input
                        id="expected_at"
                        v-model="form.expected_at"
                        type="date"
                    />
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
            <CardContent class="space-y-3">
                <ProductLines
                    v-model="lines"
                    :branch-id="form.branch_id"
                    cost
                    cost-label="Unit cost"
                    cost-hint="What the supplier charges for one unit."
                    :errors="form.errors"
                />
                <p class="text-right text-sm font-medium">
                    Total {{ total.toFixed(2) }}
                </p>
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing || !ready">
                <Spinner v-if="form.processing" />
                Save draft
            </Button>
            <Button
                type="button"
                variant="outline"
                @click="router.visit(order ? show(order.id) : index())"
                >Cancel</Button
            >
        </div>
    </form>
</template>
