<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Search } from '@lucide/vue';
import { computed, ref } from 'vue';
import DataTable from '@/components/app/DataTable.vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useFilters } from '@/composables/useFilters';
import { formatDate, formatMoney } from '@/lib/format';
import {
    index,
    receipt,
    store,
    voidMethod as voidRoute,
} from '@/routes/expenses';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    expense_number: string;
    category: string;
    payee: string;
    description: string | null;
    amount: string;
    method: string;
    expense_date: string;
    status: 'posted' | 'voided';
    void_reason: string | null;
    has_receipt: boolean;
    by: string;
    branch: string;
};

const props = defineProps<{
    expenses: Paginated<Row>;
    filters: {
        category?: string;
        status?: string;
        search?: string;
        from?: string;
        to?: string;
    };
    branch: { id: number; name: string } | null;
    categories: { value: number; label: string }[];
    methods: { value: number; label: string; is_cash: boolean }[];
    drawerOpen: boolean;
    can: { approve: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Expenses', href: index() }] },
});

const { filters } = useFilters(index.url(), {
    category: props.filters.category ?? null,
    status: props.filters.status ?? null,
    search: props.filters.search ?? null,
    from: props.filters.from ?? null,
    to: props.filters.to ?? null,
});

const form = useForm({
    branch_id: props.branch?.id ?? null,
    expense_category_id: props.categories[0]?.value ?? null,
    amount: '',
    expense_date: new Date().toISOString().slice(0, 10),
    payee: '',
    description: '',
    payment_method_id: props.methods[0]?.value ?? null,
    receipt: null as File | null,
});
const method = computed(() =>
    props.methods.find((m) => m.value === form.payment_method_id),
);

function submit(): void {
    form.post(store.url(), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () =>
            form.reset('amount', 'payee', 'description', 'receipt'),
    });
}

const voiding = ref<number | null>(null);
const voidReason = ref('');
function voidIt(id: number): void {
    router.post(
        voidRoute.url(id),
        { reason: voidReason.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                voiding.value = null;
                voidReason.value = '';
            },
        },
    );
}

const columns = [
    { key: 'expense_number', label: 'Expense' },
    { key: 'payee', label: 'Payee', hideOnMobile: true },
    { key: 'category', label: 'Category', hideOnMobile: true },
    { key: 'method', label: 'Paid by', hideOnMobile: true },
    { key: 'amount', label: 'Amount', class: 'text-right' },
];
</script>

