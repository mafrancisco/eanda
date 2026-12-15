<script setup lang="ts">
import { Eye, EyeOff, KeyRound } from '@lucide/vue';
import { onBeforeUnmount, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { reveal } from '@/routes/repairs/passcode';

const props = defineProps<{ jobId: number; canReveal: boolean }>();

const HIDE_AFTER_MS = 15000;

const passcode = ref<string | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);
let timer: ReturnType<typeof setTimeout> | undefined;

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function hide(): void {
    passcode.value = null;
    clearTimeout(timer);
}

async function show(): Promise<void> {
    loading.value = true;
    error.value = null;

    try {
        const response = await fetch(reveal.url(props.jobId), {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            credentials: 'same-origin',
        });

        if (response.status === 429) {
            error.value = 'Too many reveals. Wait a minute and try again.';
        } else if (!response.ok) {
            error.value = 'The passcode is no longer available.';
        } else {
            passcode.value = (await response.json()).passcode;
            clearTimeout(timer);
            timer = setTimeout(hide, HIDE_AFTER_MS);
        }
    } catch {
        error.value = 'Could not reach the server.';
    } finally {
        loading.value = false;
    }
}

onBeforeUnmount(hide);
</script>

<template>
    <div class="flex flex-col gap-1">
        <p class="flex items-center gap-1.5 text-muted-foreground">
            <KeyRound class="size-4" /> Passcode stored
            <span v-if="!canReveal">(hidden)</span>
        </p>

        <template v-if="canReveal">
            <div v-if="passcode !== null" class="flex items-center gap-2">
                <code
                    class="rounded bg-muted px-2 py-1 font-mono text-sm"
                    data-testid="passcode"
                    >{{ passcode }}</code
                >
                <Button variant="ghost" size="sm" @click="hide"
                    ><EyeOff /> Hide</Button
                >
            </div>
            <div v-else>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="loading"
                    @click="show"
                    ><Eye /> Reveal passcode</Button
                >
                <p class="mt-1 text-xs text-muted-foreground">
                    Each reveal is recorded in the audit trail.
                </p>
            </div>
            <p v-if="error" class="text-xs text-destructive" role="alert">
                {{ error }}
            </p>
        </template>
    </div>
</template>
