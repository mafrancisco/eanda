<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import FormField from '@/components/app/FormField.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDateTime, formatMoney } from '@/lib/format';
import { store } from '@/routes/repairs/diagnoses';

type Diagnosis = {
    id: number;
    diagnosis: string;
    procedure_notes: string | null;
    recommended_action: string | null;
    estimated_cost: string | null;
    approved_at: string | null;
    approval_note: string | null;
    at: string;
    by: string | null;
};

const props = defineProps<{
    jobId: number;
    diagnoses: Diagnosis[];
    estimate: string;
    canDiagnose: boolean;
}>();

const form = useForm({
    diagnosis: '',
    procedure_notes: '',
    recommended_action: '',
    estimated_cost: '',
});

function submit(): void {
    form.post(store.url(props.jobId), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';
</script>

<template>
    <Card>
        <CardHeader
            ><CardTitle class="text-base">Diagnosis</CardTitle></CardHeader
        >
        <CardContent class="flex flex-col gap-6">
            <p
                v-if="diagnoses.length === 0 && !canDiagnose"
                class="text-sm text-muted-foreground"
            >
                No diagnosis recorded yet.
            </p>

            <ol v-if="diagnoses.length" class="space-y-4">
                <li
                    v-for="d in diagnoses"
                    :key="d.id"
                    class="rounded-md border p-3 text-sm"
                >
                    <p class="text-xs text-muted-foreground">
                        {{ d.by ?? 'Staff' }} · {{ formatDateTime(d.at) }}
                    </p>
                    <p class="mt-1 whitespace-pre-line">{{ d.diagnosis }}</p>
                    <dl class="mt-2 grid gap-2 sm:grid-cols-2">
                        <div v-if="d.procedure_notes">
                            <dt class="text-muted-foreground">Procedure</dt>
                            <dd class="whitespace-pre-line">
                                {{ d.procedure_notes }}
                            </dd>
                        </div>
                        <div v-if="d.recommended_action">
                            <dt class="text-muted-foreground">
                                Recommended action
                            </dt>
                            <dd class="whitespace-pre-line">
                                {{ d.recommended_action }}
                            </dd>
                        </div>
                        <div v-if="d.estimated_cost !== null">
                            <dt class="text-muted-foreground">Estimate</dt>
                            <dd>{{ formatMoney(d.estimated_cost) }}</dd>
                        </div>
                        <div v-if="d.approved_at">
                            <dt class="text-muted-foreground">
                                Customer approved
                            </dt>
                            <dd>
                                {{ formatDateTime(d.approved_at) }}
                                <span v-if="d.approval_note"
                                    >· {{ d.approval_note }}</span
                                >
                            </dd>
                        </div>
                    </dl>
                </li>
            </ol>

            <form
                v-if="canDiagnose"
                class="grid max-w-2xl gap-4"
                @submit.prevent="submit"
            >
                <FormField
                    label="Diagnosis"
                    for="diagnosis"
                    :error="form.errors.diagnosis"
                    required
                >
                    <textarea
                        id="diagnosis"
                        v-model="form.diagnosis"
                        rows="3"
                        maxlength="2000"
                        :class="textarea"
                    />
                </FormField>
                <FormField
                    label="Procedure notes"
                    for="procedure_notes"
                    :error="form.errors.procedure_notes"
                >
                    <textarea
                        id="procedure_notes"
                        v-model="form.procedure_notes"
                        rows="2"
                        maxlength="2000"
                        :class="textarea"
                    />
                </FormField>
                <FormField
                    label="Recommended action"
                    for="recommended_action"
                    :error="form.errors.recommended_action"
                >
                    <textarea
                        id="recommended_action"
                        v-model="form.recommended_action"
                        rows="2"
                        maxlength="2000"
                        :class="textarea"
                    />
                </FormField>
                <FormField
                    label="New estimate"
                    for="estimated_cost"
                    :error="form.errors.estimated_cost"
                    :hint="`Current estimate: ${formatMoney(estimate)}. Leave empty to keep it. A changed estimate after approval needs the customer's approval again.`"
                >
                    <Input
                        id="estimated_cost"
                        v-model="form.estimated_cost"
                        inputmode="decimal"
                    />
                </FormField>
                <div>
                    <Button type="submit" :disabled="form.processing">
                        <Spinner v-if="form.processing" />
                        Add diagnosis
                    </Button>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
