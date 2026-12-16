<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, Play, RotateCcw, Send } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import FormField from '@/components/app/FormField.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDateTime, formatMoney } from '@/lib/format';
import {
    cancel,
    index,
    post,
    recount,
    save,
    start,
    submit,
} from '@/routes/inventory/counts';

type Item = {
    id: number;
    sku: string;
    name: string;
    unit: string;
    counted: number | null;
    system: number | null;
    now: number | null;
    moved: boolean;
    difference: number | null;
    unit_cost: string | null;
};

const props = defineProps<{
    count: {
        id: number;
        count_number: string;
        status: 'draft' | 'counting' | 'review' | 'posted' | 'cancelled';
        branch: string;
        notes: string | null;
        review_note: string | null;
        started_by: string;
        submitted_by: string | null;
        submitted_at: string | null;
        posted_by: string | null;
        posted_at: string | null;
        created_at: string;
        items: Item[];
        summary: {
            lines: number;
            counted: number;
            gain: number;
            loss: number;
            value: string | null;
        };
    };
    can: {
        start: boolean;
        count: boolean;
        review: boolean;
        cancel: boolean;
        own: boolean;
        blind: boolean;
        cost: boolean;
    };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Physical counts', href: index() }] },
});

const labels = {
    draft: 'Draft',
    counting: 'Counting',
    review: 'Waiting for review',
    posted: 'Posted',
    cancelled: 'Cancelled',
};

const id = props.count.id;
const busy = ref(false);
const filter = ref('');
const onlyUncounted = ref(false);
const numbers = reactive<Record<number, number | string | null>>(
    Object.fromEntries(props.count.items.map((i) => [i.id, i.counted])),
);

const shown = computed(() => {
    const term = filter.value.trim().toLowerCase();

    return props.count.items.filter(
        (i) =>
            (term === '' ||
                i.name.toLowerCase().includes(term) ||
                i.sku.toLowerCase().includes(term)) &&
            (!onlyUncounted.value ||
                numbers[i.id] === null ||
                numbers[i.id] === ''),
    );
});
const doneCount = computed(
    () => Object.values(numbers).filter((v) => v !== null && v !== '').length,
);
const moved = computed(() => props.count.items.filter((i) => i.moved).length);

const recountForm = useForm({ note: '' });
const cancelForm = useForm({ note: '' });
const recounting = ref(false);
const cancelling = ref(false);

function act(url: string, data: Record<string, unknown> = {}): void {
    router.post(url, data as never, {
        preserveScroll: true,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
    });
}

const payload = () => ({ counts: { ...numbers } });
</script>

