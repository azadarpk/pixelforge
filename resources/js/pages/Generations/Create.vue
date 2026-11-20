<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import CostEstimate from '@/components/CostEstimate.vue';
import Heading from '@/components/Heading.vue';
import ReferenceImagesInput from '@/components/ReferenceImagesInput.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useEstimate } from '@/composables/useEstimate';
import { index as credits } from '@/routes/credits';
import { create, store } from '@/routes/generations';

const props = defineProps<{
    sizes: string[];
    qualities: string[];
    maxPromptChars: number;
    maxReferenceImages: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Generate', href: create() }],
    },
});

const form = useForm({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [] as string[],
});

// Count Unicode characters like the server (mb_strlen), not UTF-16 code units.
const promptChars = computed(() => [...form.prompt].length);
const promptTooLong = computed(() => promptChars.value > props.maxPromptChars);
const counterLabel = computed(
    () =>
        `${promptChars.value.toLocaleString()} / ${props.maxPromptChars.toLocaleString()}`,
);

const referencesValid = computed(() =>
    form.reference_images.every((url) => /^https?:\/\/\S+$/i.test(url.trim())),
);

const { estimate, loading, error } = useEstimate(() => ({
    prompt: form.prompt,
    size: form.size,
    quality: form.quality,
    reference_images: form.reference_images,
}));

const balance = computed(() => usePage().props.auth.balance);
const cannotAfford = computed(() => estimate.value?.can_afford === false);
// Not a form field: set by the server if the balance changed after the estimate.
const balanceError = computed(
    () => (form.errors as Record<string, string | undefined>).balance,
);

const canSubmit = computed(
    () =>
        form.prompt.trim() !== '' &&
        !promptTooLong.value &&
        referencesValid.value &&
        !cannotAfford.value &&
        !form.processing,
);

function submit(): void {
    form.submit(store());
}
</script>

<template>
    <Head title="Generate" />

    <div class="grid gap-8 p-4 lg:grid-cols-[1fr_22rem]">
        <form class="space-y-6" @submit.prevent="submit">
            <Heading
                title="Generate an image"
                description="Describe what you want. You see the price before you submit, and you're only charged if the image is generated."
            />

            <div class="grid gap-2">
                <div class="flex items-baseline justify-between">
                    <Label for="prompt">Prompt</Label>
                    <span
                        class="text-xs tabular-nums"
                        :class="
                            promptTooLong
                                ? 'text-destructive'
                                : 'text-muted-foreground'
                        "
                    >
                        {{ counterLabel }}
                    </span>
                </div>
                <textarea
                    id="prompt"
                    v-model="form.prompt"
                    rows="6"
                    required
                    placeholder="a lighthouse at dawn, watercolor"
                    class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
                />
                <InputError :message="form.errors.prompt" />
            </div>

            <fieldset class="grid gap-2">
                <legend class="mb-2 text-sm font-medium">Size</legend>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-for="size in sizes"
                        :key="size"
                        type="button"
                        :variant="form.size === size ? 'default' : 'outline'"
                        :aria-pressed="form.size === size"
                        @click="form.size = size"
                    >
                        {{ size }}
                    </Button>
                </div>
                <InputError :message="form.errors.size" />
            </fieldset>

            <fieldset class="grid gap-2">
                <legend class="mb-2 text-sm font-medium">Quality</legend>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-for="quality in qualities"
                        :key="quality"
                        type="button"
                        class="capitalize"
                        :variant="
                            form.quality === quality ? 'default' : 'outline'
                        "
                        :aria-pressed="form.quality === quality"
                        @click="form.quality = quality"
                    >
                        {{ quality }}
                    </Button>
                </div>
                <InputError :message="form.errors.quality" />
            </fieldset>

            <fieldset class="grid gap-2">
                <legend class="text-sm font-medium">Reference images</legend>
                <p class="text-xs text-muted-foreground">
                    Optional. Up to {{ maxReferenceImages }} image URLs.
                </p>
                <ReferenceImagesInput
                    v-model="form.reference_images"
                    :max="maxReferenceImages"
                    :errors="form.errors"
                />
            </fieldset>

            <div class="space-y-2">
                <div class="flex items-center gap-4">
                    <Button type="submit" :disabled="!canSubmit">
                        {{ form.processing ? 'Submitting…' : 'Generate' }}
                    </Button>
                    <p v-if="estimate" class="text-sm text-muted-foreground">
                        At most {{ estimate.price.max }}
                        <template v-if="balance">
                            · Balance {{ balance.display }}
                        </template>
                    </p>
                </div>
                <p
                    v-if="cannotAfford || balanceError"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    {{
                        balanceError ??
                        `This can cost up to ${estimate?.price.max}, which is more than your balance.`
                    }}
                    <Link :href="credits()" class="underline">Buy credits</Link>
                </p>
                <p v-else class="text-xs text-muted-foreground">
                    We hold the maximum price while it runs and refund the
                    difference when it finishes. Failed generations are free.
                </p>
            </div>
        </form>

        <aside class="lg:sticky lg:top-4 lg:self-start">
            <CostEstimate
                :estimate="estimate"
                :loading="loading"
                :error="error"
            />
        </aside>
    </div>
</template>
