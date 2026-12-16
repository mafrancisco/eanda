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
import { Spinner } from '@/components/ui/spinner';
import { index, store } from '@/routes/inventory/transfers';

const props = defineProps<{
    branches: { value: number; label: string; mine: boolean }[];
    currentBranchId: number | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Transfers', href: index() },
            { title: 'New', href: '#' },
        ],
    },
});

const lines = ref<Line[]>([]);
const form = useForm({
    from_branch_id: null as number | null,
    to_branch_id: (props.currentBranchId ?? null) as number | null,
    notes: '',
});

// Stock figures are only shown for a branch the user works in.
const lookupBranch = computed(() => {
    const from = props.branches.find((b) => b.value === form.from_branch_id);

    return from?.mine ? form.from_branch_id : null;
});

const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const ready = computed(
    () =>
        form.from_branch_id !== null &&
        form.to_branch_id !== null &&
        form.from_branch_id !== form.to_branch_id &&
        lines.value.length > 0 &&
        lines.value.every((l) => Number(l.quantity) > 0),
);

function submit(): void {
    form.transform((data) => ({
        ...data,
        items: lines.value.map((l) => ({
            product_id: l.product_id,
            quantity: l.quantity,
        })),
    })).post(store.url(), { preserveScroll: true });
}
</script>

<template>
    <Head title="Request a transfer" />

    <form class="flex flex-col gap-6 p-4 md:p-6" @submit.prevent="submit">
        <PageHeader
            title="Request a transfer"
            description="Ask a branch to send stock, or send stock out of your own branch. The sending branch's manager approves it, then it is sent and counted on arrival."
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Branches</CardTitle></CardHeader
            >
            <CardContent class="grid max-w-3xl gap-4 sm:grid-cols-2">
                <FormField
                    label="Send from"
                    for="from_branch_id"
                    :error="form.errors.from_branch_id"
                    required
                >
                    <NativeSelect
                        id="from_branch_id"
                        v-model="form.from_branch_id"
                        placeholder="Choose a branch"
                        :options="branches"
                    />
                </FormField>
                <FormField
                    label="Send to"
                    for="to_branch_id"
                    :error="form.errors.to_branch_id"
                    required
                >
                    <NativeSelect
                        id="to_branch_id"
                        v-model="form.to_branch_id"
                        placeholder="Choose a branch"
                        :options="branches"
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
            <CardContent>
                <ProductLines
                    v-model="lines"
                    :branch-id="lookupBranch"
                    quantity-label="Quantity to send"
                    :errors="form.errors"
                />
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing || !ready">
                <Spinner v-if="form.processing" />
                Request transfer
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
