<script setup lang="ts">
import type { Estimate } from '@/types';

defineProps<{
    estimate: Estimate | null;
    loading: boolean;
    error: string | null;
}>();
</script>

<template>
    <div class="rounded-xl border p-4" aria-live="polite">
        <div class="flex items-baseline justify-between gap-2">
            <h2 class="text-sm font-medium text-muted-foreground">
                Estimated price
            </h2>
            <span v-if="loading" class="text-xs text-muted-foreground">
                Updating…
            </span>
        </div>

        <p v-if="error" class="mt-2 text-sm text-muted-foreground">
            {{ error }}
        </p>

        <template v-else-if="estimate">
            <p
                class="mt-1 text-2xl font-semibold tabular-nums"
                :title="estimate.price.exact"
            >
                {{ estimate.price.display }}
            </p>
            <p class="text-sm">
                You'll pay <strong>at most {{ estimate.price.max }}</strong
                >.
            </p>

            <table class="mt-4 w-full text-sm">
                <thead class="text-left text-xs text-muted-foreground">
                    <tr>
                        <th class="pb-1 font-normal">Tokens</th>
                        <th class="pb-1 text-right font-normal">Count</th>
                        <th class="pb-1 text-right font-normal">Price</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="line in estimate.breakdown"
                        :key="line.type"
                        class="border-t"
                    >
                        <td class="py-1.5">{{ line.label }}</td>
                        <td class="py-1.5 text-right tabular-nums">
                            {{ line.tokens }}
                        </td>
                        <td
                            class="py-1.5 text-right tabular-nums"
                            :title="line.price.exact"
                        >
                            {{ line.price.display }}
                        </td>
                    </tr>
                </tbody>
            </table>

            <p class="mt-4 text-xs text-muted-foreground">
                The final price depends on the exact length of your prompt in
                tokens and on how much the model "thinks" (reasoning tokens). It
                is always within this range.
                <strong>Failed generations are free.</strong>
            </p>
        </template>

        <p v-else class="mt-2 text-sm text-muted-foreground">
            Write a prompt to see the price.
        </p>
    </div>
</template>
