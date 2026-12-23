<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowUpRight,
    ChevronRight,
    CircleAlert,
} from '@lucide/vue';
import { computed } from 'vue';
import BarList from '@/components/charts/BarList.vue';
import StatusBar from '@/components/charts/StatusBar.vue';
import TrendChart from '@/components/charts/TrendChart.vue';
import ReportFilterBar from '@/components/reports/ReportFilterBar.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatMoney } from '@/lib/format';
import { dashboard } from '@/routes';
import { branch as branchDashboard } from '@/routes/dashboard';
import { show as reportShow } from '@/routes/reports';

type Option = { value: string | number; label: string };
type Kpi = {
    key: string;
    label: string;
    value: string | number;
    type: 'money' | 'int';
    basis: string;
    report: string | null;
};
type OverviewRow = {
    id: number;
    code: string;
    name: string;
    sales: string;
    transactions: number;
    collections: string;
    pending_repairs: number;
    completed_repairs: number;
    outstanding: string;
    inventory_value: string | null;
    low_stock: number;
};

const props = defineProps<{
    scope: 'central' | 'branch';
    branch: { id: number; code: string; name: string } | null;
    kpis: Kpi[];
    charts: {
        trend: { label: string; sales: string; collections: string }[];
        monthly: {
            this_year: number;
            last_year: number;
            current: string[];
            previous: string[];
        };
        by_branch: { label: string; value: string }[];
        by_type: { label: string; value: string; count: number }[];
        repair_status: { label: string; color: string; value: number }[];
        top_parts: { label: string; units: number; revenue: string }[];
        top_services: { label: string; times: number; revenue: string }[];
        inventory_by_branch: {
            label: string;
            units: number;
            value: string | null;
        }[];
    };
    overview: OverviewRow[];
    performance: {
        label: string;
        sales: string;
        collections: string;
        repairs: number;
    }[];
    queue: { label: string; value: number; href: string | null }[];
    applied: Record<string, string>;
    options: {
        branches: Option[];
        types: Option[];
        methods: Option[];
        staff: Option[];
        statuses: Option[];
    };
    branchLocked: boolean;
    can: { reports: boolean; seeCost: boolean };
}>();

const peso = (v: number) => formatMoney(v);
const compact = (v: number) =>
    v >= 1_000_000
        ? `₱${(v / 1_000_000).toFixed(1)}M`
        : v >= 1_000
          ? `₱${(v / 1_000).toFixed(v >= 10_000 ? 0 : 1)}k`
          : `₱${Math.round(v)}`;
const months = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'May',
    'Jun',
    'Jul',
    'Aug',
    'Sep',
    'Oct',
    'Nov',
    'Dec',
];

const url = computed(() =>
    props.branchLocked && props.branch
        ? branchDashboard.url(props.branch.id)
        : dashboard.url(),
);
const filterSet = computed(() => [
    'dates',
    ...(props.branchLocked ? [] : ['branch']),
    'type',
    'method',
    'staff',
    'status',
]);
const showBranches = computed(() => props.overview.length > 1);
const reportLink = (key: string) =>
    reportShow.url(key, { query: props.applied });
const trendShort = (label: string) => label.slice(5).replace('-', '/');
const openBranch = (id: number) =>
    router.visit(
        branchDashboard.url(id, {
            query: { from: props.applied.from, to: props.applied.to },
        }),
    );
</script>

