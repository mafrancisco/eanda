<script setup lang="ts">
defineProps<{ status: { label: string; color: string } }>();

// Full class names so Tailwind can see them.
const colors: Record<string, string> = {
    slate: 'bg-slate-100 text-slate-700 dark:bg-slate-500/15 dark:text-slate-300',
    blue: 'bg-blue-100 text-blue-800 dark:bg-blue-500/15 dark:text-blue-300',
    amber: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    indigo: 'bg-indigo-100 text-indigo-800 dark:bg-indigo-500/15 dark:text-indigo-300',
    orange: 'bg-orange-100 text-orange-800 dark:bg-orange-500/15 dark:text-orange-300',
    violet: 'bg-violet-100 text-violet-800 dark:bg-violet-500/15 dark:text-violet-300',
    emerald:
        'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    green: 'bg-green-100 text-green-800 dark:bg-green-500/15 dark:text-green-300',
    red: 'bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300',
};
</script>

<template>
    <span
        class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap"
        :class="colors[status.color] ?? colors.slate"
    >
        {{ status.label }}
    </span>
</template>
