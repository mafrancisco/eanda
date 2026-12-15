<script setup lang="ts">
import { Inbox } from '@lucide/vue';
import type { Component } from 'vue';

withDefaults(
    defineProps<{ title?: string; description?: string; icon?: Component }>(),
    { title: 'Nothing here yet', description: undefined, icon: () => Inbox },
);
</script>

<template>
    <div
        class="flex flex-col items-center justify-center gap-2 px-4 py-12 text-center"
    >
        <component :is="icon" class="size-10 text-muted-foreground/60" />
        <p class="font-medium">{{ title }}</p>
        <p v-if="description" class="max-w-sm text-sm text-muted-foreground">
            {{ description }}
        </p>
        <slot />
    </div>
</template>
