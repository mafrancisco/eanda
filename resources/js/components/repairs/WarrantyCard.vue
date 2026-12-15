<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDate } from '@/lib/format';
import { show } from '@/routes/repairs';
import { claim, extend, invalidate } from '@/routes/warranties';

export type WarrantyResult = {
    id: number;
    state: 'covered' | 'expired' | 'voided';
    days_remaining: number | null;
    start_date: string;
    end_date: string;
    coverage: string;
    conditions: string | null;
    voided_reason: string | null;
    job: { id: number; tracking_number: string; branch: string };
    customer: { full_name: string; phone: string };
    device: string;
    open_claim: boolean;
    can_claim: boolean;
};

const props = defineProps<{
    warranty: WarrantyResult;
    branches: { value: number; label: string }[];
    currentBranchId: number | null;
    canManage: boolean;
}>();

const mode = ref<'claim' | 'extend' | 'void' | null>(null);

const claimForm = useForm({
    branch_id: props.currentBranchId ?? props.branches[0]?.value ?? null,
    reported_problem: '',
    priority: 'normal',
});
const claimError = computed(
    () => (claimForm.errors as Record<string, string>).warranty,
);
const extendForm = useForm({ days: 30, reason: '' });
const voidForm = useForm({ reason: '' });

const badge: Record<string, string> = {
    covered:
        'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    expired: 'bg-zinc-100 text-zinc-700 dark:bg-zinc-500/15 dark:text-zinc-300',
    voided: 'bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300',
};

function submitClaim(): void {
    claimForm.post(claim.url(props.warranty.id), { preserveScroll: true });
}

function submitExtend(): void {
    extendForm.post(extend.url(props.warranty.id), {
        preserveScroll: true,
        onSuccess: () => {
            extendForm.reset();
            mode.value = null;
        },
    });
}

function submitVoid(): void {
    voidForm.post(invalidate.url(props.warranty.id), {
        preserveScroll: true,
        onSuccess: () => {
            voidForm.reset();
            mode.value = null;
        },
    });
}
</script>

<template>
    <Card>
        <CardContent class="flex flex-col gap-3 pt-6 text-sm">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="rounded-full px-2.5 py-0.5 text-xs font-medium"
                    :class="badge[warranty.state]"
                >
                    <template v-if="warranty.state === 'covered'"
                        >Covered ·
                        {{
                            warranty.days_remaining === 0
                                ? 'ends today'
                                : `${warranty.days_remaining} days left`
                        }}</template
                    >
                    <template v-else-if="warranty.state === 'expired'"
                        >Expired</template
                    >
                    <template v-else>Voided</template>
                </span>
                <span class="font-medium">{{
                    warranty.customer.full_name
                }}</span>
                <span class="text-muted-foreground"
                    >{{ warranty.customer.phone }} · {{ warranty.device }}</span
                >
            </div>

            <p class="text-muted-foreground">
                From job
                <Link
                    :href="show(warranty.job.id)"
                    class="font-medium text-foreground hover:underline"
                    >{{ warranty.job.tracking_number }}</Link
                >
                ({{ warranty.job.branch }}) ·
                {{ formatDate(warranty.start_date) }} to
                {{ formatDate(warranty.end_date) }}
            </p>
            <p>{{ warranty.coverage }}</p>
            <p v-if="warranty.conditions" class="text-muted-foreground">
                {{ warranty.conditions }}
            </p>
            <p v-if="warranty.voided_reason" class="text-destructive">
                Voided: {{ warranty.voided_reason }}
            </p>
            <p
                v-if="warranty.open_claim"
                class="text-amber-700 dark:text-amber-300"
            >
                A claim for this warranty is already open.
            </p>

            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="warranty.can_claim"
                    size="sm"
                    @click="mode = mode === 'claim' ? null : 'claim'"
                    >Open warranty claim</Button
                >
                <template v-if="canManage && warranty.state !== 'voided'">
                    <Button
                        size="sm"
                        variant="outline"
                        @click="mode = mode === 'extend' ? null : 'extend'"
                        >Extend</Button
                    >
                    <Button
                        size="sm"
                        variant="outline"
                        @click="mode = mode === 'void' ? null : 'void'"
                        >Void</Button
                    >
                </template>
            </div>

            <form
                v-if="mode === 'claim'"
                class="grid max-w-xl gap-3 rounded-md border p-3"
                @submit.prevent="submitClaim"
            >
                <FormField
                    v-if="branches.length > 1"
                    label="Receiving branch"
                    :for="`claim-branch-${warranty.id}`"
                    :error="claimForm.errors.branch_id"
                    required
                >
                    <NativeSelect
                        :id="`claim-branch-${warranty.id}`"
                        v-model="claimForm.branch_id"
                        :options="branches"
                    />
                </FormField>
                <FormField
                    label="What is wrong now?"
                    :for="`claim-problem-${warranty.id}`"
                    :error="claimForm.errors.reported_problem"
                    required
                >
                    <textarea
                        :id="`claim-problem-${warranty.id}`"
                        v-model="claimForm.reported_problem"
                        rows="3"
                        maxlength="2000"
                        class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    />
                </FormField>
                <p v-if="claimError" class="text-sm text-destructive">
                    {{ claimError }}
                </p>
                <div>
                    <Button
                        type="submit"
                        size="sm"
                        :disabled="claimForm.processing"
                    >
                        <Spinner v-if="claimForm.processing" /> Create claim job
                    </Button>
                </div>
            </form>

            <form
                v-if="mode === 'extend'"
                class="grid max-w-xl gap-3 rounded-md border p-3"
                @submit.prevent="submitExtend"
            >
                <FormField
                    label="Extend by (days)"
                    :for="`extend-days-${warranty.id}`"
                    :error="extendForm.errors.days"
                    required
                >
                    <Input
                        :id="`extend-days-${warranty.id}`"
                        v-model="extendForm.days"
                        type="number"
                        min="1"
                        class="w-32"
                    />
                </FormField>
                <FormField
                    label="Reason"
                    :for="`extend-reason-${warranty.id}`"
                    :error="extendForm.errors.reason"
                    required
                >
                    <Input
                        :id="`extend-reason-${warranty.id}`"
                        v-model="extendForm.reason"
                    />
                </FormField>
                <div>
                    <Button
                        type="submit"
                        size="sm"
                        :disabled="extendForm.processing"
                        >Extend warranty</Button
                    >
                </div>
            </form>

            <form
                v-if="mode === 'void'"
                class="grid max-w-xl gap-3 rounded-md border p-3"
                @submit.prevent="submitVoid"
            >
                <FormField
                    label="Reason for voiding"
                    :for="`void-reason-${warranty.id}`"
                    :error="voidForm.errors.reason"
                    required
                >
                    <Input
                        :id="`void-reason-${warranty.id}`"
                        v-model="voidForm.reason"
                    />
                </FormField>
                <div>
                    <Button
                        type="submit"
                        size="sm"
                        variant="destructive"
                        :disabled="voidForm.processing"
                        >Void warranty</Button
                    >
                </div>
            </form>
        </CardContent>
    </Card>
</template>
