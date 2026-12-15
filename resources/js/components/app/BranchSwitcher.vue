<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Building2, Check, ChevronsUpDown } from '@lucide/vue';
import { computed } from 'vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { switchMethod } from '@/routes/branch';

const page = usePage();
const context = computed(() => page.props.branchContext);
const current = computed(
    () =>
        context.value?.available.find(
            (b) => b.id === context.value?.current_id,
        ) ?? null,
);
const label = computed(() => current.value?.name ?? 'All branches');
const canSwitch = computed(
    () =>
        (context.value?.available.length ?? 0) > 1 ||
        context.value?.can_view_all,
);

function select(branchId: number | null): void {
    router.post(
        switchMethod.url(),
        { branch_id: branchId },
        { preserveScroll: true },
    );
}
</script>

<template>
    <SidebarMenu v-if="context">
        <SidebarMenuItem>
            <DropdownMenu v-if="canSwitch">
                <DropdownMenuTrigger as-child>
                    <SidebarMenuButton
                        class="border bg-sidebar"
                        :tooltip="label"
                        data-test="branch-switcher"
                    >
                        <Building2 />
                        <span class="truncate">{{ label }}</span>
                        <ChevronsUpDown class="ml-auto" />
                    </SidebarMenuButton>
                </DropdownMenuTrigger>
                <DropdownMenuContent class="w-64" align="start">
                    <DropdownMenuLabel>Working branch</DropdownMenuLabel>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        v-if="context.can_view_all"
                        @select="select(null)"
                    >
                        <span class="flex-1">All branches</span>
                        <Check v-if="context.current_id === null" />
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        v-for="branch in context.available"
                        :key="branch.id"
                        @select="select(branch.id)"
                    >
                        <span class="flex-1 truncate"
                            >{{ branch.name }}
                            <span class="text-xs text-muted-foreground">{{
                                branch.code
                            }}</span></span
                        >
                        <Check v-if="context.current_id === branch.id" />
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
            <SidebarMenuButton v-else class="border" :tooltip="label">
                <Building2 />
                <span class="truncate">{{ label }}</span>
            </SidebarMenuButton>
        </SidebarMenuItem>
    </SidebarMenu>
</template>
