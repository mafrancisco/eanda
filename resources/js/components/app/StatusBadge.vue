<script setup lang="ts">
defineProps<{
    active: boolean;
    activeLabel?: string;
    inactiveLabel?: string;
}>();
</script>

<template>
    <span
        class="inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium"
        :class="
            active
                ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'
                : 'bg-zinc-100 text-zinc-600 dark:bg-zinc-500/15 dark:text-zinc-400'
        "
    >
        <span
            class="size-1.5 rounded-full"
            :class="active ? 'bg-emerald-500' : 'bg-zinc-400'"
        />
        {{ active ? (activeLabel ?? 'Active') : (inactiveLabel ?? 'Inactive') }}
    </span>
</template>
