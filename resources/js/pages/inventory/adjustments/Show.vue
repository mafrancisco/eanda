<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, X } from '@lucide/vue';
import { ref } from 'vue';
import DataTable from '@/components/app/DataTable.vue';
import FormField from '@/components/app/FormField.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDateTime, formatMoney } from '@/lib/format';
import { approve, index, reject } from '@/routes/inventory/adjustments';

const props = defineProps<{
    adjustment: {
        id: number;
        adjustment_number: string;
        reason: { value: string; label: string };
        status: 'pending' | 'approved' | 'rejected';
        branch: string;
        notes: string | null;
        decision_note: string | null;
        requested_by: string;
        decided_by: string | null;
        decided_at: string | null;
        created_at: string;
        items: {
            id: number;
            sku: string;
            name: string;
            quantity_change: number;
            unit_cost: string | null;
        }[];
    };
    can: { decide: boolean; ownRequest: boolean; cost: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Adjustments', href: index() }] },
});

const rejecting = ref(false);
const rejectForm = useForm({ note: '' });
const approving = ref(false);

function doApprove(): void {
    router.post(
        approve.url(props.adjustment.id),
        {},
        {
            preserveScroll: true,
            onStart: () => (approving.value = true),
            onFinish: () => (approving.value = false),
        },
    );
}

function doReject(): void {
    rejectForm.post(reject.url(props.adjustment.id), {
        preserveScroll: true,
        onSuccess: () => (rejecting.value = false),
    });
}

const columns = [
    { key: 'name', label: 'Product' },
    { key: 'quantity_change', label: 'Change', class: 'text-right' },
    ...(props.can.cost && props.adjustment.status === 'approved'
        ? [{ key: 'unit_cost', label: 'Unit cost', class: 'text-right' }]
        : []),
];

const statusLabel = {
    pending: 'Waiting for approval',
    approved: 'Posted',
    rejected: 'Rejected',
};
</script>

<template>
    <Head :title="adjustment.adjustment_number" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="adjustment.adjustment_number"
            :description="`${adjustment.reason.label} at ${adjustment.branch}. ${statusLabel[adjustment.status]}.`"
        />

        <Alert v-if="$page.props.errors.adjustment" variant="destructive">
            <AlertDescription>{{
                $page.props.errors.adjustment
            }}</AlertDescription>
        </Alert>

        <Card>
            <CardContent class="grid gap-3 p-4 text-sm sm:grid-cols-2">
                <div>
                    <p class="text-xs text-muted-foreground">Requested by</p>
                    <p>
                        {{ adjustment.requested_by }} ·
                        {{ formatDateTime(adjustment.created_at) }}
                    </p>
                </div>
                <div v-if="adjustment.decided_by">
                    <p class="text-xs text-muted-foreground">
                        {{
                            adjustment.status === 'rejected'
                                ? 'Rejected by'
                                : 'Approved by'
                        }}
                    </p>
                    <p>
                        {{ adjustment.decided_by }} ·
                        {{ formatDateTime(adjustment.decided_at) }}
                    </p>
                </div>
                <div v-if="adjustment.notes" class="sm:col-span-2">
                    <p class="text-xs text-muted-foreground">Notes</p>
                    <p>{{ adjustment.notes }}</p>
                </div>
                <div v-if="adjustment.decision_note" class="sm:col-span-2">
                    <p class="text-xs text-muted-foreground">
                        Reason for rejection
                    </p>
                    <p>{{ adjustment.decision_note }}</p>
                </div>
            </CardContent>
        </Card>

        <DataTable :columns="columns" :rows="adjustment.items">
            <template #cell-name="{ row }">
                <p class="font-medium">{{ row.name }}</p>
                <p class="text-xs text-muted-foreground">{{ row.sku }}</p>
            </template>
            <template #cell-quantity_change="{ row }">
                <span
                    class="font-medium"
                    :class="
                        row.quantity_change > 0
                            ? 'text-emerald-600'
                            : 'text-red-600'
                    "
                    >{{ row.quantity_change > 0 ? '+' : ''
                    }}{{ row.quantity_change }}</span
                >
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
                        :disabled="approving || can.ownRequest"
                        @click="doApprove"
                    >
                        <Spinner v-if="approving" />
                        <Check v-else /> Approve and update stock
                    </Button>
                    <Button variant="outline" @click="rejecting = true">
                        <X /> Reject
                    </Button>
                </div>
                <form
                    v-else
                    class="grid max-w-xl gap-3"
                    @submit.prevent="doReject"
                >
                    <FormField
                        label="Why is it rejected?"
                        for="note"
                        :error="rejectForm.errors.note"
                        required
                    >
                        <Input
                            id="note"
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
                        >
                            <Spinner v-if="rejectForm.processing" /> Reject
                        </Button>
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
    </div>
</template>
