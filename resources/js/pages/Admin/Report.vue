<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Check, X } from '@lucide/vue';
import { reactive } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { report } from '@/routes/admin';

type Money = {
    generations: number;
    spend: string;
    cost: string;
    profit: string;
};

type Reconciliation = {
    matches: boolean;
    generations: number;
    cost: string;
    difference: string;
    generations_difference: number;
};

const props = defineProps<{
    filters: { start: string; end: string };
    pixelforgeAvailable: boolean;
    days: (Money & { date: string; reconciliation: Reconciliation | null })[];
    perUserPerDay: (Money & { date: string; user: string })[];
    perUser: (Money & { user: string })[];
    totals: Money;
    errors?: Record<string, string>;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Admin report', href: report() }],
    },
});

const range = reactive({ ...props.filters });

function apply(): void {
    router.get(report.url(), range, { preserveState: true });
}
</script>

<template>
    <Head title="Admin report" />

    <div class="space-y-8 p-4">
        <Heading
            title="Usage report"
            description="Succeeded generations grouped by the UTC date they completed — the day Pixelforge bills them. Exact 9-decimal values."
        />

        <form class="flex flex-wrap items-end gap-4" @submit.prevent="apply">
            <div class="grid gap-1">
                <Label for="start">From (UTC)</Label>
                <Input id="start" v-model="range.start" type="date" />
            </div>
            <div class="grid gap-1">
                <Label for="end">To (UTC)</Label>
                <Input id="end" v-model="range.end" type="date" />
            </div>
            <Button type="submit">Apply</Button>
            <p class="text-sm text-muted-foreground">
                Showing {{ filters.start }} to {{ filters.end }} (max 92 days)
            </p>
            <InputError
                class="w-full"
                :message="errors?.start ?? errors?.end"
            />
        </form>

        <p
            v-if="!pixelforgeAvailable"
            class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200"
        >
            Couldn't reach Pixelforge's usage API, so the reconciliation column
            is unavailable. Our own numbers below are still accurate.
        </p>

        <section class="space-y-2">
            <h2 class="font-medium">Totals</h2>
            <dl class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                <div class="rounded-lg border p-3">
                    <dt class="text-xs text-muted-foreground">Generations</dt>
                    <dd class="text-lg font-semibold">
                        {{ totals.generations }}
                    </dd>
                </div>
                <div class="rounded-lg border p-3">
                    <dt class="text-xs text-muted-foreground">Credit spend</dt>
                    <dd class="font-mono text-lg">{{ totals.spend }}</dd>
                </div>
                <div class="rounded-lg border p-3">
                    <dt class="text-xs text-muted-foreground">Provider cost</dt>
                    <dd class="font-mono text-lg">{{ totals.cost }}</dd>
                </div>
                <div class="rounded-lg border p-3">
                    <dt class="text-xs text-muted-foreground">Profit</dt>
                    <dd class="font-mono text-lg">{{ totals.profit }}</dd>
                </div>
            </dl>
        </section>

        <section class="space-y-2">
            <h2 class="font-medium">Per day</h2>
            <div class="overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-xs">
                        <tr>
                            <th class="p-2">Date</th>
                            <th class="p-2 text-right">Generations</th>
                            <th class="p-2 text-right">Credit spend</th>
                            <th class="p-2 text-right">Provider cost</th>
                            <th class="p-2 text-right">Profit</th>
                            <th class="p-2 text-right">Pixelforge cost</th>
                            <th class="p-2 text-right">Pixelforge count</th>
                            <th class="p-2 text-center">Match</th>
                        </tr>
                    </thead>
                    <tbody class="font-mono">
                        <tr
                            v-for="day in days"
                            :key="day.date"
                            class="border-t"
                            :class="{
                                'text-muted-foreground':
                                    day.generations === 0 &&
                                    day.reconciliation?.matches !== false,
                            }"
                        >
                            <td class="p-2">{{ day.date }}</td>
                            <td class="p-2 text-right">
                                {{ day.generations }}
                            </td>
                            <td class="p-2 text-right">{{ day.spend }}</td>
                            <td class="p-2 text-right">{{ day.cost }}</td>
                            <td class="p-2 text-right">{{ day.profit }}</td>
                            <template v-if="day.reconciliation">
                                <td class="p-2 text-right">
                                    {{ day.reconciliation.cost }}
                                </td>
                                <td class="p-2 text-right">
                                    {{ day.reconciliation.generations }}
                                </td>
                                <td class="p-2 text-center">
                                    <span
                                        v-if="day.reconciliation.matches"
                                        class="inline-flex text-emerald-600"
                                        title="Matches Pixelforge exactly"
                                    >
                                        <Check class="size-4" />
                                    </span>
                                    <span
                                        v-else
                                        class="inline-flex items-center gap-1 text-red-600"
                                        :title="`Cost difference ${day.reconciliation.difference}, count difference ${day.reconciliation.generations_difference}`"
                                    >
                                        <X class="size-4" />
                                        {{ day.reconciliation.difference }}
                                    </span>
                                </td>
                            </template>
                            <td v-else colspan="3" class="p-2 text-center">
                                —
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="space-y-2">
            <h2 class="font-medium">Per user per day</h2>
            <p
                v-if="perUserPerDay.length === 0"
                class="text-sm text-muted-foreground"
            >
                No succeeded generations in this range.
            </p>
            <div v-else class="overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-xs">
                        <tr>
                            <th class="p-2">Date</th>
                            <th class="p-2">User</th>
                            <th class="p-2 text-right">Generations</th>
                            <th class="p-2 text-right">Credit spend</th>
                            <th class="p-2 text-right">Provider cost</th>
                            <th class="p-2 text-right">Profit</th>
                        </tr>
                    </thead>
                    <tbody class="font-mono">
                        <tr
                            v-for="row in perUserPerDay"
                            :key="row.date + row.user"
                            class="border-t"
                        >
                            <td class="p-2">{{ row.date }}</td>
                            <td class="p-2 font-sans">{{ row.user }}</td>
                            <td class="p-2 text-right">
                                {{ row.generations }}
                            </td>
                            <td class="p-2 text-right">{{ row.spend }}</td>
                            <td class="p-2 text-right">{{ row.cost }}</td>
                            <td class="p-2 text-right">{{ row.profit }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="space-y-2">
            <h2 class="font-medium">Per user (whole range)</h2>
            <p
                v-if="perUser.length === 0"
                class="text-sm text-muted-foreground"
            >
                No succeeded generations in this range.
            </p>
            <div v-else class="overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-xs">
                        <tr>
                            <th class="p-2">User</th>
                            <th class="p-2 text-right">Generations</th>
                            <th class="p-2 text-right">Credit spend</th>
                            <th class="p-2 text-right">Provider cost</th>
                            <th class="p-2 text-right">Profit</th>
                        </tr>
                    </thead>
                    <tbody class="font-mono">
                        <tr
                            v-for="row in perUser"
                            :key="row.user"
                            class="border-t"
                        >
                            <td class="p-2 font-sans">{{ row.user }}</td>
                            <td class="p-2 text-right">
                                {{ row.generations }}
                            </td>
                            <td class="p-2 text-right">{{ row.spend }}</td>
                            <td class="p-2 text-right">{{ row.cost }}</td>
                            <td class="p-2 text-right">{{ row.profit }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
