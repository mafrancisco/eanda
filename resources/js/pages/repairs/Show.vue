<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Printer } from '@lucide/vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import ChargesPanel from '@/components/repairs/ChargesPanel.vue';
import PartsPanel from '@/components/repairs/PartsPanel.vue';
import PaymentsPanel from '@/components/repairs/PaymentsPanel.vue';
import DiagnosisPanel from '@/components/repairs/DiagnosisPanel.vue';
import PasscodeReveal from '@/components/repairs/PasscodeReveal.vue';
import RepairStatusBadge from '@/components/app/RepairStatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { show as customerShow } from '@/routes/customers';
import {
    assign as assignRoute,
    index,
    show,
    print as printRoute,
    status as statusRoute,
    update as updateRoute,
} from '@/routes/repairs';
import { store as approvalStore } from '@/routes/repairs/approval';
import { computed } from 'vue';

type Status = { code: string; label: string; color: string };

const props = defineProps<{
    job: {
        id: number;
        branch_id: number;
        tracking_number: string;
        status: Status;
        priority: string;
        reported_problem: string;
        device_condition: string | null;
        physical_damage: string | null;
        accessories_received: string | null;
        initial_diagnosis: string | null;
        estimated_cost: string;
        down_payment: string;
        balance: string;
        warranty_days: number;
        received_at: string;
        estimated_completion_at: string | null;
        completed_at: string | null;
        released_at: string | null;
        has_passcode: boolean;
        branch: string;
        technician: string | null;
        technician_id: number | null;
        received_by: string;
    };
    customer: {
        id: number;
        customer_code: string;
        full_name: string;
        phone: string;
        email: string | null;
        can_open: boolean;
    };
    device: {
        brand_text: string;
        model_text: string;
        imei: string | null;
        serial_number: string | null;
        color: string | null;
    };
    transitions: (Status & {
        requires_remarks: boolean;
        is_release: boolean;
    })[];
    can: {
        overrideBalance: boolean;
        update: boolean;
        assign: boolean;
        print: boolean;
        viewPasscode: boolean;
        diagnose: boolean;
        recordCharges: boolean;
        customCharges: boolean;
        allowNegative: boolean;
        takePayment: boolean;
        overridePrice: boolean;
        approveEstimate: boolean;
    };
    diagnoses: {
        id: number;
        diagnosis: string;
        procedure_notes: string | null;
        recommended_action: string | null;
        estimated_cost: string | null;
        approved_at: string | null;
        approval_note: string | null;
        at: string;
        by: string | null;
    }[];
    charges: {
        id: number;
        kind: string;
        description: string;
        amount: string;
    }[];
    payments: {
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
    }[];
    transaction: {
        id: number;
        number: string;
        status: string;
        can_open: boolean;
    } | null;
    paymentMethods: {
        id: number;
        name: string;
        is_cash: boolean;
        requires_reference: boolean;
    }[];
    drawerOpen: boolean;
    parts: {
        id: number;
        sku: string;
        name: string;
        quantity: number;
        unit_price: string;
        status: 'consumed' | 'reversed';
        reversal_reason: string | null;
        by: string;
    }[];
    totals: {
        estimate: string;
        approved_estimate: string | null;
        charges: string;
        parts: string;
        down_payment: string;
        balance: string;
    };
    needs_reapproval: boolean;
    paperSize: string;
    claim_of: { id: number; tracking_number: string } | null;
    warranty: {
        state: 'covered' | 'expired' | 'voided';
        days_remaining: number | null;
        start_date: string;
        end_date: string;
        coverage: string;
        conditions: string | null;
        voided_reason: string | null;
    } | null;
    release: { warranty_days: number; can_set_warranty: boolean };
    services: { id: number; label: string; price: string }[];
    technicians: { value: number; label: string }[];
    photos: {
        id: number;
        url: string;
        caption: string | null;
        stage: string;
    }[];
    history: {
        id: number;
        from: Status | null;
        to: Status;
        by: string;
        remarks: string | null;
        at: string;
    }[];
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Repairs', href: index() }] },
});

const form = useForm({
    status: '' as string,
    from: props.job.status.code,
    remarks: '',
    confirm_name: '',
    override_balance: false,
    warranty_days: null as number | null,
});

const chosen = computed(() =>
    props.transitions.find((t) => t.code === form.status),
);
const owes = computed(() => Number(props.job.balance) > 0);

