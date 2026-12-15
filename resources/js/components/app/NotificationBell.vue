<script setup lang="ts">
import { Link, router, usePage, usePoll } from '@inertiajs/vue3';
import { Bell } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { formatDateTime } from '@/lib/format';
import { index, read, readAll } from '@/routes/notifications';

const page = usePage();
const summary = computed(() => page.props.notifications);
const unread = computed(() => summary.value?.unread_count ?? 0);
const badge = computed(() =>
    unread.value > 99 ? '99+' : String(unread.value),
);

// Reload only the notification data once a minute. Polling pauses while the tab is hidden.
usePoll(60000, { only: ['notifications'] });

function open(id: string): void {
    router.patch(read.url(id));
}

function markAll(): void {
    router.patch(
        readAll.url(),
        {},
        { only: ['notifications'], preserveScroll: true },
    );
}
</script>

<template>
    <DropdownMenu v-if="summary">
        <DropdownMenuTrigger as-child>
            <Button
                variant="ghost"
                size="icon"
                class="relative"
                :aria-label="
                    unread ? `Notifications, ${unread} unread` : 'Notifications'
                "
            >
                <Bell />
                <span
                    v-if="unread"
                    class="absolute -top-0.5 -right-0.5 flex min-w-4 items-center justify-center rounded-full bg-destructive px-1 text-[10px] leading-4 font-medium text-white"
                    data-testid="notification-badge"
                    >{{ badge }}</span
                >
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-80">
            <div class="flex items-center justify-between px-2 py-1.5">
                <DropdownMenuLabel class="p-0">Notifications</DropdownMenuLabel>
                <Button
                    v-if="unread"
                    variant="ghost"
                    size="sm"
                    class="h-7 px-2 text-xs"
                    @click="markAll"
                    >Mark all read</Button
                >
            </div>
            <DropdownMenuSeparator />

            <p
                v-if="summary.recent.length === 0"
                class="px-3 py-6 text-center text-sm text-muted-foreground"
            >
                You have no notifications.
            </p>

            <ul v-else class="max-h-96 divide-y overflow-y-auto">
                <li v-for="item in summary.recent" :key="item.id">
                    <button
                        type="button"
                        class="flex w-full flex-col gap-0.5 px-3 py-2 text-left text-sm hover:bg-muted"
                        :class="item.read ? 'text-muted-foreground' : ''"
                        @click="open(item.id)"
                    >
                        <span class="flex items-center gap-2">
                            <span
                                v-if="!item.read"
                                class="size-2 shrink-0 rounded-full bg-primary"
                                aria-label="Unread"
                            />
                            <span :class="item.read ? '' : 'font-medium'">{{
                                item.title
                            }}</span>
                        </span>
                        <span class="text-xs">{{ item.body }}</span>
                        <span class="text-xs text-muted-foreground">{{
                            formatDateTime(item.at)
                        }}</span>
                    </button>
                </li>
            </ul>

            <DropdownMenuSeparator />
            <div class="p-1">
                <Button
                    variant="ghost"
                    size="sm"
                    class="w-full justify-center"
                    as-child
                >
                    <Link :href="index()">View all notifications</Link>
                </Button>
            </div>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
