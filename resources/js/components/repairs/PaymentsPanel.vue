<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDateTime, formatMoney } from '@/lib/format';
import { store } from '@/routes/repairs/payments';
import { show as showTransaction } from '@/routes/transactions';

type Payment = {
    id: number;
    payment_number: string;
    method: string;
    amount: string;
    change_given: string | null;
    reference_no: string | null;
    kind: string;
    status: string;
    by: string;
    at: string;
};

const props = defineProps<{
    jobId: number;
    payments: Payment[];
    transaction: {
        id: number;
        number: string;
        status: string;
        can_open: boolean;
    } | null;
    methods: {
        id: number;
        name: string;
        is_cash: boolean;
        requires_reference: boolean;
    }[];
    drawerOpen: boolean;
    balance: string;
    canTake: boolean;
}>();

const form = useForm({
    payment_method_id: props.methods[0]?.id ?? null,
    amount: '',
    tendered: '',
    reference_no: '',
});

const method = computed(() =>
    props.methods.find((m) => m.id === form.payment_method_id),
);
const change = computed(() =>
    method.value?.is_cash && Number(form.tendered) > Number(form.amount)
        ? (Number(form.tendered) - Number(form.amount)).toFixed(2)
        : '0.00',
);
const kindLabel: Record<string, string> = {
    down_payment: 'Down payment',
    balance: 'Balance',
    payment: 'Payment',
};

function submit(): void {
    form.transform((data) => ({
        ...data,
        tendered:
            method.value?.is_cash && data.tendered !== ''
                ? data.tendered
                : null,
    })).post(store.url(props.jobId), {
        preserveScroll: true,
        onSuccess: () => form.reset('amount', 'tendered', 'reference_no'),
    });
}
</script>

<template>
    <Card>
        <CardHeader class="flex-row items-center justify-between">
            <CardTitle class="text-base">Payments</CardTitle>
            <Link
                v-if="transaction?.can_open"
                :href="showTransaction(transaction.id)"
                class="text-sm text-muted-foreground hover:underline"
            >
                Bill {{ transaction.number }}
            </Link>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p v-if="!payments.length" class="text-sm text-muted-foreground">
                No payment has been taken on this job.
            </p>
            <div v-else class="divide-y text-sm">
                <div
                    v-for="p in payments"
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
                        · {{ p.method }} · {{ kindLabel[p.kind] ?? p.kind }}
                        <template v-if="p.reference_no">
                            · {{ p.reference_no }}</template
                        >
                        <template v-if="Number(p.change_given) > 0">
                            · change {{ formatMoney(p.change_given) }}</template
                        >
                    </span>
                    <span class="text-muted-foreground"
                        >{{ p.payment_number }} · {{ p.by }} ·
                        {{ formatDateTime(p.at) }}</span
                    >
                </div>
            </div>

            <template v-if="canTake && Number(balance) > 0">
                <Alert v-if="method?.is_cash && !drawerOpen">
                    <AlertDescription
                        >You have no open drawer, so cash will be refused. Open
                        one at the point of sale.</AlertDescription
                    >
                </Alert>
                <form
                    class="grid max-w-2xl gap-4 sm:grid-cols-2"
                    @submit.prevent="submit"
                >
                    <FormField
                        label="Method"
                        for="repair_pay_method"
                        :error="form.errors.payment_method_id"
                        required
                    >
                        <NativeSelect
                            id="repair_pay_method"
                            v-model="form.payment_method_id"
                            :options="
                                methods.map((m) => ({
                                    value: m.id,
                                    label: m.name,
                                }))
                            "
                        />
                    </FormField>
                    <FormField
                        label="Amount"
                        for="repair_pay_amount"
                        :error="form.errors.amount"
                        :hint="`Owing ${formatMoney(balance)}`"
                        required
                    >
                        <Input
                            id="repair_pay_amount"
                            v-model="form.amount"
                            inputmode="decimal"
                        />
                    </FormField>
                    <FormField
                        v-if="method?.is_cash"
                        label="Cash handed over"
                        for="repair_pay_tendered"
                        :error="form.errors.tendered"
                    >
                        <Input
                            id="repair_pay_tendered"
                            v-model="form.tendered"
                            inputmode="decimal"
                        />
                    </FormField>
                    <FormField
                        v-else
                        :label="
                            method?.requires_reference
                                ? 'Reference number'
                                : 'Reference (optional)'
                        "
                        for="repair_pay_ref"
                        :error="form.errors.reference_no"
                    >
                        <Input
                            id="repair_pay_ref"
                            v-model="form.reference_no"
                            maxlength="80"
                        />
                    </FormField>
                    <p
                        v-if="Number(change) > 0"
                        class="text-base font-semibold sm:col-span-2"
                    >
                        Change: {{ formatMoney(change) }}
                    </p>
                    <div class="flex gap-2 sm:col-span-2">
                        <Button
                            type="submit"
                            :disabled="form.processing || form.amount === ''"
                        >
                            <Spinner v-if="form.processing" /> Record payment
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            @click="
                                form.amount = balance;
                                form.tendered = balance;
                            "
                            >Pay the balance</Button
                        >
                    </div>
                </form>
            </template>
        </CardContent>
    </Card>
</template>
