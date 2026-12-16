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
import { Spinner } from '@/components/ui/spinner';
import { index, store } from '@/routes/inventory/adjustments';

const props = defineProps<{
    branches: { value: number; label: string }[];
    currentBranchId: number | null;
    reasons: {
        value: string;
        label: string;
        direction: number;
        needs_approval: boolean;
    }[];
    can: { cost: boolean };
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Adjustments', href: index() },
            { title: 'New', href: '#' },
        ],
    },
});

const lines = ref<Line[]>([]);
const form = useForm({
    branch_id: (props.currentBranchId ?? props.branches[0]?.value ?? null) as
        | number
        | null,
    reason: (props.reasons[0]?.value ?? '') as string,
    notes: '',
});

const reason = computed(() =>
    props.reasons.find((r) => r.value === form.reason),
);
// Only lines that add stock can carry a cost.
const addsStock = computed(() => (reason.value?.direction ?? 0) >= 0);

const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const ready = computed(
    () =>
        lines.value.length > 0 &&
        lines.value.every((l) => Number(l.quantity) !== 0 && l.quantity !== ''),
);

function submit(): void {
    form.transform((data) => ({
        ...data,
        items: lines.value.map((l) => ({
            product_id: l.product_id,
            quantity: l.quantity,
            unit_cost: l.unit_cost === '' ? null : l.unit_cost,
        })),
    })).post(store.url(), { preserveScroll: true });
}
</script>

<template>
    <Head title="New adjustment" />

    <form class="flex flex-col gap-6 p-4 md:p-6" @submit.prevent="submit">
        <PageHeader
            title="New stock adjustment"
            description="Record damaged, used, returned, lost or found stock, or correct a count."
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Details</CardTitle></CardHeader
            >
            <CardContent class="grid max-w-3xl gap-4 sm:grid-cols-2">
                <FormField
                    label="Branch"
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
                    label="Reason"
                    for="reason"
                    :error="form.errors.reason"
                    required
                >
                    <NativeSelect
                        id="reason"
                        v-model="form.reason"
                        :options="reasons"
                    />
                </FormField>
                <Alert v-if="reason?.needs_approval" class="sm:col-span-2">
                    <AlertDescription>
                        A manager must approve this before stock changes.
                    </AlertDescription>
                </Alert>
                <FormField
                    :label="
                        reason?.needs_approval
                            ? 'Explain what happened'
                            : 'Notes'
                    "
                    for="notes"
                    :error="form.errors.notes"
                    class="sm:col-span-2"
                    :required="reason?.needs_approval"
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
                    :cost="can.cost && addsStock"
                    cost-label="Unit cost (optional)"
                    cost-hint="Leave the cost as it is to use the branch's current average cost."
                    :quantity-hint="
                        reason?.direction === 0
                            ? 'Use a plus number to add stock and a minus number to remove it.'
                            : 'Enter how many units, as a positive number.'
                    "
                    :errors="form.errors"
                />
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing || !ready">
                <Spinner v-if="form.processing" />
                {{
                    reason?.needs_approval
                        ? 'Send for approval'
                        : 'Save and update stock'
                }}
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
