<script setup lang="ts">
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import GenerationCard from '@/components/GenerationCard.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { create, index } from '@/routes/generations';
import type { Generation, Paginated } from '@/types';

const props = defineProps<{
    generations: Paginated<Generation>;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'History', href: index() }],
    },
});

// Poll (partial reload of the list and the balance) only while something can still change.
const hasPending = computed(() =>
    props.generations.data.some((g) => !g.is_final),
);

const { start, stop } = usePoll(
    3000,
    { only: ['generations', 'auth'] },
    { autoStart: false },
);

watch(hasPending, (pending) => (pending ? start() : stop()), {
    immediate: true,
});
</script>

<template>
    <Head title="History" />

    <div class="space-y-6 p-4">
        <div class="flex items-start justify-between gap-4">
            <Heading
                title="History"
                description="Your generations, newest first. Prices are final once a generation succeeds; failed generations are free."
            />
            <Button as-child>
                <Link :href="create()">New generation</Link>
            </Button>
        </div>

        <div
            v-if="generations.data.length === 0"
            class="rounded-xl border border-dashed p-10 text-center"
        >
            <p class="text-sm text-muted-foreground">No generations yet.</p>
            <Button as-child class="mt-4">
                <Link :href="create()">Generate your first image</Link>
            </Button>
        </div>

        <div v-else class="space-y-4">
            <GenerationCard
                v-for="generation in generations.data"
                :key="generation.id"
                :generation="generation"
            />
        </div>

        <nav
            v-if="generations.last_page > 1"
            class="flex items-center justify-between text-sm"
        >
            <Button
                variant="outline"
                size="sm"
                :disabled="!generations.prev_page_url"
                as-child
            >
                <Link
                    v-if="generations.prev_page_url"
                    :href="generations.prev_page_url"
                    >Newer</Link
                >
                <span v-else>Newer</span>
            </Button>
            <span class="text-muted-foreground">
                Page {{ generations.current_page }} of
                {{ generations.last_page }}
            </span>
            <Button
                variant="outline"
                size="sm"
                :disabled="!generations.next_page_url"
                as-child
            >
                <Link
                    v-if="generations.next_page_url"
                    :href="generations.next_page_url"
                    >Older</Link
                >
                <span v-else>Older</span>
            </Button>
        </nav>
    </div>
</template>
