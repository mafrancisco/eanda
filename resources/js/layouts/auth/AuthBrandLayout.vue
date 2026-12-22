<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    Banknote,
    Boxes,
    ShieldCheck,
    ShoppingCart,
    Wrench,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { home } from '@/routes';

defineProps<{
    title?: string;
    description?: string;
}>();

const branding = computed(() => usePage().props.branding);
const year = new Date().getFullYear();
// A logo that cannot load must never leave a broken image on the sign-in page.
const logoFailed = ref(false);
const showLogo = computed(() => !!branding.value.logo_url && !logoFailed.value);

const features = [
    {
        icon: Wrench,
        title: 'Repairs',
        text: 'Every device tracked from the counter to pickup.',
    },
    {
        icon: ShoppingCart,
        title: 'Point of sale',
        text: 'Fast checkout with barcode, split payments and receipts.',
    },
    {
        icon: Boxes,
        title: 'Inventory',
        text: 'Live stock in every branch, with transfers and counts.',
    },
    {
        icon: Banknote,
        title: 'Cash control',
        text: 'Drawers, expenses and refunds that always add up.',
    },
];
</script>

<template>
    <div
        class="min-h-svh bg-background lg:grid lg:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)]"
    >
        <!-- Brand panel -->
        <aside
            class="relative hidden overflow-hidden bg-[#090b0f] text-white lg:flex lg:flex-col lg:justify-between lg:p-12 xl:p-16"
        >
            <div
                aria-hidden="true"
                class="pointer-events-none absolute inset-0"
            >
                <div
                    class="absolute inset-0"
                    style="
                        background:
                            radial-gradient(
                                60rem 38rem at 8% -8%,
                                oklch(0.8 0.12 85 / 0.2),
                                transparent 60%
                            ),
                            radial-gradient(
                                48rem 34rem at 100% 100%,
                                oklch(0.55 0.16 265 / 0.22),
                                transparent 60%
                            );
                    "
                />
                <div
                    class="absolute inset-0 opacity-70"
                    style="
                        background-image:
                            linear-gradient(
                                to right,
                                rgb(255 255 255 / 0.045) 1px,
                                transparent 1px
                            ),
                            linear-gradient(
                                to bottom,
                                rgb(255 255 255 / 0.045) 1px,
                                transparent 1px
                            );
                        background-size: 56px 56px;
                        mask-image: radial-gradient(
                            ellipse at 30% 20%,
                            black 20%,
                            transparent 75%
                        );
                    "
                />
            </div>

            <Link :href="home()" class="relative z-10 flex items-center gap-4">
                <span
                    class="grid size-14 place-items-center rounded-2xl bg-white p-2 shadow-xl ring-1 shadow-black/40 ring-white/30"
                >
                    <img
                        v-if="showLogo"
                        :src="branding.logo_url ?? undefined"
                        :alt="branding.name"
                        class="max-h-full max-w-full object-contain"
                        @error="logoFailed = true"
                    />
                    <AppLogoIcon
                        v-else
                        class="size-8 fill-current text-zinc-900"
                    />
                </span>
                <span class="text-xl font-semibold tracking-tight">{{
                    branding.name
                }}</span>
            </Link>

            <div class="relative z-10 max-w-xl">
                <p
                    class="mb-5 inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/5 px-3 py-1 text-xs font-medium tracking-wide text-amber-200/90 uppercase backdrop-blur"
                >
                    <span class="size-1.5 rounded-full bg-amber-300" /> Staff
                    workspace
                </p>
                <h2
                    class="text-4xl leading-[1.08] font-semibold tracking-tight xl:text-5xl"
                >
                    Every repair, sale and peso,
                    <span
                        class="bg-gradient-to-r from-amber-200 via-amber-300 to-amber-100 bg-clip-text text-transparent"
                        >accounted for.</span
                    >
                </h2>
                <p
                    class="mt-5 max-w-md text-base leading-relaxed text-zinc-300"
                >
                    One calm workspace for the whole shop, from the moment a
                    device is handed over to the moment the cash is counted.
                </p>

                <ul class="mt-10 grid gap-3 sm:grid-cols-2">
                    <li
                        v-for="feature in features"
                        :key="feature.title"
                        class="rounded-2xl border border-white/10 bg-white/[0.04] p-4 backdrop-blur-sm transition-colors hover:bg-white/[0.07]"
                    >
                        <span
                            class="mb-3 grid size-9 place-items-center rounded-xl bg-amber-300/10 text-amber-200 ring-1 ring-amber-200/20"
                        >
                            <component :is="feature.icon" class="size-4.5" />
                        </span>
                        <p class="text-sm font-semibold">{{ feature.title }}</p>
                        <p class="mt-1 text-[13px] leading-snug text-zinc-400">
                            {{ feature.text }}
                        </p>
                    </li>
                </ul>
            </div>

            <p
                class="relative z-10 flex items-center gap-2 text-xs text-zinc-400"
            >
                <ShieldCheck class="size-4 text-amber-200/80" />
                Authorized staff only. Every sign-in and action is recorded.
            </p>
        </aside>

        <!-- Sign-in panel -->
        <main
            class="flex min-h-svh flex-col px-6 py-8 sm:px-10 lg:min-h-0 lg:px-14"
        >
            <Link :href="home()" class="flex items-center gap-3 lg:hidden">
                <span
                    class="grid size-11 place-items-center rounded-xl bg-white p-1.5 shadow-md ring-1 ring-black/10"
                >
                    <img
                        v-if="showLogo"
                        :src="branding.logo_url ?? undefined"
                        :alt="branding.name"
                        class="max-h-full max-w-full object-contain"
                        @error="logoFailed = true"
                    />
                    <AppLogoIcon
                        v-else
                        class="size-6 fill-current text-zinc-900"
                    />
                </span>
                <span class="text-lg font-semibold tracking-tight">{{
                    branding.name
                }}</span>
            </Link>

            <div
                class="mx-auto my-auto w-full max-w-[26rem] animate-in py-10 duration-700 fade-in slide-in-from-bottom-3"
            >
                <div class="mb-8 space-y-2">
                    <h1
                        v-if="title"
                        class="text-3xl font-semibold tracking-tight"
                    >
                        {{ title }}
                    </h1>
                    <p
                        v-if="description"
                        class="text-[15px] leading-relaxed text-muted-foreground"
                    >
                        {{ description }}
                    </p>
                </div>
                <slot />
            </div>

            <footer class="text-center text-xs text-muted-foreground">
                © {{ year }} {{ branding.name }}. Authorized staff only.
            </footer>
        </main>
    </div>
</template>