<template>
    <Head title="Expenses" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Expenses"
            :description="
                can.approve
                    ? 'Everything spent in your branches.'
                    : 'The expenses you recorded.'
            "
        />

        <Card v-if="branch">
            <CardHeader
                ><CardTitle class="text-base"
                    >Record an expense</CardTitle
                ></CardHeader
            >
            <CardContent>
                <Alert v-if="method?.is_cash && !drawerOpen" class="mb-4"
                    ><AlertDescription
                        >Cash is paid from your drawer, and you have none open.
                        Open one at the point of sale.</AlertDescription
                    ></Alert
                >
                <form
                    class="grid max-w-3xl gap-4 sm:grid-cols-2"
                    @submit.prevent="submit"
                >
                    <FormField
                        label="Category"
                        for="expense_category_id"
                        :error="form.errors.expense_category_id"
                        required
                        ><NativeSelect
                            id="expense_category_id"
                            v-model="form.expense_category_id"
                            :options="categories"
                    /></FormField>
                    <FormField
                        label="Payee"
                        for="payee"
                        :error="form.errors.payee"
                        required
                        ><Input id="payee" v-model="form.payee" maxlength="120"
                    /></FormField>
                    <FormField
                        label="Amount"
                        for="expense_amount"
                        :error="form.errors.amount"
                        required
                        ><Input
                            id="expense_amount"
                            v-model="form.amount"
                            inputmode="decimal"
                    /></FormField>
                    <FormField
                        label="Date"
                        for="expense_date"
                        :error="form.errors.expense_date"
                        required
                        ><Input
                            id="expense_date"
                            v-model="form.expense_date"
                            type="date"
                    /></FormField>
                    <FormField
                        label="Paid by"
                        for="expense_method"
                        :error="form.errors.payment_method_id"
                        required
                        ><NativeSelect
                            id="expense_method"
                            v-model="form.payment_method_id"
                            :options="methods"
                    /></FormField>
                    <FormField
                        label="Receipt photo"
                        for="expense_receipt"
                        :error="form.errors.receipt"
                        ><input
                            id="expense_receipt"
                            type="file"
                            accept="image/png,image/jpeg,image/webp"
                            class="text-sm"
                            @change="
                                form.receipt =
                                    ($event.target as HTMLInputElement)
                                        .files?.[0] ?? null
                            "
                    /></FormField>
                    <FormField
                        label="Notes"
                        for="expense_description"
                        :error="form.errors.description"
                        class="sm:col-span-2"
                        ><Input
                            id="expense_description"
                            v-model="form.description"
                            maxlength="500"
                    /></FormField>
                    <div class="sm:col-span-2">
                        <Button
                            type="submit"
                            :disabled="
                                form.processing || !form.amount || !form.payee
                            "
                            ><Spinner v-if="form.processing" /> Record
                            expense</Button
                        >
                    </div>
                </form>
            </CardContent>
        </Card>
        <Alert v-else
            ><AlertDescription
                >Pick a branch in the branch switcher to record an
                expense.</AlertDescription
            ></Alert
        >

        <div class="flex flex-col gap-2 lg:flex-row">
            <div class="relative flex-1">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                /><Input
                    v-model="filters.search"
                    placeholder="Search payee, number or notes"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.category"
                class="lg:w-48"
                placeholder="Any category"
                :options="categories"
            />
            <NativeSelect
                v-model="filters.status"
                class="lg:w-40"
                placeholder="Any status"
                :options="[
                    { value: 'posted', label: 'Posted' },
                    { value: 'voided', label: 'Voided' },
                ]"
            />
            <Input
                v-model="filters.from"
                type="date"
                class="lg:w-40"
                aria-label="From date"
            />
            <Input
                v-model="filters.to"
                type="date"
                class="lg:w-40"
                aria-label="To date"
            />
        </div>

        <DataTable
            :columns="columns"
            :rows="expenses"
            empty-title="No expenses found"
            empty-description="Nothing matches these filters."
        >
            <template #cell-expense_number="{ row }">
                <p
                    class="font-medium"
                    :class="{
                        'text-muted-foreground line-through':
                            row.status === 'voided',
                    }"
                >
                    {{ row.expense_number }}
                </p>
                <p class="text-xs text-muted-foreground">
                    {{ formatDate(row.expense_date) }} · {{ row.by
                    }}<template v-if="row.description">
                        · {{ row.description }}</template
                    >
                </p>
                <p v-if="row.status === 'voided'" class="text-xs text-red-600">
                    Voided: {{ row.void_reason }}
                </p>
                <div class="mt-1 flex gap-3 text-xs">
                    <a
                        v-if="row.has_receipt"
                        :href="receipt.url(row.id)"
                        target="_blank"
                        rel="noopener"
                        class="underline"
                        >Receipt photo</a
                    >
                    <button
                        v-if="
                            can.approve &&
                            row.status === 'posted' &&
                            voiding !== row.id
                        "
                        type="button"
                        class="text-destructive underline"
                        @click="voiding = row.id"
                    >
                        Void
                    </button>
                </div>
                <form
                    v-if="voiding === row.id"
                    class="mt-2 flex max-w-sm gap-2"
                    @submit.prevent="voidIt(row.id)"
                >
                    <Input
                        v-model="voidReason"
                        placeholder="Why is it voided?"
                        maxlength="500"
                        aria-label="Reason for voiding"
                    />
                    <Button
                        type="submit"
                        size="sm"
                        variant="destructive"
                        :disabled="!voidReason"
                        >Void</Button
                    >
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="voiding = null"
                        >Cancel</Button
                    >
                </form>
            </template>
            <template #cell-amount="{ row }"
                ><span
                    :class="{
                        'text-muted-foreground line-through':
                            row.status === 'voided',
                    }"
                    >{{ formatMoney(row.amount) }}</span
                ></template
            >
        </DataTable>
    </div>
</template>
