<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { ArrowRight, Check, Send, X } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import DataTable from '@/components/app/DataTable.vue';
import FormField from '@/components/app/FormField.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDateTime, formatMoney } from '@/lib/format';
import {
    approve,
    cancel,
    index,
    receive,
    reject,
    release,
    resolve,
} from '@/routes/inventory/transfers';

type Item = {
    id: number;
    sku: string;
    name: string;
    requested: number;
    released: number;
    received: number;
    shortfall: number;
    discrepancy_note: string | null;
    unit_cost: string | null;
};

const props = defineProps<{
    transfer: {
        id: number;
        transfer_number: string;
        status:
            | 'requested'
            | 'approved'
            | 'rejected'
            | 'cancelled'
            | 'in_transit'
            | 'received';
        from: string;
        to: string;
        notes: string | null;
        decision_note: string | null;
        has_discrepancy: boolean;
        resolved_at: string | null;
        resolved_by: string | null;
        resolution_note: string | null;
        steps: { label: string; by: string | null; at: string }[];
        items: Item[];
    };
    can: {
        decide: boolean;
        ownRequest: boolean;
        cancel: boolean;
        release: boolean;
        receive: boolean;
        resolve: boolean;
        cost: boolean;
    };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Transfers', href: index() }] },
});

const statusLabel = {
    requested: 'Waiting for approval',
    approved: 'Approved, not sent yet',
    rejected: 'Rejected',
    cancelled: 'Cancelled',
    in_transit: 'On its way',
    received: 'Received',
};

const status = computed(() => props.transfer.status);
const id = props.transfer.id;

// One small form per action, so each can show its own errors.
const rejectForm = useForm({ note: '' });
const cancelForm = useForm({ note: '' });
const resolveForm = useForm({ note: '' });
const rejecting = ref(false);
const cancelling = ref(false);
const busy = ref(false);

const quantities = reactive<Record<number, number | string>>(
    Object.fromEntries(props.transfer.items.map((i) => [i.id, i.requested])),
);
const counted = reactive<
    Record<number, { quantity: number | string; note: string }>
>(
    Object.fromEntries(
        props.transfer.items
            .filter((i) => i.released > 0)
            .map((i) => [i.id, { quantity: i.released, note: '' }]),
    ),
);
const receiveForm = useForm({});

function post(url: string, data: Record<string, unknown> = {}): void {
    router.post(url, data as never, {
        preserveScroll: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
    });
}

function doRelease(): void {
    post(release.url(id), { quantities: { ...quantities } });
}

function doReceive(): void {
    receiveForm
        .transform(() => ({ received: JSON.parse(JSON.stringify(counted)) }))
        .post(receive.url(id), { preserveScroll: true });
}

/** Errors for the counted lines come back keyed by line, for example received.12.note. */
const receiveError = (key: string): string | undefined =>
    (receiveForm.errors as Record<string, string | undefined>)[key];

const isShort = (item: Item): boolean =>
    Number(counted[item.id]?.quantity ?? item.released) < item.released;

const columns = computed(() => [
    { key: 'name', label: 'Product' },
    { key: 'requested', label: 'Requested', class: 'text-right' },
    ...(['in_transit', 'received'].includes(status.value)
        ? [{ key: 'released', label: 'Sent', class: 'text-right' }]
        : []),
    ...(status.value === 'received'
        ? [{ key: 'received', label: 'Received', class: 'text-right' }]
        : []),
    ...(props.can.cost && props.transfer.items.some((i) => i.unit_cost)
        ? [{ key: 'unit_cost', label: 'Unit cost', class: 'text-right' }]
        : []),
]);
</script>

