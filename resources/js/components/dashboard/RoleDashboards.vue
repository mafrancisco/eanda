<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    AlarmClock,
    ArrowRight,
    Banknote,
    Boxes,
    ClipboardList,
    PackageCheck,
    PackageOpen,
    ShoppingCart,
    Truck,
    Wrench,
} from '@lucide/vue';
import StatusBar from '@/components/charts/StatusBar.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime, formatMoney } from '@/lib/format';
import { index as balancesIndex } from '@/routes/balances';
import { show as drawerShow } from '@/routes/cash-drawers';
import { index as countsIndex } from '@/routes/inventory/counts';
import { index as stocksIndex } from '@/routes/inventory/stocks';
import { index as transfersIndex } from '@/routes/inventory/transfers';
import { index as posIndex } from '@/routes/pos';
import { index as ordersIndex } from '@/routes/purchasing/orders';
import { mine, show as repairShow } from '@/routes/repairs';

type Job = {
    id: number;
    tracking_number: string;
    status: string;
    priority: string;
    due: string | null;
    customer: string;
    device: string;
    overdue: boolean;
};

defineProps<{
    view: 'cashier' | 'technician' | 'inventory' | 'basic';
    cashier?: {
        drawer: {
            id: number;
            opened_at: string;
            expected: string | null;
        } | null;
        today: { count: number; sales: string; collected: string };
        ready: {
            id: number;
            tracking_number: string;
            customer: string;
            phone: string;
            balance: string;
            ready_at: string | null;
        }[];
        owed_count: number;
    };
    technician?: {
        by_status: { label: string; color: string; value: number }[];
        due: Job[];
        awaiting_parts: Job[];
    };
    inventory?: {
        low_count: number;
        low: {
            product: string;
            sku: string;
            on_hand: number;
            reorder_level: number;
            branch: string;
        }[];
        incoming: number;
        to_release: number;
        to_receive: number;
        open_counts: number;
    };
}>();
</script>

