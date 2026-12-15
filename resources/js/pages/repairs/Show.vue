<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { KeyRound } from '@lucide/vue';
import PageHeader from '@/components/app/PageHeader.vue';
import RepairStatusBadge from '@/components/app/RepairStatusBadge.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { show as customerShow } from '@/routes/customers';
import { index } from '@/routes/repairs';

type Status = { code: string; label: string; color: string };

defineProps<{
    job: {
        id: number;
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
</script>

<template>
    <Head :title="job.tracking_number" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="job.tracking_number"
            :description="`${job.branch} · received ${formatDateTime(job.received_at)} by ${job.received_by}`"
        >
            <template #actions>
                <span
                    v-if="job.priority === 'urgent'"
                    class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800 dark:bg-red-500/15 dark:text-red-300"
                    >Urgent</span
                >
                <RepairStatusBadge :status="job.status" />
            </template>
        </PageHeader>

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
                    <p
                        v-if="job.has_passcode"
                        class="flex items-center gap-1.5 text-muted-foreground"
                    >
                        <KeyRound class="size-4" /> Passcode stored (hidden)
                    </p>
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
