<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
import { cn } from '@/lib/utils';

const model = defineModel<string | number | null | undefined>();

defineProps<{
    options: { value: string | number | null; label: string }[];
    placeholder?: string;
    class?: HTMLAttributes['class'];
    disabled?: boolean;
    id?: string;
}>();
</script>

<template>
    <select
        :id="id"
        v-model="model"
        :disabled="disabled"
        :class="
            cn(
                'h-9 w-full min-w-0 rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30 [&>option]:bg-background',
                $props.class,
            )
        "
    >
        <option v-if="placeholder !== undefined" :value="null">
            {{ placeholder }}
        </option>
        <option
            v-for="opt in options"
            :key="String(opt.value)"
            :value="opt.value"
        >
            {{ opt.label }}
        </option>
    </select>
</template>
