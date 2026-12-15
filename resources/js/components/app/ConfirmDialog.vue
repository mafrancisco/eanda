<script setup lang="ts">
import { ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

const open = defineModel<boolean>('open', { required: true });

const props = withDefaults(
    defineProps<{
        title: string;
        description?: string;
        confirmLabel?: string;
        destructive?: boolean;
        /** Ask for a reason that is stored in the audit trail. */
        requireReason?: boolean;
        processing?: boolean;
        error?: string;
    }>(),
    {
        description: undefined,
        confirmLabel: 'Confirm',
        destructive: false,
        requireReason: false,
        processing: false,
        error: undefined,
    },
);

const emit = defineEmits<{ confirm: [reason: string | null] }>();
const reason = ref('');

watch(open, (value) => {
    if (value) {
        reason.value = '';
    }
});

function confirm(): void {
    if (props.requireReason && reason.value.trim() === '') {
        return;
    }

    emit('confirm', props.requireReason ? reason.value.trim() : null);
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription v-if="description">{{
                    description
                }}</DialogDescription>
            </DialogHeader>

            <div v-if="requireReason" class="grid gap-2">
                <Label for="confirm-reason">Reason</Label>
                <textarea
                    id="confirm-reason"
                    v-model="reason"
                    rows="3"
                    maxlength="500"
                    class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    placeholder="Recorded in the audit trail"
                />
            </div>
            <InputError :message="error" />

            <DialogFooter class="gap-2">
                <Button
                    variant="outline"
                    :disabled="processing"
                    @click="open = false"
                    >Cancel</Button
                >
                <Button
                    :variant="destructive ? 'destructive' : 'default'"
                    :disabled="
                        processing || (requireReason && reason.trim() === '')
                    "
                    @click="confirm"
                >
                    <Spinner v-if="processing" />
                    {{ confirmLabel }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
