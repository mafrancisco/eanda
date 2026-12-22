<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Printer, RotateCcw } from '@lucide/vue';
import { ref } from 'vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { index } from '@/routes/pos';
import { print as hardwarePrint } from '@/routes/pos/hardware';

defineProps<{ sizes: string[]; code: string }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Point of sale', href: index() },
            { title: 'Hardware check', href: '#' },
        ],
    },
});

type Scan = {
    code: string;
    enter: boolean;
    chars: number;
    ms: number;
    perSecond: number;
};

const buffer = ref('');
const scans = ref<Scan[]>([]);
let startedAt = 0;

function onInput(): void {
    if (buffer.value.length === 1) {
        startedAt = performance.now();
    }
}

function onEnter(): void {
    const code = buffer.value;

    if (code === '') {
        return;
    }

    const ms = Math.max(1, Math.round(performance.now() - startedAt));
    scans.value.unshift({
        code,
        enter: true,
        chars: code.length,
        ms,
        perSecond: Math.round((code.length / ms) * 1000),
    });
    scans.value = scans.value.slice(0, 8);
    buffer.value = '';
}

// A scanner types a whole code in a fraction of a second. A person takes far longer.
const looksLikeScanner = (s: Scan): boolean => s.chars >= 4 && s.perSecond > 25;
const label = (size: string): string =>
    size === 'a4' ? 'A4' : size.replace('mm', ' mm');
</script>

<template>
    <Head title="Hardware check" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Hardware check"
            description="Check the barcode scanner and the receipt printer before relying on them. The full checklist is in docs/operations/hardware-check.md."
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >1. Barcode scanner</CardTitle
                ></CardHeader
            >
            <CardContent class="flex flex-col gap-4">
                <p class="text-sm text-muted-foreground">
                    Click the box and scan any barcode. The scanner should type
                    the code and press Enter by itself.
                </p>
                <div class="flex max-w-xl gap-2">
                    <Input
                        v-model="buffer"
                        placeholder="Scan here"
                        autocomplete="off"
                        aria-label="Scanner test"
                        @input="onInput"
                        @keydown.enter.prevent="onEnter"
                    />
                    <Button
                        variant="outline"
                        @click="
                            scans = [];
                            buffer = '';
                        "
                        ><RotateCcw /> Clear</Button
                    >
                </div>
                <p v-if="!scans.length" class="text-sm text-muted-foreground">
                    Nothing scanned yet.
                </p>
                <div v-else class="divide-y text-sm">
                    <div
                        v-for="(s, i) in scans"
                        :key="i"
                        class="flex flex-wrap items-center justify-between gap-2 py-2"
                    >
                        <span class="font-mono font-medium">{{ s.code }}</span>
                        <span class="text-muted-foreground">
                            {{ s.chars }} characters in {{ s.ms }} ms · Enter
                            received ·
                            <span
                                :class="
                                    looksLikeScanner(s)
                                        ? 'font-medium text-emerald-700 dark:text-emerald-400'
                                        : 'font-medium text-amber-700 dark:text-amber-400'
                                "
                            >
                                {{
                                    looksLikeScanner(s)
                                        ? 'looks like a scanner'
                                        : 'looks typed by hand'
                                }}
                            </span>
                        </span>
                    </div>
                </div>
                <Alert>
                    <AlertDescription
                        >If a code appears but never shows "Enter received", set
                        the scanner to add an Enter after each code. If the
                        characters are wrong, set it to the US keyboard
                        layout.</AlertDescription
                    >
                </Alert>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >2. Receipt printer</CardTitle
                ></CardHeader
            >
            <CardContent class="flex flex-col gap-4">
                <p class="text-sm text-muted-foreground">
                    Print the test at the size that matches the printer. In the
                    print dialog set margins to None or Default, scale to 100%,
                    and turn headers and footers off. Then scan the printed
                    barcode back. It should read
                    <span class="font-mono font-medium">{{ code }}</span>.
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-for="size in sizes"
                        :key="size"
                        variant="outline"
                        as-child
                    >
                        <a
                            :href="hardwarePrint.url(size)"
                            target="_blank"
                            rel="noopener"
                            ><Printer /> Print test, {{ label(size) }}</a
                        >
                    </Button>
                </div>
            </CardContent>
        </Card>

        <p class="text-sm text-muted-foreground">
            Done?
            <Link :href="index()" class="underline"
                >Back to the point of sale</Link
            >.
        </p>
    </div>
</template>
