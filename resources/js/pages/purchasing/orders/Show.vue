<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Check, PackageCheck, Pencil, Send, X } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import DataTable from '@/components/app/DataTable.vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { show as receiptShow } from '@/routes/inventory/receiving';
import {
    approve,
    cancel,
    close,
    edit,
    index,
    pay,
    receive,
    reject,
    submit,
} from '@/routes/purchasing/orders';

type Item = {
    id: number;
    sku: string;
    name: string;
    ordered: number;
    received: number;
    remaining: number;
    unit_cost: string;
    line_total: string;
};

const props = defineProps<{
    order: {
        id: number;
        po_number: string;
        status:
            | 'draft'
            | 'pending_approval'
            | 'ordered'
            | 'partially_received'
            | 'received'
            | 'cancelled';
        payment_status: 'unpaid' | 'partial' | 'paid';
        supplier: string;
        supplier_phone: string | null;
        payment_terms: string | null;
        branch: string;
        expected_at: string | null;
        notes: string | null;
        decision_note: string | null;
        created_by: string;
        created_at: string;
        ordered_at: string | null;
        approved_by: string | null;
        grand_total: string;
        amount_paid: string;
        balance: string;
        items: Item[];
        receipts: {
            id: number;
            receipt_number: string;
            supplier_invoice_no: string | null;
            by: string;
            at: string;
        }[];
        payments: {
            id: number;
            amount: string;
            method: string;
            reference_no: string | null;
            notes: string | null;
            by: string;
            at: string;
        }[];
    };
    methods: { value: string; label: string }[];
    can: {
        edit: boolean;
        submit: boolean;
        decide: boolean;
        ownOrder: boolean;
        cancel: boolean;
        receive: boolean;
        close: boolean;
        pay: boolean;
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Purchase orders', href: index() }],
    },
});

const statusLabel = {
    draft: 'Draft, not ordered yet',
    pending_approval: 'Waiting for approval',
    ordered: 'Ordered, nothing received yet',
    partially_received: 'Partly received',
    received: 'Received',
    cancelled: 'Cancelled',
};
const paymentLabel = {
    unpaid: 'Unpaid',
    partial: 'Part paid',
    paid: 'Paid',
};

const id = props.order.id;
const busy = ref(false);
const rejecting = ref(false);
const cancelling = ref(false);
const closing = ref(false);

const rejectForm = useForm({ note: '' });
const cancelForm = useForm({ note: '' });
const closeForm = useForm({ note: '' });

const receiveForm = useForm({
    supplier_invoice_no: '',
    notes: '',
    lines: Object.fromEntries(
        props.order.items.map((i) => [
            i.id,
            {
                quantity: i.remaining as number | string,
                unit_cost: i.unit_cost,
            },
        ]),
    ) as Record<number, { quantity: number | string; unit_cost: string }>,
});
const payForm = useForm({
    amount: props.order.balance,
    method: props.methods[0]?.value ?? 'cash',
    reference_no: '',
    notes: '',
});

const errors = computed(
    () => receiveForm.errors as Record<string, string | undefined>,
);

function post(url: string): void {
    router.post(
        url,
        {},
        {
            preserveScroll: true,
            onStart: () => (busy.value = true),
            onFinish: () => (busy.value = false),
        },
    );
}

const columns = computed(() => [
    { key: 'name', label: 'Product' },
    { key: 'ordered', label: 'Ordered', class: 'text-right' },
    { key: 'received', label: 'Received', class: 'text-right' },
    { key: 'unit_cost', label: 'Unit cost', class: 'text-right' },
    { key: 'line_total', label: 'Total', class: 'text-right' },
]);

const showPayment = computed(
    () =>
        !['draft', 'pending_approval', 'cancelled'].includes(
            props.order.status,
        ),
);
</script>