<template>
    <Head :title="count.count_number" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="count.count_number"
            :description="`${labels[count.status]} · ${count.branch} · started by ${count.started_by} on ${formatDateTime(count.created_at)}.`"
        />

        <Alert v-if="$page.props.errors.count" variant="destructive">
            <AlertDescription>{{ $page.props.errors.count }}</AlertDescription>
        </Alert>
        <Alert v-if="$page.props.errors.counts" variant="destructive">
            <AlertDescription>{{ $page.props.errors.counts }}</AlertDescription>
        </Alert>
        <Alert v-if="count.review_note && count.status === 'counting'">
            <AlertDescription
                >Sent back for a recount:
                {{ count.review_note }}</AlertDescription
            >
        </Alert>

        <Card v-if="count.notes">
            <CardContent class="p-4 text-sm">{{ count.notes }}</CardContent>
        </Card>

        <Card v-if="can.start">
            <CardContent class="flex flex-wrap items-center gap-4 p-4">
                <p class="max-w-xl flex-1 text-sm text-muted-foreground">
                    Starting fixes what the system expects at this moment. The
                    people counting will not see those numbers.
                </p>
                <Button :disabled="busy" @click="act(start.url(id))">
                    <Spinner v-if="busy" /><Play v-else /> Start counting
                </Button>
            </CardContent>
        </Card>

        <div
            v-if="['counting', 'review', 'posted'].includes(count.status)"
            class="grid grid-cols-2 gap-3 lg:grid-cols-4"
        >
            <Card>
                <CardContent class="p-4">
                    <p class="text-xs text-muted-foreground">Counted</p>
                    <p class="text-2xl font-semibold">
                        {{
                            count.status === 'counting'
                                ? doneCount
                                : count.summary.counted
                        }}
                        of {{ count.summary.lines }}
                    </p>
                </CardContent>
            </Card>
            <template v-if="!can.blind && count.status !== 'counting'">
                <Card>
                    <CardContent class="p-4">
                        <p class="text-xs text-muted-foreground">
                            Units to add
                        </p>
                        <p class="text-2xl font-semibold text-emerald-600">
                            +{{ count.summary.gain }}
                        </p>
                    </CardContent>
                </Card>
                <Card>
                    <CardContent class="p-4">
                        <p class="text-xs text-muted-foreground">
                            Units to remove
                        </p>
                        <p class="text-2xl font-semibold text-red-600">
                            −{{ count.summary.loss }}
                        </p>
                    </CardContent>
                </Card>
                <Card v-if="can.cost">
                    <CardContent class="p-4">
                        <p class="text-xs text-muted-foreground">
                            Value change
                        </p>
                        <p class="text-2xl font-semibold">
                            {{ formatMoney(count.summary.value) }}
                        </p>
                    </CardContent>
                </Card>
            </template>
        </div>

        <Alert v-if="can.review && moved > 0">
            <AlertDescription>
                Stock moved on {{ moved }} product(s) since counting began.
                Posting sets each to the number counted, so a sale or delivery
                after that item was counted would be undone. Check the marked
                lines, or send the count back for a recount.
            </AlertDescription>
        </Alert>

        <div
            v-if="count.status !== 'draft'"
            class="flex flex-col gap-2 sm:flex-row sm:items-center"
        >
            <Input
                v-model="filter"
                placeholder="Find a product by name or SKU"
                class="sm:max-w-sm"
            />
            <label
                v-if="count.status === 'counting'"
                class="flex items-center gap-2 text-sm"
            >
                <input v-model="onlyUncounted" type="checkbox" />
                Show only products not counted yet
            </label>
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-2 font-medium">Product</th>
                        <th
                            v-if="!can.blind && count.status !== 'draft'"
                            class="px-4 py-2 text-right font-medium"
                        >
                            Expected
                        </th>
                        <th
                            v-if="count.status !== 'draft'"
                            class="px-4 py-2 text-right font-medium"
                        >
                            Counted
                        </th>
                        <th
                            v-if="
                                !can.blind &&
                                ['review', 'posted'].includes(count.status)
                            "
                            class="px-4 py-2 text-right font-medium"
                        >
                            {{
                                count.status === 'posted'
                                    ? 'Changed by'
                                    : 'Will change by'
                            }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="item in count.status === 'draft'
                            ? count.items
                            : shown"
                        :key="item.id"
                    >
                        <td class="px-4 py-2">
                            <p class="font-medium">{{ item.name }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ item.sku }}
                            </p>
                            <p
                                v-if="item.moved"
                                class="text-xs font-medium text-amber-600"
                            >
                                Stock moved since counting began (now
                                {{ item.now ?? '—' }})
                            </p>
                        </td>
                        <td
                            v-if="!can.blind && count.status !== 'draft'"
                            class="px-4 py-2 text-right"
                        >
                            {{ item.system }}
                        </td>
                        <td
                            v-if="count.status !== 'draft'"
                            class="w-36 px-4 py-2 text-right"
                        >
                            <Input
                                v-if="can.count"
                                v-model="numbers[item.id]"
                                type="number"
                                min="0"
                                class="text-right"
                                :aria-label="`Counted quantity of ${item.name}`"
                            />
                            <span v-else>{{ item.counted ?? '—' }}</span>
                        </td>
                        <td
                            v-if="
                                !can.blind &&
                                ['review', 'posted'].includes(count.status)
                            "
                            class="px-4 py-2 text-right font-medium"
                            :class="
                                (item.difference ?? 0) > 0
                                    ? 'text-emerald-600'
                                    : (item.difference ?? 0) < 0
                                      ? 'text-red-600'
                                      : ''
                            "
                        >
                            <template v-if="item.difference === null"
                                >—</template
                            >
                            <template v-else
                                >{{ item.difference > 0 ? '+' : ''
                                }}{{ item.difference }}</template
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="can.count" class="flex flex-wrap gap-2">
            <Button
                variant="outline"
                :disabled="busy"
                @click="act(save.url(id), payload())"
                >Save progress</Button
            >
            <Button
                :disabled="busy || doneCount === 0"
                @click="act(submit.url(id), payload())"
            >
                <Spinner v-if="busy" /><Send v-else /> Finish and send for
                review
            </Button>
        </div>

        <Card v-if="can.review">
            <CardHeader
                ><CardTitle class="text-base">Review</CardTitle></CardHeader
            >
            <CardContent class="space-y-4">
                <p v-if="can.own" class="text-sm text-muted-foreground">
                    You ran this count, so another manager has to post it.
                </p>
                <p class="text-sm text-muted-foreground">
                    Posting sets each counted product to the counted quantity.
                    Products nobody counted are left alone.
                </p>
                <div v-if="!recounting" class="flex gap-2">
                    <Button
                        :disabled="busy || can.own"
                        @click="act(post.url(id))"
                    >
                        <Spinner v-if="busy" /><Check v-else /> Post the count
                    </Button>
                    <Button variant="outline" @click="recounting = true">
                        <RotateCcw /> Send back for a recount
                    </Button>
                </div>
                <form
                    v-else
                    class="grid max-w-xl gap-3"
                    @submit.prevent="
                        recountForm.post(recount.url(id), {
                            preserveScroll: true,
                        })
                    "
                >
                    <FormField
                        label="What should be counted again?"
                        for="recount_note"
                        :error="recountForm.errors.note"
                        required
                    >
                        <Input
                            id="recount_note"
                            v-model="recountForm.note"
                            maxlength="500"
                        />
                    </FormField>
                    <div class="flex gap-2">
                        <Button
                            type="submit"
                            :disabled="
                                recountForm.processing || !recountForm.note
                            "
                            >Send back</Button
                        >
                        <Button
                            type="button"
                            variant="outline"
                            @click="recounting = false"
                            >Cancel</Button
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
                >Cancel this count</Button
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
                        >Cancel count</Button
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

        <p
            v-if="count.status === 'posted'"
            class="text-sm text-muted-foreground"
        >
            Posted by {{ count.posted_by }} on
            {{ formatDateTime(count.posted_at) }}.
        </p>
    </div>
</template>
