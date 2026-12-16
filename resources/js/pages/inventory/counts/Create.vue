<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Spinner } from '@/components/ui/spinner';
import { index, store } from '@/routes/inventory/counts';

const props = defineProps<{
    branches: { value: number; label: string }[];
    currentBranchId: number | null;
    categories: { value: number; label: string }[];
    maxProducts: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Physical counts', href: index() },
            { title: 'New', href: '#' },
        ],
    },
});

const form = useForm({
    branch_id: (props.currentBranchId ?? props.branches[0]?.value ?? null) as
        | number
        | null,
    category_id: null as number | null,
    notes: '',
});

const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';
</script>

<template>
    <Head title="New physical count" />

    <form
        class="flex flex-col gap-6 p-4 md:p-6"
        @submit.prevent="form.post(store.url())"
    >
        <PageHeader
            title="New physical count"
            :description="`Count what is on the shelves and let the system match it. A branch can run one count at a time, up to ${maxProducts} products. For more, count one category at a time.`"
        />

        <Card>
            <CardContent class="grid max-w-3xl gap-4 p-4 sm:grid-cols-2">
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
                    label="Category"
                    for="category_id"
                    :error="form.errors.category_id"
                    hint="Leave empty to count every product."
                >
                    <NativeSelect
                        id="category_id"
                        v-model="form.category_id"
                        placeholder="All categories"
                        :options="categories"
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

        <div class="flex gap-2">
            <Button
                type="submit"
                :disabled="form.processing || !form.branch_id"
            >
                <Spinner v-if="form.processing" />
                Create count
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
