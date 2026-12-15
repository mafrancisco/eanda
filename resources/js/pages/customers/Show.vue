<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Pencil, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import ConfirmDialog from '@/components/app/ConfirmDialog.vue';
import DataTable from '@/components/app/DataTable.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { destroy, edit, index } from '@/routes/customers';

type Repair = {
    id: number;
    tracking_number: string;
    device: string | null;
    status: string;
    received_at: string;
    estimated_cost: string;
};

type DeviceRow = {
    id: number;
    name: string;
    imei: string | null;
    serial_number: string | null;
    color: string | null;
};

const props = defineProps<{
    customer: {
        id: number;
        customer_code: string;
        full_name: string;
        phone: string;
        email: string | null;
        address: string | null;
        notes: string | null;
        registered_at: string | null;
        is_repeat: boolean;
    };
    devices: DeviceRow[];
    repairs: Repair[];
    can: { update: boolean; delete: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Customers', href: index() }] },
});

const tab = ref<'repairs' | 'devices'>('repairs');
const confirmOpen = ref(false);
const processing = ref(false);
const error = ref<string | undefined>();

function remove(): void {
    router.delete(destroy.url(props.customer.id), {
        onStart: () => (processing.value = true),
        onFinish: () => (processing.value = false),
        onError: (errors) => (error.value = errors.delete),
    });
}

const repairColumns = [
    { key: 'tracking_number', label: 'Job' },
    { key: 'device', label: 'Device' },
    { key: 'status', label: 'Status' },
    { key: 'received_at', label: 'Received', hideOnMobile: true },
    { key: 'estimated_cost', label: 'Estimate', class: 'text-right' },
];

const deviceColumns = [
    { key: 'name', label: 'Device' },
    { key: 'imei', label: 'IMEI' },
    { key: 'serial_number', label: 'Serial', hideOnMobile: true },
    { key: 'color', label: 'Color', hideOnMobile: true },
];
</script>

<template>
    <Head :title="customer.full_name" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="customer.full_name"
            :description="`${customer.customer_code}${customer.is_repeat ? ' · Repeat customer' : ''}`"
        >
            <template #actions>
                <Button v-if="can.update" variant="outline" as-child>
                    <Link :href="edit(customer.id)"><Pencil /> Edit</Link>
                </Button>
                <Button
                    v-if="can.delete"
                    variant="outline"
                    @click="confirmOpen = true"
                >
                    <Trash2 class="text-destructive" /> Delete
                </Button>
            </template>
        </PageHeader>

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Contact</CardTitle></CardHeader
            >
            <CardContent>
                <dl class="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <dt class="text-muted-foreground">Phone</dt>
                        <dd class="font-medium">{{ customer.phone }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Email</dt>
                        <dd class="font-medium">{{ customer.email ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Address</dt>
                        <dd class="font-medium">
                            {{ customer.address ?? '—' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted-foreground">Registered</dt>
                        <dd class="font-medium">
                            {{ formatDate(customer.registered_at) }}
                        </dd>
                    </div>
                    <div
                        v-if="customer.notes"
                        class="sm:col-span-2 lg:col-span-4"
                    >
                        <dt class="text-muted-foreground">Notes</dt>
                        <dd class="whitespace-pre-line">
                            {{ customer.notes }}
                        </dd>
                    </div>
                </dl>
            </CardContent>
        </Card>

        <div class="flex gap-1 border-b" role="tablist">
            <button
                v-for="t in [
                    { id: 'repairs', label: `Repairs (${repairs.length})` },
                    { id: 'devices', label: `Devices (${devices.length})` },
                ] as const"
                :key="t.id"
                role="tab"
                type="button"
                :aria-selected="tab === t.id"
                class="-mb-px border-b-2 px-4 py-2 text-sm font-medium"
                :class="
                    tab === t.id
                        ? 'border-primary text-foreground'
                        : 'border-transparent text-muted-foreground hover:text-foreground'
                "
                @click="tab = t.id"
            >
                {{ t.label }}
            </button>
        </div>

        <DataTable
            v-if="tab === 'repairs'"
            :columns="repairColumns"
            :rows="repairs"
            empty-title="No repairs yet"
            empty-description="Repair jobs for this customer appear here."
        >
            <template #cell-received_at="{ row }">{{
                formatDateTime(row.received_at)
            }}</template>
            <template #cell-estimated_cost="{ row }">{{
                formatMoney(row.estimated_cost)
            }}</template>
        </DataTable>

        <DataTable
            v-else
            :columns="deviceColumns"
            :rows="devices"
            empty-title="No devices yet"
            empty-description="Devices are saved when a repair is received."
        />
    </div>

    <ConfirmDialog
        v-model:open="confirmOpen"
        :title="`Delete ${customer.full_name}?`"
        description="Only customers without repair history can be deleted."
        confirm-label="Delete"
        destructive
        :processing="processing"
        :error="error"
        @confirm="remove"
    />
</template>