const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

const detailsForm = useForm({
    reported_problem: props.job.reported_problem,
    device_condition: props.job.device_condition ?? '',
    physical_damage: props.job.physical_damage ?? '',
    accessories_received: props.job.accessories_received ?? '',
    priority: props.job.priority,
    estimated_completion_at:
        props.job.estimated_completion_at?.slice(0, 10) ?? '',
    imei: props.device.imei ?? '',
    serial_number: props.device.serial_number ?? '',
    color: props.device.color ?? '',
});

function saveDetails(): void {
    detailsForm.patch(updateRoute.url(props.job.id), { preserveScroll: true });
}

const assignForm = useForm({
    technician_id: props.job.technician_id as number | null,
});

function assign(): void {
    assignForm.patch(assignRoute.url(props.job.id), { preserveScroll: true });
}

const approvalForm = useForm({ note: '' });

function approveEstimate(): void {
    approvalForm.post(approvalStore.url(props.job.id), {
        preserveScroll: true,
        onSuccess: () => approvalForm.reset(),
    });
}

const approving = computed(
    () =>
        props.job.status.code === 'awaiting_approval' &&
        chosen.value?.code === 'in_progress',
);

function changeStatus(): void {
    form.from = props.job.status.code;
    form.patch(statusRoute.url(props.job.id), {
        preserveScroll: true,
        onSuccess: () =>
            form.reset(
                'status',
                'remarks',
                'confirm_name',
                'override_balance',
                'warranty_days',
            ),
    });
}
</script>