<template>
    <Head :title="transfer.transfer_number" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="transfer.transfer_number"
            :description="`${statusLabel[status]}.`"
        >
            <template #actions>
                <span
                    class="inline-flex items-center gap-2 text-sm font-medium"
                >
                    {{ transfer.from }}
                    <ArrowRight class="size-4 text-muted-foreground" />
                    {{ transfer.to }}
                </span>
            </template>
        </PageHeader>

        <Alert v-if="$page.props.errors.transfer" variant="destructive">
            <AlertDescription>{{
                $page.props.errors.transfer
            }}</AlertDescription>
        </Alert>
        <Alert v-if="$page.props.errors.items" variant="destructive">
            <AlertDescription>{{ $page.props.errors.items }}</AlertDescription>
        </Alert>

        <Alert
            v-if="transfer.has_discrepancy && !transfer.resolved_at"
            variant="destructive"
        >
            <AlertDescription>
                This transfer came up short. Units that were sent but not
                received are counted as lost in transit. A manager must review
                and close it.
            </AlertDescription>
        </Alert>

        <Card>
            <CardContent class="grid gap-3 p-4 text-sm sm:grid-cols-2">
                <div v-for="step in transfer.steps" :key="step.label">
                    <p class="text-xs text-muted-foreground">
                        {{ step.label }}
                    </p>
                    <p>{{ step.by }} · {{ formatDateTime(step.at) }}</p>
                </div>
                <div v-if="transfer.notes" class="sm:col-span-2">
                    <p class="text-xs text-muted-foreground">Notes</p>
                    <p>{{ transfer.notes }}</p>
                </div>
                <div v-if="transfer.decision_note" class="sm:col-span-2">
                    <p class="text-xs text-muted-foreground">Reason given</p>
                    <p>{{ transfer.decision_note }}</p>
                </div>
                <div v-if="transfer.resolved_at" class="sm:col-span-2">
                    <p class="text-xs text-muted-foreground">
                        Difference resolved by {{ transfer.resolved_by }} ·
                        {{ formatDateTime(transfer.resolved_at) }}
                    </p>
                    <p>{{ transfer.resolution_note }}</p>
                </div>
            </CardContent>
        </Card>

        <DataTable :columns="columns" :rows="transfer.items">
            <template #cell-name="{ row }">
                <p class="font-medium">{{ row.name }}</p>
                <p class="text-xs text-muted-foreground">{{ row.sku }}</p>
                <p
                    v-if="row.shortfall > 0"
                    class="mt-0.5 text-xs font-medium text-red-600"
                >
                    {{ row.shortfall }} missing<template
                        v-if="row.discrepancy_note"
                        >: {{ row.discrepancy_note }}</template
                    >
                </p>
            </template>
            <template #cell-unit_cost="{ row }">{{
                formatMoney(row.unit_cost)
            }}</template>
        </DataTable>

        <Card v-if="can.decide">
            <CardHeader
                ><CardTitle class="text-base">Decision</CardTitle></CardHeader
            >
            <CardContent class="space-y-4">
                <p v-if="can.ownRequest" class="text-sm text-muted-foreground">
                    You made this request, so another manager has to approve it.
                </p>
                <div v-if="!rejecting" class="flex gap-2">
                    <Button
                        :disabled="busy || can.ownRequest"
                        @click="post(approve.url(id))"
                    >
                        <Spinner v-if="busy" /><Check v-else /> Approve
                    </Button>
                    <Button variant="outline" @click="rejecting = true">
                        <X /> Reject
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
                        label="Why is it rejected?"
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
                            variant="destructive"
                            :disabled="
                                rejectForm.processing || !rejectForm.note
                            "
                            >Reject</Button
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

        <Card v-if="can.release">
            <CardHeader
                ><CardTitle class="text-base"
                    >Send the stock</CardTitle
                ></CardHeader
            >
            <CardContent class="space-y-4">
                <p class="text-sm text-muted-foreground">
                    Sending takes the stock out of {{ transfer.from }} now.
                    Lower a quantity if you cannot send everything.
                </p>
                <div class="grid max-w-xl gap-3">
                    <div
                        v-for="item in transfer.items"
                        :key="item.id"
                        class="grid grid-cols-[1fr_8rem] items-center gap-3"
                    >
                        <div>
                            <p class="text-sm font-medium">{{ item.name }}</p>
                            <p class="text-xs text-muted-foreground">
                                Requested {{ item.requested }}
                            </p>
                        </div>
                        <Input
                            v-model="quantities[item.id]"
                            type="number"
                            min="0"
                            :max="item.requested"
                            :aria-label="`Quantity to send of ${item.name}`"
                        />
                    </div>
                </div>
                <Button :disabled="busy" @click="doRelease">
                    <Spinner v-if="busy" /><Send v-else /> Send transfer
                </Button>
            </CardContent>
        </Card>

        <Card v-if="can.receive">
            <CardHeader
                ><CardTitle class="text-base"
                    >Count what arrived</CardTitle
                ></CardHeader
            >
            <CardContent class="space-y-4">
                <p class="text-sm text-muted-foreground">
                    Count each product and enter what you actually received. If
                    something is missing, say what happened.
                </p>
                <div class="grid max-w-2xl gap-4">
                    <div
                        v-for="item in transfer.items.filter(
                            (i) => i.released > 0,
                        )"
                        :key="item.id"
                        class="grid gap-2 sm:grid-cols-[1fr_8rem]"
                    >
                        <div>
                            <p class="text-sm font-medium">{{ item.name }}</p>
                            <p class="text-xs text-muted-foreground">
                                Sent {{ item.released }}
                            </p>
                        </div>
                        <div>
                            <Input
                                v-model="counted[item.id].quantity"
                                type="number"
                                min="0"
                                :max="item.released"
                                :aria-label="`Received quantity of ${item.name}`"
                            />
                            <p
                                v-if="
                                    receiveError(`received.${item.id}.quantity`)
                                "
                                class="mt-1 text-sm text-destructive"
                            >
                                {{
                                    receiveError(`received.${item.id}.quantity`)
                                }}
                            </p>
                        </div>
                        <div v-if="isShort(item)" class="sm:col-span-2">
                            <Input
                                v-model="counted[item.id].note"
                                maxlength="500"
                                placeholder="What happened to the missing units?"
                                :aria-label="`Note for missing ${item.name}`"
                            />
                            <p
                                v-if="receiveError(`received.${item.id}.note`)"
                                class="mt-1 text-sm text-destructive"
                            >
                                {{ receiveError(`received.${item.id}.note`) }}
                            </p>
                        </div>
                    </div>
                </div>
                <Button :disabled="receiveForm.processing" @click="doReceive">
                    <Spinner v-if="receiveForm.processing" /><Check v-else />
                    Receive into {{ transfer.to }}
                </Button>
            </CardContent>
        </Card>

        <Card v-if="can.resolve">
            <CardHeader
                ><CardTitle class="text-base"
                    >Resolve the difference</CardTitle
                ></CardHeader
            >
            <CardContent>
                <form
                    class="grid max-w-xl gap-3"
                    @submit.prevent="
                        resolveForm.post(resolve.url(id), {
                            preserveScroll: true,
                        })
                    "
                >
                    <p class="text-sm text-muted-foreground">
                        The missing units are written off as lost in transit. If
                        they turn up later, record a "found" adjustment.
                    </p>
                    <FormField
                        label="What was decided?"
                        for="resolve_note"
                        :error="resolveForm.errors.note"
                        required
                    >
                        <Input
                            id="resolve_note"
                            v-model="resolveForm.note"
                            maxlength="500"
                        />
                    </FormField>
                    <div>
                        <Button
                            type="submit"
                            :disabled="
                                resolveForm.processing || !resolveForm.note
                            "
                            >Close the difference</Button
                        >
                    </div>
                </form>
            </CardContent>
        </Card>

        <div v-if="can.cancel">
            <Button
                v-if="!cancelling"
                variant="outline"
                @click="cancelling = true"
                >Cancel this transfer</Button
            >
            <form
                v-else
                class="grid max-w-xl gap-3"
                @submit.prevent="
                    cancelForm.post(cancel.url(id), { preserveScroll: true })
                "
            >
                <FormField
                    label="Reason (optional)"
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
                        >Cancel transfer</Button
                    >
                    <Button
                        type="button"
                        variant="outline"
                        @click="cancelling = false"
                        >Keep it</Button
                    >
                </div>
            </form>
        </div>
    </div>
</template>
