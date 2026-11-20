<script setup lang="ts">
import { Plus, X } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

const urls = defineModel<string[]>({ required: true });

// Bound rather than static: vue-tsc 3.3 mis-parses a static attribute containing
// "//" inside a v-for and loses the loop variables.
const placeholder = 'https://example.com/reference.png';

const props = defineProps<{
    max: number;
    errors: Record<string, string | undefined>;
}>();

function add(): void {
    if (urls.value.length < props.max) {
        urls.value.push('');
    }
}

function remove(position: number): void {
    urls.value.splice(position, 1);
}
</script>

<template>
    <div class="grid gap-2">
        <div v-for="(url, position) in urls" :key="position" class="grid gap-1">
            <div class="flex gap-2">
                <Input
                    v-model="urls[position]"
                    type="url"
                    :placeholder="placeholder"
                    :aria-label="`Reference image ${position + 1}`"
                />
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    :aria-label="`Remove reference image ${position + 1}`"
                    @click="remove(position)"
                >
                    <X />
                </Button>
            </div>
            <InputError :message="errors[`reference_images.${position}`]" />
        </div>

        <div>
            <Button
                type="button"
                variant="outline"
                size="sm"
                :disabled="urls.length >= max"
                @click="add"
            >
                <Plus /> Add reference image
            </Button>
        </div>
        <InputError :message="errors.reference_images" />
    </div>
</template>