<template>
    <Head :title="job.tracking_number" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="job.tracking_number"
            :description="`${job.branch} · received ${formatDateTime(job.received_at)} by ${job.received_by}`"
        >
            <template #actions>
                <template v-if="can.print">
                    <Button variant="outline" size="sm" as-child>
                        <a
                            :href="
                                printRoute.url(
                                    {
                                        repair: job.id,
                                        document: 'service-order',
                                    },
                                    { query: { size: paperSize } },
                                )
                            "
                            target="_blank"
                            rel="noopener"
                            ><Printer /> Service order</a
                        >
                    </Button>
                    <Button variant="outline" size="sm" as-child>
                        <a
                            :href="
                                printRoute.url(
                                    { repair: job.id, document: 'claim-stub' },
                                    { query: { size: paperSize } },
                                )
                            "
                            target="_blank"
                            rel="noopener"
                            ><Printer /> Claim stub</a
                        >
                    </Button>
                </template>
                <span
                    v-if="job.priority === 'urgent'"
                    class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800 dark:bg-red-500/15 dark:text-red-300"
                    >Urgent</span
                >
                <RepairStatusBadge :status="job.status" />
            </template>
        </PageHeader>

        <p v-if="claim_of" class="text-sm">
            Warranty claim for job
            <Link
                :href="show(claim_of.id)"
                class="font-medium hover:underline"
                >{{ claim_of.tracking_number }}</Link
            >. No charge applies to covered work.
        </p>

        <Card v-if="warranty">
            <CardHeader
                ><CardTitle class="text-base">Warranty</CardTitle></CardHeader
            >
            <CardContent class="space-y-1 text-sm">
                <p class="font-medium">
                    <template v-if="warranty.state === 'covered'"
                        >Covered until {{ formatDate(warranty.end_date) }} ({{
                            warranty.days_remaining === 0
                                ? 'ends today'
                                : `${warranty.days_remaining} days left`
                        }})</template
                    >
                    <template v-else-if="warranty.state === 'expired'"
                        >Expired on
                        {{ formatDate(warranty.end_date) }}</template
                    >
                    <template v-else
                        >Voided{{
                            warranty.voided_reason
                                ? `: ${warranty.voided_reason}`
                                : ''
                        }}</template
                    >
                </p>
                <p>{{ warranty.coverage }}</p>
                <p v-if="warranty.conditions" class="text-muted-foreground">
                    {{ warranty.conditions }}
                </p>
            </CardContent>
        </Card>

        <div class="grid gap-4 lg:grid-cols-3">
            <Card>
                <CardHeader
                    ><CardTitle class="text-base"
                        >Customer</CardTitle
                    ></CardHeader
                >
                <CardContent class="space-y-1 text-sm">
                    <Link
                        v-if="customer.can_open"
                        :href="customerShow(customer.id)"
                        class="font-medium hover:underline"
                        >{{ customer.full_name }}</Link
                    >
                    <p v-else class="font-medium">{{ customer.full_name }}</p>
                    <p class="text-muted-foreground">
                        {{ customer.customer_code }}
                    </p>
                    <p>{{ customer.phone }}</p>
                    <p v-if="customer.email">{{ customer.email }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader
                    ><CardTitle class="text-base">Device</CardTitle></CardHeader
                >
                <CardContent class="space-y-1 text-sm">
                    <p class="font-medium">
                        {{ device.brand_text }} {{ device.model_text }}
                    </p>
                    <p v-if="device.color" class="text-muted-foreground">
                        {{ device.color }}
                    </p>
                    <p>IMEI: {{ device.imei ?? '—' }}</p>
                    <p>Serial: {{ device.serial_number ?? '—' }}</p>
                    <PasscodeReveal
                        v-if="job.has_passcode"
                        :job-id="job.id"
                        :can-reveal="can.viewPasscode"
                    />
                </CardContent>
            </Card>

            <Card>
                <CardHeader
                    ><CardTitle class="text-base">Job</CardTitle></CardHeader
                >
                <CardContent class="space-y-1 text-sm">
                    <p>Technician: {{ job.technician ?? 'Unassigned' }}</p>
                    <p>Due: {{ formatDate(job.estimated_completion_at) }}</p>
                    <p>Estimate: {{ formatMoney(job.estimated_cost) }}</p>
                    <p>Down payment: {{ formatMoney(job.down_payment) }}</p>
                    <p class="font-medium">
                        Balance: {{ formatMoney(job.balance) }}
                    </p>
                    <p class="text-muted-foreground">
                        Warranty: {{ job.warranty_days }} days after release
                    </p>
                </CardContent>
            </Card>
        </div>

        <div
            v-if="needs_reapproval"
            class="rounded-md border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
            role="alert"
        >
            <p class="font-medium">
                The estimate changed from
                {{ formatMoney(totals.approved_estimate) }} to
                {{ formatMoney(totals.estimate) }} after the customer approved
                it.
            </p>
            <p>
                The job cannot be marked Ready for Pickup or released until the
                customer approves again.
            </p>
            <form
                v-if="can.approveEstimate"
                class="mt-3 grid max-w-xl gap-2"
                @submit.prevent="approveEstimate"
            >
                <FormField
                    label="How did the customer approve?"
                    for="approval_note"
                    :error="approvalForm.errors.note"
                    required
                >
                    <Input id="approval_note" v-model="approvalForm.note" />
                </FormField>
                <div>
                    <Button
                        type="submit"
                        size="sm"
                        :disabled="approvalForm.processing"
                    >
                        Record approval
                    </Button>
                </div>
            </form>
        </div>

        <Card v-if="can.update">
            <CardHeader
                ><CardTitle class="text-base"
                    >Edit job details</CardTitle
                ></CardHeader
            >
            <CardContent>
                <form
                    class="grid max-w-3xl gap-4 sm:grid-cols-2"
                    @submit.prevent="saveDetails"
                >
                    <FormField
                        label="Reported problem"
                        for="edit_reported_problem"
                        :error="detailsForm.errors.reported_problem"
                        class="sm:col-span-2"
                        required
                    >
                        <textarea
                            id="edit_reported_problem"
                            v-model="detailsForm.reported_problem"
                            rows="3"
                            maxlength="2000"
                            :class="textarea"
                        />
                    </FormField>
                    <FormField
                        label="Device condition"
                        for="edit_device_condition"
                        :error="detailsForm.errors.device_condition"
                    >
                        <textarea
                            id="edit_device_condition"
                            v-model="detailsForm.device_condition"
                            rows="2"
                            maxlength="2000"
                            :class="textarea"
                        />
                    </FormField>
                    <FormField
                        label="Physical damage"
                        for="edit_physical_damage"
                        :error="detailsForm.errors.physical_damage"
                    >
                        <textarea
                            id="edit_physical_damage"
                            v-model="detailsForm.physical_damage"
                            rows="2"
                            maxlength="2000"
                            :class="textarea"
                        />
                    </FormField>
                    <FormField
                        label="Accessories received"
                        for="edit_accessories_received"
                        :error="detailsForm.errors.accessories_received"
                        class="sm:col-span-2"
                    >
                        <Input
                            id="edit_accessories_received"
                            v-model="detailsForm.accessories_received"
                            maxlength="1000"
                        />
                    </FormField>
                    <FormField
                        label="IMEI"
                        for="edit_imei"
                        :error="detailsForm.errors.imei"
                        hint="14 to 16 digits."
                    >
                        <Input
                            id="edit_imei"
                            v-model="detailsForm.imei"
                            inputmode="numeric"
                        />
                    </FormField>
                    <FormField
                        label="Serial number"
                        for="edit_serial_number"
                        :error="detailsForm.errors.serial_number"
                    >
                        <Input
                            id="edit_serial_number"
                            v-model="detailsForm.serial_number"
                            maxlength="60"
                        />
                    </FormField>
                    <FormField
                        label="Color"
                        for="edit_color"
                        :error="detailsForm.errors.color"
                    >
                        <Input
                            id="edit_color"
                            v-model="detailsForm.color"
                            maxlength="50"
                        />
                    </FormField>
                    <FormField
                        label="Estimated completion"
                        for="edit_estimated_completion_at"
                        :error="detailsForm.errors.estimated_completion_at"
                    >
                        <Input
                            id="edit_estimated_completion_at"
                            v-model="detailsForm.estimated_completion_at"
                            type="date"
                        />
                    </FormField>
                    <FormField
                        label="Priority"
                        for="edit_priority"
                        :error="detailsForm.errors.priority"
                    >
                        <NativeSelect
                            id="edit_priority"
                            v-model="detailsForm.priority"
                            :options="[
                                { value: 'normal', label: 'Normal' },
                                { value: 'urgent', label: 'Urgent' },
                            ]"
                        />
                    </FormField>
                    <div class="sm:col-span-2">
                        <Button
                            type="submit"
                            :disabled="
                                detailsForm.processing || !detailsForm.isDirty
                            "
                        >
                            <Spinner v-if="detailsForm.processing" />
                            Save changes
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>

        <Card v-if="can.assign">
            <CardHeader
                ><CardTitle class="text-base">Technician</CardTitle></CardHeader
            >
            <CardContent>
                <form
                    class="grid max-w-2xl items-start gap-4 sm:grid-cols-[1fr_auto]"
                    @submit.prevent="assign"
                >
                    <FormField
                        label="Assigned technician"
                        for="technician_id"
                        :error="assignForm.errors.technician_id"
                        hint="Technicians assigned to this branch."
                    >
                        <NativeSelect
                            id="technician_id"
                            v-model="assignForm.technician_id"
                            placeholder="Unassigned"
                            :options="technicians"
                        />
                    </FormField>
                    <Button
                        type="submit"
                        class="sm:mt-[1.65rem]"
                        :disabled="
                            assignForm.processing ||
                            assignForm.technician_id === job.technician_id
                        "
                    >
                        <Spinner v-if="assignForm.processing" />
                        Save
                    </Button>
                </form>
            </CardContent>
        </Card>

        <Card v-if="transitions.length">
            <CardHeader
                ><CardTitle class="text-base"
                    >Change status</CardTitle
                ></CardHeader
            >
            <CardContent>
                <form
                    class="grid max-w-2xl gap-4"
                    @submit.prevent="changeStatus"
                >
                    <FormField
                        label="Move to"
                        for="status"
                        :error="form.errors.status"
                        required
                    >
                        <NativeSelect
                            id="status"
                            v-model="form.status"
                            placeholder="Select next status"
                            :options="
                                transitions.map((t) => ({
                                    value: t.code,
                                    label: t.label,
                                }))
                            "
                        />
                    </FormField>

                    <template v-if="chosen?.is_release">
                        <FormField
                            label="Customer's full name"
                            for="confirm_name"
                            :error="form.errors.confirm_name"
                            :hint="`Ask the customer to confirm: ${customer.full_name}`"
                            required
                        >
                            <Input
                                id="confirm_name"
                                v-model="form.confirm_name"
                                autocomplete="off"
                            />
                        </FormField>
                        <FormField
                            v-if="release.can_set_warranty"
                            label="Warranty days for this release"
                            for="warranty_days"
                            :error="form.errors.warranty_days"
                            :hint="`Leave empty to use ${release.warranty_days} days. Enter 0 for no warranty.`"
                        >
                            <Input
                                id="warranty_days"
                                v-model="form.warranty_days"
                                type="number"
                                min="0"
                                max="3650"
                                class="w-40"
                            />
                        </FormField>
                        <p
                            v-if="owes"
                            class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
                        >
                            Unpaid balance: {{ formatMoney(job.balance) }}.
                            <span v-if="!can.overrideBalance"
                                >Payment is required before release.</span
                            >
                            <label v-else class="mt-2 flex items-center gap-2">
                                <input
                                    v-model="form.override_balance"
                                    type="checkbox"
                                    class="size-4"
                                />
                                Release with the balance unpaid. A reason is
                                required.
                            </label>
                        </p>
                    </template>

                    <FormField
                        v-if="chosen"
                        :label="
                            approving
                                ? 'How did the customer approve?'
                                : chosen.requires_remarks ||
                                    form.override_balance
                                  ? 'Reason'
                                  : 'Remarks (optional)'
                        "
                        for="remarks"
                        :error="form.errors.remarks"
                        :required="
                            chosen.requires_remarks || form.override_balance
                        "
                    >
                        <textarea
                            id="remarks"
                            v-model="form.remarks"
                            rows="2"
                            maxlength="500"
                            class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                        />
                    </FormField>

                    <div>
                        <Button
                            type="submit"
                            :disabled="form.processing || !form.status"
                        >
                            <Spinner v-if="form.processing" />
                            Update status
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>

        <DiagnosisPanel
            :job-id="job.id"
            :diagnoses="diagnoses"
            :estimate="totals.estimate"
            :can-diagnose="can.diagnose"
        />

        <PartsPanel
            :job-id="job.id"
            :branch-id="job.branch_id"
            :parts="parts"
            :can-record="can.recordCharges"
            :can-override-price="can.overridePrice"
            :can-allow-negative="can.allowNegative"
            :is-claim="claim_of !== null"
        />

        <PaymentsPanel
            :job-id="job.id"
            :payments="payments"
            :transaction="transaction"
            :methods="paymentMethods"
            :drawer-open="drawerOpen"
            :balance="totals.balance"
            :can-take="can.takePayment"
        />

        <ChargesPanel
            :job-id="job.id"
            :charges="charges"
            :totals="totals"
            :services="services"
            :can-record="can.recordCharges"
            :can-custom="can.customCharges"
            :can-override-price="can.overridePrice"
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Problem and condition</CardTitle
                ></CardHeader
            >
            <CardContent>
                <dl class="grid gap-4 text-sm sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <dt class="text-muted-foreground">Reported problem</dt>
                        <dd class="whitespace-pre-line">
                            {{ job.reported_problem }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Device condition</dt>
                        <dd class="whitespace-pre-line">
                            {{ job.device_condition ?? '—' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Physical damage</dt>
                        <dd class="whitespace-pre-line">
                            {{ job.physical_damage ?? '—' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">
                            Accessories received
                        </dt>
                        <dd class="whitespace-pre-line">
                            {{ job.accessories_received ?? '—' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Initial diagnosis</dt>
                        <dd class="whitespace-pre-line">
                            {{ job.initial_diagnosis ?? '—' }}
                        </dd>
                    </div>
                </dl>
            </CardContent>
        </Card>

        <Card v-if="photos.length">
            <CardHeader
                ><CardTitle class="text-base">Photos</CardTitle></CardHeader
            >
            <CardContent
                class="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-6"
            >
                <a
                    v-for="photo in photos"
                    :key="photo.id"
                    :href="photo.url"
                    target="_blank"
                    rel="noopener"
                >
                    <img
                        :src="photo.url"
                        :alt="photo.caption ?? `${photo.stage} photo`"
                        class="aspect-square w-full rounded-md border object-cover"
                        loading="lazy"
                    />
                </a>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Status history</CardTitle
                ></CardHeader
            >
            <CardContent>
                <ol class="space-y-3 text-sm">
                    <li
                        v-for="h in history"
                        :key="h.id"
                        class="flex flex-col gap-1 border-l-2 pl-3"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <RepairStatusBadge v-if="h.from" :status="h.from" />
                            <span v-if="h.from" aria-hidden="true">→</span>
                            <RepairStatusBadge :status="h.to" />
                        </div>
                        <p class="text-muted-foreground">
                            {{ h.by }} · {{ formatDateTime(h.at) }}
                        </p>
                        <p v-if="h.remarks">{{ h.remarks }}</p>
                    </li>
                </ol>
            </CardContent>
        </Card>
    </div>
</template>
