<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { index, store } from '@/routes/credits';
import type { Paginated } from '@/types';

type Entry = {
    id: number;
    label: string;
    prompt: string | null;
    amount: string;
    is_credit: boolean;
    created_at: string;
};

defineProps<{
    packs: { id: string; label: string }[];
    entries: Paginated<Entry>;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Credits', href: index() }],
    },
});

const balance = computed(() => usePage().props.auth.balance);
const form = useForm({ pack: '' });

function buy(pack: string): void {
    form.pack = pack;
    form.submit(store(), { preserveScroll: true });
}
</script>

<template>
    <Head title="Credits" />

    <div class="space-y-8 p-4">
        <Heading
            title="Credits"
            description="Credits are US dollars. Each generation holds its maximum price while it runs; you're charged the exact price when it succeeds and nothing if it fails."
        />

        <section class="flex flex-wrap items-end gap-6">
            <div>
                <p class="text-sm text-muted-foreground">Balance</p>
                <p
                    class="text-3xl font-semibold tabular-nums"
                    :title="balance?.exact"
                >
                    {{ balance?.display }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-for="pack in packs"
                    :key="pack.id"
                    variant="outline"
                    :disabled="form.processing"
                    @click="buy(pack.id)"
                >
                    Buy {{ pack.label }}
                </Button>
            </div>
            <p class="w-full text-xs text-muted-foreground">
                This is a demo: purchases are simulated and no payment is taken.
            </p>
        </section>

        <section class="space-y-2">
            <h2 class="font-medium">History</h2>
            <p
                v-if="entries.data.length === 0"
                class="text-sm text-muted-foreground"
            >
                No transactions yet.
            </p>
            <div v-else class="overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-xs">
                        <tr>
                            <th class="p-2">When</th>
                            <th class="p-2">What</th>
                            <th class="p-2 text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="entry in entries.data"
                            :key="entry.id"
                            class="border-t"
                        >
                            <td class="p-2 whitespace-nowrap">
                                {{
                                    new Date(entry.created_at).toLocaleString()
                                }}
                            </td>
                            <td class="p-2">
                                {{ entry.label }}
                                <span
                                    v-if="entry.prompt"
                                    class="block max-w-md truncate text-xs text-muted-foreground"
                                >
                                    {{ entry.prompt }}
                                </span>
                            </td>
                            <td
                                class="p-2 text-right font-mono"
                                :class="
                                    entry.is_credit
                                        ? 'text-emerald-600'
                                        : 'text-foreground'
                                "
                            >
                                {{ entry.amount }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <nav
                v-if="entries.last_page > 1"
                class="flex justify-between text-sm"
            >
                <Link
                    v-if="entries.prev_page_url"
                    :href="entries.prev_page_url"
                    class="underline"
                    >Newer</Link
                >
                <span v-else />
                <Link
                    v-if="entries.next_page_url"
                    :href="entries.next_page_url"
                    class="underline"
                    >Older</Link
                >
            </nav>
        </section>
    </div>
</template>
