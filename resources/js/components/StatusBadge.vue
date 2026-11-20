<script setup lang="ts">
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import type { GenerationStatus } from '@/types';

const props = defineProps<{
    status: GenerationStatus;
    label: string;
}>();

const classes = computed(() => {
    switch (props.status) {
        case 'succeeded':
            return 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300';
        case 'failed':
            return 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300';
        case 'processing':
            return 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300';
        default:
            return 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300';
    }
});

const isActive = computed(
    () => props.status !== 'succeeded' && props.status !== 'failed',
);
</script>

<template>
    <Badge variant="secondary" :class="classes">
        <span
            v-if="isActive"
            class="size-1.5 animate-pulse rounded-full bg-current"
        />
        {{ label }}
    </Badge>
</template>