<template>
    <Head :title="order.po_number" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="order.po_number"
            :description="`${statusLabel[order.status]}.`"
        >
            <template #actions>
                <span class="text-sm font-medium">{{ order.supplier }}</span>
            </template>
        </PageHeader>

        <Alert v-if="$page.props.errors.order" variant="destructive">
            <AlertDescription>{{ $page.props.errors.order }}</AlertDescription>
        </Alert>
        <Alert v-if="errors.lines" variant="destructive">
            <AlertDescription>{{ errors.lines }}</AlertDescription>
        </Alert>
        <Alert
            v-if="order.decision_note && order.status === 'draft'"
            variant="destructive"
        >
            <AlertDescription
                >Sent back: {{ order.decision_note }}</AlertDescription
            >
        </Alert>
        <Alert v-else-if="order.decision_note">
            <AlertDescription>{{ order.decision_note }}</AlertDescription>
        </Alert>

        <Card>
            <CardContent class="grid gap-3 p-4 text-sm sm:grid-cols-3">
                <div>
                    <p class="text-xs text-muted-foreground">Deliver to</p>
                    <p>{{ order.branch }}</p>
                </div>
                <div>
                    <p class="text-xs text-muted-foreground">Created</p>
                    <p>
                        {{ order.created_by }} ·
                        {{ formatDateTime(order.created_at) }}
                    </p>
                </div>
                <div v-if="order.ordered_at">
                    <p class="text-xs text-muted-foreground">Ordered</p>
                    <p>
                        {{ formatDateTime(order.ordered_at) }}
                        <template v-if="order.approved_by">
                            · approved by {{ order.approved_by }}</template
                        >
                    </p>
                </div>
                <div v-if="order.expected_at">
                    <p class="text-xs text-muted-foreground">Expected on</p>
                    <p>{{ formatDate(order.expected_at) }}</p>
                </div>
                <div v-if="order.supplier_phone">
                    <p class="text-xs text-muted-foreground">Supplier phone</p>
                    <p>{{ order.supplier_phone }}</p>
                </div>
                <div v-if="order.payment_terms">
                    <p class="text-xs text-muted-foreground">Payment terms</p>
                    <p>{{ order.payment_terms }}</p>
                </div>
                <div v-if="order.notes" class="sm:col-span-3">
                    <p class="text-xs text-muted-foreground">Notes</p>
                    <p>{{ order.notes }}</p>
                </div>
            </CardContent>
        </Card>

        <DataTable :columns="columns" :rows="order.items">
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

        <div class="flex flex-col items-end gap-1 text-sm">
            <p class="font-medium">
                Total {{ formatMoney(order.grand_total) }}
            </p>
            <template v-if="showPayment">
                <p class="text-muted-foreground">
                    Paid {{ formatMoney(order.amount_paid) }} ·
                    {{ paymentLabel[order.payment_status] }}
                </p>
                <p v-if="Number(order.balance) > 0" class="font-medium">
                    Still owed {{ formatMoney(order.balance) }}
                </p>
            </template>
        </div>

        <div
            v-if="can.edit || can.submit || (can.cancel && !cancelling)"
            class="flex flex-wrap gap-2"
        >
            <Button
                v-if="can.submit"
                :disabled="busy"
                @click="post(submit.url(id))"
            >
                <Spinner v-if="busy" /><Send v-else /> Place order
            </Button>
            <Button v-if="can.edit" variant="outline" as-child>
                <Link :href="edit(id)"><Pencil /> Edit</Link>
            </Button>
            <Button
                v-if="can.cancel && !cancelling"
                variant="outline"
                @click="cancelling = true"
            >
                <X /> Cancel order
            </Button>
        </div>

        <Card v-if="cancelling">
            <CardContent class="p-4">
                <form
                    class="grid max-w-xl gap-3"
                    @submit.prevent="
                        cancelForm.post(cancel.url(id), {
                            preserveScroll: true,
                        })
                    "
                >
                    <FormField
                        label="Why is it cancelled?"
                        for="cancel_note"
                        :error="cancelForm.errors.note"
                    >
                        <Input
                            id="cancel_note"
                            v-model="cancelForm.note"
                            maxlength="500"
                        />
                    </FormField>
                    <div class="flex gap-2">
                        <Button
                            type="submit"
                            variant="destructive"
                            :disabled="cancelForm.processing"
                            >Cancel order</Button
                        >
                        <Button
                            type="button"
                            variant="outline"
                            @click="cancelling = false"
                            >Keep it</Button
                        >
                    </div>
                </form>
            </CardContent>
        </Card>

        <Card v-if="can.decide">
            <CardHeader
                ><CardTitle class="text-base">Decision</CardTitle></CardHeader
            >
            <CardContent class="space-y-4">
                <p v-if="can.ownOrder" class="text-sm text-muted-foreground">
                    You created this order, so another manager has to approve
                    it.
                </p>
                <div v-if="!rejecting" class="flex gap-2">
                    <Button
                        :disabled="busy || can.ownOrder"
                        @click="post(approve.url(id))"
                    >
                        <Spinner v-if="busy" /><Check v-else /> Approve and
                        place
                    </Button>
                    <Button variant="outline" @click="rejecting = true">
                        <X /> Send back
                    </Button>
                </div>
                <form
                    v-else
                    class="grid max-w-xl gap-3"
                    @submit.prevent="
                        rejectForm.post(reject.url(id), {
                            preserveScroll: true,
                        })
                    "
                >
                    <FormField
                        label="What needs to change?"
                        for="reject_note"
                        :error="rejectForm.errors.note"
                        required
                    >
                        <Input
                            id="reject_note"
                            v-model="rejectForm.note"
                            maxlength="500"
                        />
                    </FormField>
                    <div class="flex gap-2">
                        <Button
                            type="submit"
                            :disabled="
                                rejectForm.processing || !rejectForm.note
                            "
                            >Send back</Button
                        >
                        <Button
                            type="button"
                            variant="outline"
                            @click="rejecting = false"
                            >Cancel</Button
                        >
                    </div>
                </form>
            </CardContent>
        </Card>

        <Card v-if="can.receive">
            <CardHeader
                ><CardTitle class="text-base"
                    >Receive goods</CardTitle
                ></CardHeader
            >
            <CardContent class="space-y-4">
                <p class="text-sm text-muted-foreground">
                    Enter what arrived. Leave a line at 0 if it did not come.
                    Receiving adds to {{ order.branch }} stock and updates the
                    average cost.
                </p>
                <div class="grid max-w-3xl gap-3">
                    <div
                        v-for="item in order.items"
                        :key="item.id"
                        class="grid grid-cols-[1fr_7rem_9rem] items-start gap-3"
                    >
                        <div>
                            <p class="text-sm font-medium">{{ item.name }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ item.remaining }} still to come
                            </p>
                        </div>
                        <div>
                            <Input
                                v-model="receiveForm.lines[item.id].quantity"
                                type="number"
                                min="0"
                                :max="item.remaining"
                                :disabled="item.remaining === 0"
                                :aria-label="`Quantity received of ${item.name}`"
                            />
                            <p
                                v-if="errors[`lines.${item.id}.quantity`]"
                                class="mt-1 text-xs text-red-600"
                            >
                                {{ errors[`lines.${item.id}.quantity`] }}
                            </p>
                        </div>
                        <div>
                            <Input
                                v-model="receiveForm.lines[item.id].unit_cost"
                                inputmode="decimal"
                                :disabled="item.remaining === 0"
                                :aria-label="`Unit cost of ${item.name}`"
                            />
                            <p
                                v-if="errors[`lines.${item.id}.unit_cost`]"
                                class="mt-1 text-xs text-red-600"
                            >
                                {{ errors[`lines.${item.id}.unit_cost`] }}
                            </p>
                        </div>
                    </div>
                </div>
                <div class="grid max-w-3xl gap-3 sm:grid-cols-2">
                    <FormField
                        label="Supplier invoice number"
                        for="invoice_no"
                        :error="receiveForm.errors.supplier_invoice_no"
                    >
                        <Input
                            id="invoice_no"
                            v-model="receiveForm.supplier_invoice_no"
                            maxlength="60"
                        />
                    </FormField>
                    <FormField
                        label="Notes"
                        for="receive_notes"
                        :error="receiveForm.errors.notes"
                    >
                        <Input
                            id="receive_notes"
                            v-model="receiveForm.notes"
                            maxlength="1000"
                        />
                    </FormField>
                </div>
                <Button
                    :disabled="receiveForm.processing"
                    @click="
                        receiveForm.post(receive.url(id), {
                            preserveScroll: true,
                        })
                    "
                >
                    <Spinner v-if="receiveForm.processing" /><PackageCheck
                        v-else
                    />
                    Receive goods
                </Button>
            </CardContent>
        </Card>

        <Card v-if="can.close">
            <CardContent class="space-y-3 p-4">
                <p class="text-sm text-muted-foreground">
                    If the supplier will not deliver the rest, close the order.
                    What arrived stays in stock.
                </p>
                <Button
                    v-if="!closing"
                    variant="outline"
                    @click="closing = true"
                    >Close order short</Button
                >
                <form
                    v-else
                    class="grid max-w-xl gap-3"
                    @submit.prevent="
                        closeForm.post(close.url(id), { preserveScroll: true })
                    "
                >
                    <FormField
                        label="Why is it closed short?"
                        for="close_note"
                        :error="closeForm.errors.note"
                        required
                    >
                        <Input
                            id="close_note"
                            v-model="closeForm.note"
                            maxlength="500"
                        />
                    </FormField>
                    <div class="flex gap-2">
                        <Button
                            type="submit"
                            :disabled="closeForm.processing || !closeForm.note"
                            >Close order</Button
                        >
                        <Button
                            type="button"
                            variant="outline"
                            @click="closing = false"
                            >Cancel</Button
                        >
                    </div>
                </form>
            </CardContent>
        </Card>

        <Card v-if="order.receipts.length">
            <CardHeader
                ><CardTitle class="text-base"
                    >Goods received</CardTitle
                ></CardHeader
            >
            <CardContent class="divide-y text-sm">
                <div
                    v-for="r in order.receipts"
                    :key="r.id"
                    class="flex justify-between gap-3 py-2"
                >
                    <Link
                        :href="receiptShow(r.id)"
                        class="font-medium hover:underline"
                        >{{ r.receipt_number }}</Link
                    >
                    <span class="text-muted-foreground">
                        <template v-if="r.supplier_invoice_no"
                            >Invoice {{ r.supplier_invoice_no }} ·
                        </template>
                        {{ r.by }} · {{ formatDateTime(r.at) }}
                    </span>
                </div>
            </CardContent>
        </Card>

        <Card v-if="showPayment">
            <CardHeader
                ><CardTitle class="text-base"
                    >Payments to the supplier</CardTitle
                ></CardHeader
            >
            <CardContent class="space-y-4">
                <div v-if="order.payments.length" class="divide-y text-sm">
                    <div
                        v-for="p in order.payments"
                        :key="p.id"
                        class="flex justify-between gap-3 py-2"
                    >
                        <span class="font-medium">{{
                            formatMoney(p.amount)
                        }}</span>
                        <span class="text-muted-foreground">
                            {{ p.method
                            }}<template v-if="p.reference_no">
                                · {{ p.reference_no }}</template
                            >
                            · {{ p.by }} · {{ formatDateTime(p.at) }}
                        </span>
                    </div>
                </div>
                <p v-else class="text-sm text-muted-foreground">
                    No payments recorded yet.
                </p>

                <form
                    v-if="can.pay"
                    class="grid max-w-3xl gap-3 sm:grid-cols-2"
                    @submit.prevent="
                        payForm.post(pay.url(id), {
                            preserveScroll: true,
                            onSuccess: () =>
                                payForm.reset('reference_no', 'notes'),
                        })
                    "
                >
                    <FormField
                        label="Amount"
                        for="pay_amount"
                        :error="payForm.errors.amount"
                        required
                    >
                        <Input
                            id="pay_amount"
                            v-model="payForm.amount"
                            inputmode="decimal"
                        />
                    </FormField>
                    <FormField
                        label="Method"
                        for="pay_method"
                        :error="payForm.errors.method"
                        required
                    >
                        <NativeSelect
                            id="pay_method"
                            v-model="payForm.method"
                            :options="methods"
                        />
                    </FormField>
                    <FormField
                        label="Reference number"
                        for="pay_ref"
                        :error="payForm.errors.reference_no"
                    >
                        <Input
                            id="pay_ref"
                            v-model="payForm.reference_no"
                            maxlength="80"
                        />
                    </FormField>
                    <FormField
                        label="Notes"
                        for="pay_notes"
                        :error="payForm.errors.notes"
                    >
                        <Input
                            id="pay_notes"
                            v-model="payForm.notes"
                            maxlength="1000"
                        />
                    </FormField>
                    <div class="sm:col-span-2">
                        <Button type="submit" :disabled="payForm.processing">
                            <Spinner v-if="payForm.processing" />
                            Record payment
                        </Button>
                        <p class="mt-1 text-xs text-muted-foreground">
                            A payment cannot be edited or removed once recorded.
                        </p>
                    </div>
                </form>
            </CardContent>
        </Card>
    </div>
</template>