<template>
    <div class="flex flex-col gap-6">
        <div class="flex flex-wrap items-center gap-3">
            <Link
                v-if="branchLocked"
                :href="dashboard()"
                class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
                ><ArrowLeft class="size-4" /> All branches</Link
            >
            <span
                class="inline-flex items-center rounded-full border px-3 py-1 text-xs font-medium tracking-wide text-muted-foreground uppercase"
            >
                {{
                    scope === 'central' && !branch
                        ? 'Central dashboard · every branch'
                        : `Branch dashboard · ${branch?.name ?? 'your branches'}`
                }}
            </span>
        </div>

        <ReportFilterBar
            :key="url"
            :url="url"
            :use="filterSet"
            :applied="applied"
            :options="options"
        />

        <!-- KPI cards -->
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-5">
            <component
                :is="k.report && can.reports ? Link : 'div'"
                v-for="k in kpis"
                :key="k.key"
                :href="k.report ? reportLink(k.report) : undefined"
                class="group relative overflow-hidden rounded-2xl border bg-card p-3 transition-colors sm:p-4"
                :class="
                    k.report && can.reports
                        ? 'hover:border-foreground/20 hover:bg-muted/30'
                        : ''
                "
            >
                <p class="text-xs font-medium text-muted-foreground">
                    {{ k.label }}
                </p>
                <p
                    class="mt-2 text-lg font-semibold tracking-tight break-words tabular-nums sm:text-2xl"
                >
                    {{
                        k.type === 'money'
                            ? formatMoney(k.value as string)
                            : Number(k.value).toLocaleString()
                    }}
                </p>
                <p class="mt-1 text-[11px] text-muted-foreground">
                    {{ k.basis }}
                </p>
                <ArrowUpRight
                    v-if="k.report && can.reports"
                    class="absolute top-4 right-4 size-4 text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100"
                />
            </component>
        </div>

        <!-- Manager queue -->
        <Card v-if="queue.length">
            <CardHeader
                ><CardTitle class="flex items-center gap-2 text-base"
                    ><CircleAlert class="size-4 text-amber-500" /> Needs your
                    attention</CardTitle
                ></CardHeader
            >
            <CardContent>
                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                    <Link
                        v-for="q in queue"
                        :key="q.label"
                        :href="q.href ?? '#'"
                        class="flex items-center justify-between rounded-xl border px-3 py-2.5 text-sm transition-colors hover:bg-muted/40"
                        :class="
                            q.value > 0
                                ? 'border-amber-300/70 bg-amber-50/50 dark:border-amber-500/30 dark:bg-amber-500/5'
                                : ''
                        "
                    >
                        <span>{{ q.label }}</span>
                        <span
                            class="text-base font-semibold tabular-nums"
                            :class="q.value > 0 ? '' : 'text-muted-foreground'"
                            >{{ q.value }}</span
                        >
                    </Link>
                </div>
            </CardContent>
        </Card>

        <!-- Trends -->
        <div class="grid gap-4 xl:grid-cols-2">
            <Card>
                <CardHeader
                    ><CardTitle class="text-base"
                        >Daily sales and collections</CardTitle
                    ></CardHeader
                >
                <CardContent>
                    <TrendChart
                        :labels="charts.trend.map((t) => trendShort(t.label))"
                        :series="[
                            {
                                name: 'Net sales',
                                color: 'var(--color-chart-1)',
                                values: charts.trend.map((t) =>
                                    Number(t.sales),
                                ),
                            },
                            {
                                name: 'Net collections',
                                color: 'var(--color-chart-2)',
                                values: charts.trend.map((t) =>
                                    Number(t.collections),
                                ),
                            },
                        ]"
                        :format="compact"
                    />
                </CardContent>
            </Card>
            <Card>
                <CardHeader
                    ><CardTitle class="text-base"
                        >Monthly sales, {{ charts.monthly.this_year }} against
                        {{ charts.monthly.last_year }}</CardTitle
                    ></CardHeader
                >
                <CardContent>
                    <TrendChart
                        :labels="months"
                        :label-every="1"
                        :series="[
                            {
                                name: String(charts.monthly.this_year),
                                color: 'var(--color-chart-1)',
                                values: charts.monthly.current.map(Number),
                            },
                            {
                                name: String(charts.monthly.last_year),
                                color: 'var(--color-chart-4)',
                                values: charts.monthly.previous.map(Number),
                            },
                        ]"
                        :format="compact"
                    />
                </CardContent>
            </Card>
        </div>

        <div class="grid gap-4 lg:grid-cols-2 xl:grid-cols-3">
            <Card v-if="showBranches">
                <CardHeader
                    ><CardTitle class="text-base"
                        >Sales by branch</CardTitle
                    ></CardHeader
                >
                <CardContent
                    ><BarList
                        :items="
                            charts.by_branch.map((b) => ({
                                label: b.label,
                                value: Number(b.value),
                            }))
                        "
                        :format="peso"
                /></CardContent>
            </Card>
            <Card>
                <CardHeader
                    ><CardTitle class="text-base"
                        >Sales by type</CardTitle
                    ></CardHeader
                >
                <CardContent
                    ><BarList
                        :items="
                            charts.by_type.map((t) => ({
                                label: t.label,
                                value: Number(t.value),
                                hint: `${t.count}×`,
                            }))
                        "
                        :format="peso"
                        color="var(--color-chart-2)"
                /></CardContent>
            </Card>
            <Card>
                <CardHeader
                    ><CardTitle class="text-base"
                        >Repair status (jobs received in the range)</CardTitle
                    ></CardHeader
                >
                <CardContent
                    ><StatusBar :items="charts.repair_status"
                /></CardContent>
            </Card>
            <Card>
                <CardHeader
                    ><CardTitle class="text-base"
                        >Top-selling parts</CardTitle
                    ></CardHeader
                >
                <CardContent>
                    <BarList
                        :items="
                            charts.top_parts.map((p) => ({
                                label: p.label,
                                value: p.units,
                                hint: formatMoney(p.revenue),
                            }))
                        "
                        :format="(v) => `${v} sold`"
                        color="var(--color-chart-3)"
                    />
                </CardContent>
            </Card>
            <Card>
                <CardHeader>
                    <CardTitle class="text-base"
                        >Top services by revenue</CardTitle
                    >
                    <p class="text-xs text-muted-foreground">
                        Services have no recorded cost, so margin cannot be
                        shown.
                    </p>
                </CardHeader>
                <CardContent>
                    <BarList
                        :items="
                            charts.top_services.map((s) => ({
                                label: s.label,
                                value: Number(s.revenue),
                                hint: `${s.times}×`,
                            }))
                        "
                        :format="peso"
                        color="var(--color-chart-5)"
                    />
                </CardContent>
            </Card>
            <Card>
                <CardHeader
                    ><CardTitle class="text-base"
                        >Inventory per branch</CardTitle
                    ></CardHeader
                >
                <CardContent>
                    <BarList
                        :items="
                            charts.inventory_by_branch.map((b) => ({
                                label: b.label,
                                value: can.seeCost ? Number(b.value) : b.units,
                                hint: can.seeCost
                                    ? `${b.units} units`
                                    : undefined,
                            }))
                        "
                        :format="can.seeCost ? peso : (v) => `${v} units`"
                        color="var(--color-chart-4)"
                        empty="No stock in these branches."
                    />
                </CardContent>
            </Card>
        </div>

        <!-- Branch performance and overview -->
        <Card v-if="showBranches">
            <CardHeader
                ><CardTitle class="text-base"
                    >Branch performance</CardTitle
                ></CardHeader
            >
            <CardContent>
                <div class="grid gap-6 md:grid-cols-3">
                    <div>
                        <p
                            class="mb-3 text-xs font-medium text-muted-foreground"
                        >
                            Net sales
                        </p>
                        <BarList
                            :items="
                                performance.map((p) => ({
                                    label: p.label,
                                    value: Number(p.sales),
                                }))
                            "
                            :format="peso"
                        />
                    </div>
                    <div>
                        <p
                            class="mb-3 text-xs font-medium text-muted-foreground"
                        >
                            Net collections
                        </p>
                        <BarList
                            :items="
                                performance.map((p) => ({
                                    label: p.label,
                                    value: Number(p.collections),
                                }))
                            "
                            :format="peso"
                            color="var(--color-chart-2)"
                        />
                    </div>
                    <div>
                        <p
                            class="mb-3 text-xs font-medium text-muted-foreground"
                        >
                            Repairs released
                        </p>
                        <BarList
                            :items="
                                performance.map((p) => ({
                                    label: p.label,
                                    value: p.repairs,
                                }))
                            "
                            color="var(--color-chart-3)"
                        />
                    </div>
                </div>
            </CardContent>
        </Card>

        <div
            v-if="showBranches"
            class="overflow-hidden rounded-xl border bg-card"
        >
            <div class="flex items-center justify-between border-b px-4 py-3">
                <h2 class="text-base font-semibold">Branch overview</h2>
                <span class="text-xs text-muted-foreground"
                    >Open a branch for its own dashboard</span
                >
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th class="px-4 py-2.5 font-medium">Branch</th>
                            <th class="px-4 py-2.5 text-right font-medium">
                                Net sales
                            </th>
                            <th class="px-4 py-2.5 text-right font-medium">
                                Sales
                            </th>
                            <th class="px-4 py-2.5 text-right font-medium">
                                Collections
                            </th>
                            <th class="px-4 py-2.5 text-right font-medium">
                                Pending repairs
                            </th>
                            <th class="px-4 py-2.5 text-right font-medium">
                                Released
                            </th>
                            <th class="px-4 py-2.5 text-right font-medium">
                                Owed today
                            </th>
                            <th
                                v-if="can.seeCost"
                                class="px-4 py-2.5 text-right font-medium"
                            >
                                Stock value
                            </th>
                            <th class="px-4 py-2.5 text-right font-medium">
                                Low stock
                            </th>
                            <th class="w-8" />
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="r in overview"
                            :key="r.id"
                            class="cursor-pointer hover:bg-muted/30"
                            @click="openBranch(r.id)"
                        >
                            <td class="px-4 py-2.5">
                                <span class="font-medium">{{
                                    r.name
                                }}</span> <span
                                    class="text-xs text-muted-foreground"
                                    >{{ r.code }}</span
                                >
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">
                                {{ formatMoney(r.sales) }}
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">
                                {{ r.transactions }}
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">
                                {{ formatMoney(r.collections) }}
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">
                                {{ r.pending_repairs }}
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">
                                {{ r.completed_repairs }}
                            </td>
                            <td
                                class="px-4 py-2.5 text-right tabular-nums"
                                :class="
                                    Number(r.outstanding) > 0
                                        ? 'text-amber-700 dark:text-amber-400'
                                        : ''
                                "
                            >
                                {{ formatMoney(r.outstanding) }}
                            </td>
                            <td
                                v-if="can.seeCost"
                                class="px-4 py-2.5 text-right tabular-nums"
                            >
                                {{ formatMoney(r.inventory_value) }}
                            </td>
                            <td
                                class="px-4 py-2.5 text-right tabular-nums"
                                :class="
                                    r.low_stock > 0
                                        ? 'font-medium text-red-600'
                                        : ''
                                "
                            >
                                {{ r.low_stock }}
                            </td>
                            <td class="px-2">
                                <ChevronRight
                                    class="size-4 text-muted-foreground"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
