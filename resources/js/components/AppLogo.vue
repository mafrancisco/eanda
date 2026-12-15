<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';

const page = usePage();
const organization = computed(() => page.props.organization);
const name = computed(() => organization.value?.name ?? page.props.name);
</script>

<template>
    <div
        class="flex aspect-square size-8 items-center justify-center overflow-hidden rounded-md"
        :class="
            organization?.logo_url
                ? 'bg-white'
                : 'bg-sidebar-primary text-sidebar-primary-foreground'
        "
    >
        <img
            v-if="organization?.logo_url"
            :src="organization.logo_url"
            :alt="name"
            class="size-full object-contain"
        />
        <AppLogoIcon
            v-else
            class="size-5 fill-current text-white dark:text-black"
        />
    </div>
    <div class="ml-1 grid flex-1 text-left text-sm">
        <span class="mb-0.5 truncate leading-tight font-semibold">{{
            name
        }}</span>
    </div>
</template>
