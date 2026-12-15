<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Check, Copy } from '@lucide/vue';
import { onBeforeUnmount, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { TemporaryPassword } from '@/types';

/** Shows a temporary password flashed once by the server. */
const open = ref(false);
const data = ref<TemporaryPassword | null>(null);
const copied = ref(false);

const stop = router.on('flash', (event) => {
    const value = event.detail.flash.temporaryPassword;

    if (value) {
        data.value = value;
        copied.value = false;
        open.value = true;
    }
});
onBeforeUnmount(stop);

async function copy(): Promise<void> {
    if (data.value) {
        await navigator.clipboard.writeText(data.value.password);
        copied.value = true;
    }
}

function close(): void {
    open.value = false;
    data.value = null;
}
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => (value ? null : close())"
    >
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Temporary password</DialogTitle>
                <DialogDescription>
                    Give this password to the employee. It is shown only once.
                    They must choose a new password when they first sign in.
                </DialogDescription>
            </DialogHeader>
            <div
                v-if="data"
                class="space-y-2 rounded-lg border bg-muted/40 p-4"
            >
                <p class="text-sm text-muted-foreground">
                    Username:
                    <span class="font-medium text-foreground">{{
                        data.username
                    }}</span>
                </p>
                <div class="flex items-center justify-between gap-2">
                    <code class="text-lg font-semibold tracking-wide">{{
                        data.password
                    }}</code>
                    <Button size="sm" variant="outline" @click="copy">
                        <Check v-if="copied" />
                        <Copy v-else />
                        {{ copied ? 'Copied' : 'Copy' }}
                    </Button>
                </div>
            </div>
            <DialogFooter>
                <Button @click="close">Done</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