<template>
    <!-- Cashier -->
    <div v-if="view === 'cashier' && cashier" class="flex flex-col gap-4">
        <div class="grid gap-3 md:grid-cols-3">
            <Card class="md:col-span-1">
                <CardContent
                    class="flex h-full flex-col justify-between gap-4 p-5"
                >
                    <div class="flex items-center gap-2 text-sm font-medium">
                        <Banknote class="size-4" /> Cash drawer
                    </div>
                    <template v-if="cashier.drawer">
                        <div>
                            <p class="text-xs text-muted-foreground">
                                Open since
                                {{ formatDateTime(cashier.drawer.opened_at) }}
                            </p>
                            <p
                                v-if="cashier.drawer.expected !== null"
                                class="mt-1 text-2xl font-semibold tabular-nums"
                            >
                                {{ formatMoney(cashier.drawer.expected) }}
                                <span
                                    class="text-xs font-normal text-muted-foreground"
                                    >in the drawer</span
                                >
                            </p>
                        </div>
                        <Button variant="outline" as-child
                            ><Link :href="drawerShow(cashier.drawer.id)"
                                >View drawer <ArrowRight /></Link
                        ></Button>
                    </template>
                    <template v-else>
                        <p class="text-sm text-muted-foreground">
                            No drawer open. Open one before taking cash.
                        </p>
                        <Button as-child
                            ><Link :href="posIndex()"
                                >Open the till <ArrowRight /></Link
                        ></Button>
                    </template>
                </CardContent>
            </Card>
            <Card>
                <CardContent class="flex h-full flex-col gap-1 p-5">
                    <p class="text-xs font-medium text-muted-foreground">
                        Your sales today
                    </p>
                    <p class="text-2xl font-semibold tabular-nums">
                        {{ formatMoney(cashier.today.sales) }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{ cashier.today.count }} sale{{
                            cashier.today.count === 1 ? '' : 's'
                        }}
                        · {{ formatMoney(cashier.today.collected) }} collected
                    </p>
                </CardContent>
            </Card>
            <Card>
                <CardContent
                    class="flex h-full flex-col justify-between gap-3 p-5"
                >
                    <div>
                        <p class="text-xs font-medium text-muted-foreground">
                            Open balances in this branch
                        </p>
                        <p class="text-2xl font-semibold tabular-nums">
                            {{ cashier.owed_count }}
                        </p>
                    </div>
                    <div class="flex gap-2">
                        <Button as-child
                            ><Link :href="posIndex()"
                                ><ShoppingCart /> New sale</Link
                            ></Button
                        >
                        <Button variant="outline" as-child
                            ><Link :href="balancesIndex()"
                                >Balances</Link
                            ></Button
                        >
                    </div>
                </CardContent>
            </Card>
        </div>
        <Card>
            <CardHeader
                ><CardTitle class="flex items-center gap-2 text-base"
                    ><PackageCheck class="size-4" /> Ready for pickup</CardTitle
                ></CardHeader
            >
            <CardContent>
                <p
                    v-if="!cashier.ready.length"
                    class="text-sm text-muted-foreground"
                >
                    No device is waiting for its owner.
                </p>
                <ul v-else class="divide-y text-sm">
                    <li
                        v-for="r in cashier.ready"
                        :key="r.id"
                        class="flex flex-wrap items-center justify-between gap-2 py-2"
                    >
                        <Link
                            :href="repairShow(r.id)"
                            class="font-medium hover:underline"
                            >{{ r.tracking_number }}</Link
                        >
                        <span class="text-muted-foreground"
                            >{{ r.customer }} · {{ r.phone }}</span
                        >
                        <span
                            class="tabular-nums"
                            :class="
                                Number(r.balance) > 0
                                    ? 'font-medium text-amber-700 dark:text-amber-400'
                                    : 'text-muted-foreground'
                            "
                            >{{
                                Number(r.balance) > 0
                                    ? `${formatMoney(r.balance)} to pay`
                                    : 'Paid'
                            }}</span
                        >
                    </li>
                </ul>
            </CardContent>
        </Card>
    </div>

    <!-- Technician -->
    <div
        v-else-if="view === 'technician' && technician"
        class="flex flex-col gap-4"
    >
        <Card>
            <CardHeader class="flex-row items-center justify-between">
                <CardTitle class="flex items-center gap-2 text-base"
                    ><Wrench class="size-4" /> Your open jobs</CardTitle
                >
                <Button variant="outline" size="sm" as-child
                    ><Link :href="mine()">My jobs board <ArrowRight /></Link
                ></Button>
            </CardHeader>
            <CardContent
                ><StatusBar
                    :items="technician.by_status.filter((s) => s.value > 0)"
            /></CardContent>
        </Card>
        <div class="grid gap-4 lg:grid-cols-2">
            <Card
                v-for="block in [
                    {
                        title: 'Due first',
                        icon: AlarmClock,
                        jobs: technician.due,
                        empty: 'Nothing assigned to you.',
                    },
                    {
                        title: 'Waiting for parts',
                        icon: PackageOpen,
                        jobs: technician.awaiting_parts,
                        empty: 'No job is waiting for parts.',
                    },
                ]"
                :key="block.title"
            >
                <CardHeader
                    ><CardTitle class="flex items-center gap-2 text-base"
                        ><component :is="block.icon" class="size-4" />
                        {{ block.title }}</CardTitle
                    ></CardHeader
                >
                <CardContent>
                    <p
                        v-if="!block.jobs.length"
                        class="text-sm text-muted-foreground"
                    >
                        {{ block.empty }}
                    </p>
                    <ul v-else class="divide-y text-sm">
                        <li
                            v-for="j in block.jobs"
                            :key="j.id"
                            class="flex flex-wrap items-center justify-between gap-2 py-2"
                        >
                            <span>
                                <Link
                                    :href="repairShow(j.id)"
                                    class="font-medium hover:underline"
                                    >{{ j.tracking_number }}</Link
                                >
                                <span
                                    v-if="j.priority === 'urgent'"
                                    class="ml-2 rounded bg-red-100 px-1.5 py-0.5 text-[11px] font-medium text-red-700 dark:bg-red-500/15 dark:text-red-300"
                                    >Urgent</span
                                >
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ j.device }} · {{ j.customer }} ·
                                    {{ j.status }}</span
                                >
                            </span>
                            <span
                                class="text-xs"
                                :class="
                                    j.overdue
                                        ? 'font-medium text-red-600'
                                        : 'text-muted-foreground'
                                "
                                >{{
                                    j.due
                                        ? `Due ${formatDateTime(j.due)}`
                                        : 'No due date'
                                }}</span
                            >
                        </li>
                    </ul>
                </CardContent>
            </Card>
        </div>
    </div>

    <!-- Inventory staff -->
    <div
        v-else-if="view === 'inventory' && inventory"
        class="flex flex-col gap-4"
    >
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Link
                v-for="tile in [
                    {
                        label: 'Low-stock items',
                        value: inventory.low_count,
                        href: stocksIndex.url({ query: { status: 'reorder' } }),
                        icon: Boxes,
                    },
                    {
                        label: 'Transfers on the way in',
                        value: inventory.incoming,
                        href: transfersIndex.url({
                            query: {
                                status: 'in_transit',
                                direction: 'incoming',
                            },
                        }),
                        icon: Truck,
                    },
                    {
                        label: 'Transfers to send out',
                        value: inventory.to_release,
                        href: transfersIndex.url({
                            query: {
                                status: 'approved',
                                direction: 'outgoing',
                            },
                        }),
                        icon: Truck,
                    },
                    {
                        label: 'Orders to receive',
                        value: inventory.to_receive,
                        href: ordersIndex.url({ query: { status: 'ordered' } }),
                        icon: PackageCheck,
                    },
                ]"
                :key="tile.label"
                :href="tile.href"
                class="rounded-2xl border bg-card p-4 transition-colors hover:bg-muted/40"
            >
                <component
                    :is="tile.icon"
                    class="mb-3 size-4 text-muted-foreground"
                />
                <p class="text-2xl font-semibold tabular-nums">
                    {{ tile.value }}
                </p>
                <p class="text-xs text-muted-foreground">{{ tile.label }}</p>
            </Link>
        </div>
        <Card>
            <CardHeader class="flex-row items-center justify-between">
                <CardTitle class="text-base">Running low</CardTitle>
                <Link
                    v-if="inventory.open_counts"
                    :href="countsIndex()"
                    class="flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
                    ><ClipboardList class="size-4" />
                    {{ inventory.open_counts }} count{{
                        inventory.open_counts === 1 ? '' : 's'
                    }}
                    in progress</Link
                >
            </CardHeader>
            <CardContent>
                <p
                    v-if="!inventory.low.length"
                    class="text-sm text-muted-foreground"
                >
                    Nothing is at its reorder level.
                </p>
                <table v-else class="w-full text-sm">
                    <thead class="text-left text-muted-foreground">
                        <tr>
                            <th class="py-2 font-medium">Product</th>
                            <th class="py-2 font-medium">Branch</th>
                            <th class="py-2 text-right font-medium">On hand</th>
                            <th class="py-2 text-right font-medium">
                                Reorder at
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="r in inventory.low"
                            :key="`${r.sku}-${r.branch}`"
                        >
                            <td class="py-2">
                                {{ r.product }}
                                <span class="text-xs text-muted-foreground">{{
                                    r.sku
                                }}</span>
                            </td>
                            <td class="py-2">{{ r.branch }}</td>
                            <td
                                class="py-2 text-right font-medium tabular-nums"
                                :class="r.on_hand <= 0 ? 'text-red-600' : ''"
                            >
                                {{ r.on_hand }}
                            </td>
                            <td
                                class="py-2 text-right text-muted-foreground tabular-nums"
                            >
                                {{ r.reorder_level }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>
    </div>

    <Card v-else>
        <CardContent class="p-6 text-sm text-muted-foreground"
            >Use the menu to get to your work.</CardContent
        >
    </Card>
</template>
