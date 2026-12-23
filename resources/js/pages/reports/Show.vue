<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import {
    ChevronLeft,
    ChevronRight,
    FileSpreadsheet,
    FileText,
    Printer,
    TriangleAlert,
} from '@lucide/vue';
import PageHeader from '@/components/app/PageHeader.vue';
import ReportFilterBar from '@/components/reports/ReportFilterBar.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { formatMoney } from '@/lib/format';
import { formatCell, isNumeric } from '@/lib/reportFormat';
import type { ReportColumn } from '@/lib/reportFormat';
import { exportMethod, index, print, show } from '@/routes/reports';

const props = defineProps<{
    report: {
        key: string;
        title: string;
        description: string;
        group: string;
        filters: string[];
    };
    columns: ReportColumn[];
    rows: {
        rows: Record<string, unknown>[];
        total: number;
        page: number;
        per_page: number;
        last_page: number;
    };
    totals: Record<string, string | number>;
    summary: { label: string; value: string | number; type: string }[];
    notes: string[];
    applied: Record<string, string>;
    options: {
        branches: { value: number; label: string }[];
        types: { value: string; label: string }[];
        methods: { value: number; label: string }[];
        staff: { value: number; label: string }[];
        statuses: { value: string; label: string }[];
    };
    can: { export: boolean };
}>();

// Dates and period labels read badly when they wrap on a phone.
const keepOnOneLine = (c: { key: string; type: string }): boolean =>
    c.type === 'date' || c.type === 'datetime' || c.key === 'period';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Reports', href: index() }],
    },
});

const query = () => ({ ...props.applied });
const goTo = (page: number) =>
    router.get(
        show.url(props.report.key),
        { ...query(), page },
        { preserveScroll: true, preserveState: true },
    );
const hasTotals = () => Object.keys(props.totals).length > 0;
</script>

<template>
    <Head :title="report.title" />

    <div class="flex flex-col gap-4 p-4 md:p-6">
        <PageHeader :title="report.title" :description="report.description">
            <template #actions>
                <div class="flex flex-wrap gap-2">
                    <Button variant="outline" as-child>
                        <a
                            :href="print.url(report.key, { query: query() })"
                            target="_blank"
                            rel="noopener"
                            ><Printer /> Print</a
                        >
                    </Button>
                    <template v-if="can.export">
                        <Button variant="outline" as-child>
                            <a
                                :href="
                                    exportMethod.url(
                                        { key: report.key, format: 'xlsx' },
                                        { query: query() },
                                    )
                                "
                                ><FileSpreadsheet /> Excel</a
                            >
                        </Button>
                        <Button variant="outline" as-child>
                            <a
                                :href="
                                    exportMethod.url(
                                        { key: report.key, format: 'pdf' },
                                        { query: query() },
                                    )
                                "
                                ><FileText /> PDF</a
                            >
                        </Button>
                    </template>
                </div>
            </template>
        </PageHeader>

        <ReportFilterBar
            :url="show.url(report.key)"
            :use="report.filters"
            :applied="applied"
            :options="options"
        />

        <Alert
            v-for="(note, i) in notes"
            :key="i"
            class="border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
        >
            <TriangleAlert class="size-4" />
            <AlertDescription>{{ note }}</AlertDescription>
        </Alert>

        <div class="overflow-hidden rounded-xl border bg-card">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th
                                v-for="c in columns"
                                :key="c.key"
                                class="px-4 py-2.5 font-medium whitespace-nowrap"
                                :class="isNumeric(c) ? 'text-right' : ''"
                            >
                                {{ c.label }}
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-if="!rows.rows.length">
                            <td
                                :colspan="columns.length"
                                class="px-4 py-10 text-center text-muted-foreground"
                            >
                                Nothing matches these filters.
                            </td>
                        </tr>
                        <tr
                            v-for="(row, i) in rows.rows"
                            :key="i"
                            class="hover:bg-muted/30"
                        >
                            <td
                                v-for="c in columns"
                                :key="c.key"
                                class="px-4 py-2"
                                :class="
                                    isNumeric(c)
                                        ? 'text-right whitespace-nowrap tabular-nums'
                                        : keepOnOneLine(c)
                                          ? 'whitespace-nowrap'
                                          : ''
                                "
                            >
                                {{ formatCell(c, row[c.key]) }}
                            </td>
                        </tr>
                    </tbody>
                    <tfoot
                        v-if="hasTotals() && rows.rows.length"
                        class="border-t-2 bg-muted/30 font-semibold"
                    >
                        <tr>
                            <td
                                v-for="(c, i) in columns"
                                :key="c.key"
                                class="px-4 py-2.5"
                                :class="
                                    isNumeric(c)
                                        ? 'text-right whitespace-nowrap tabular-nums'
                                        : ''
                                "
                            >
                                <template v-if="c.key in totals">{{
                                    formatCell(c, totals[c.key])
                                }}</template>
                                <template v-else-if="i === 0"
                                    >Total{{
                                        rows.last_page > 1 ? ' (all pages)' : ''
                                    }}</template
                                >
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <div
                v-if="rows.last_page > 1"
                class="flex items-center justify-between border-t px-4 py-2 text-sm text-muted-foreground"
            >
                <span
                    >{{ rows.total.toLocaleString() }} rows · page
                    {{ rows.page }} of {{ rows.last_page }}</span
                >
                <div class="flex gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="rows.page <= 1"
                        @click="goTo(rows.page - 1)"
                        ><ChevronLeft /> Previous</Button
                    >
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="rows.page >= rows.last_page"
                        @click="goTo(rows.page + 1)"
                        >Next <ChevronRight
                    /></Button>
                </div>
            </div>
        </div>

        <div v-if="summary.length" class="rounded-xl border bg-card p-4">
            <dl class="grid gap-2 text-sm sm:grid-cols-2 lg:grid-cols-3">
                <div
                    v-for="s in summary"
                    :key="s.label"
                    class="flex justify-between gap-3 border-b pb-1"
                >
                    <dt class="text-muted-foreground">{{ s.label }}</dt>
                    <dd class="font-medium tabular-nums">
                        {{
                            s.type === 'money'
                                ? formatMoney(s.value as string)
                                : s.value
                        }}
                    </dd>
                </div>
            </dl>
        </div>
    </div>
</template>
