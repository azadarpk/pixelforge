<script setup lang="ts">
import { ImageOff, ImageIcon } from '@lucide/vue';
import StatusBadge from '@/components/StatusBadge.vue';
import type { Generation } from '@/types';

defineProps<{
    generation: Generation;
}>();

function formatTime(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString() : '—';
}
</script>

<template>
    <article class="flex flex-col gap-4 rounded-xl border p-4 sm:flex-row">
        <div
            class="flex size-32 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-muted text-muted-foreground"
        >
            <a
                v-if="generation.image_url"
                :href="generation.image_url"
                target="_blank"
                rel="noopener"
                title="Open full size"
            >
                <img
                    :src="generation.image_url"
                    :alt="generation.prompt"
                    class="size-32 object-cover"
                    loading="lazy"
                />
            </a>
            <div
                v-else-if="generation.image_expired"
                class="flex flex-col items-center gap-1 text-xs"
            >
                <ImageOff class="size-6" />
                Image expired
            </div>
            <ImageIcon v-else class="size-8 opacity-40" />
        </div>

        <div class="min-w-0 flex-1 space-y-2">
            <div class="flex flex-wrap items-center gap-2">
                <StatusBadge
                    :status="generation.status"
                    :label="generation.status_label"
                />
                <span
                    v-if="generation.status_hint"
                    class="text-xs text-muted-foreground"
                >
                    {{ generation.status_hint }}
                </span>
            </div>

            <p class="line-clamp-3 text-sm break-words">
                {{ generation.prompt }}
            </p>

            <p class="text-xs text-muted-foreground">
                {{ generation.size }} · {{ generation.quality }} ·
                {{ generation.reference_count }} reference
                {{ generation.reference_count === 1 ? 'image' : 'images' }}
            </p>

            <p
                v-if="generation.error_message"
                class="text-sm text-destructive"
                role="alert"
            >
                {{ generation.error_message }}
            </p>

            <dl class="grid grid-cols-2 gap-x-4 gap-y-1 text-xs sm:grid-cols-4">
                <div>
                    <dt class="text-muted-foreground">Estimate</dt>
                    <dd class="tabular-nums" :title="generation.estimate.exact">
                        {{ generation.estimate.display }}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">Price</dt>
                    <dd
                        v-if="generation.charge"
                        class="font-medium tabular-nums"
                        :title="generation.charge.exact"
                    >
                        {{ generation.charge.display }}
                    </dd>
                    <dd v-else class="text-muted-foreground">Pending</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">Created</dt>
                    <dd>{{ formatTime(generation.created_at) }}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">Completed</dt>
                    <dd>{{ formatTime(generation.completed_at) }}</dd>
                </div>
            </dl>

            <dl
                v-if="generation.tokens.length"
                class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
            >
                <div v-for="t in generation.tokens" :key="t.label">
                    <dt class="inline">{{ t.label }}:</dt>
                    <dd class="inline tabular-nums">{{ t.count }}</dd>
                </div>
            </dl>
        </div>
    </article>
</template>
