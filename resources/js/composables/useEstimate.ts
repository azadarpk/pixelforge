import { useDebounceFn } from '@vueuse/core';
import { onBeforeUnmount, ref, watch } from 'vue';
import type { WatchSource } from 'vue';
import { estimate as estimateRoute } from '@/routes/generations';
import type { Estimate } from '@/types';

export type EstimateInput = {
    prompt: string;
    size: string;
    quality: string;
    reference_images: string[];
};

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * Asks the server for the price whenever the input changes (debounced 250 ms).
 * The server is the single source of the pricing formula; this only displays it.
 */
export function useEstimate(input: WatchSource<EstimateInput>) {
    const estimate = ref<Estimate | null>(null);
    const loading = ref(false);
    const error = ref<string | null>(null);
    let controller: AbortController | null = null;

    async function load(data: EstimateInput): Promise<void> {
        if (data.prompt.trim() === '') {
            estimate.value = null;
            error.value = null;

            return;
        }

        // Only the latest request may update the display.
        controller?.abort();
        const current = new AbortController();
        controller = current;
        loading.value = true;

        try {
            const response = await fetch(estimateRoute.url(), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify(data),
                signal: current.signal,
            });

            if (response.status === 422) {
                estimate.value = null;
                error.value = 'Fix the form to see the price.';
            } else if (!response.ok) {
                error.value =
                    "Couldn't load the price right now. Try again in a moment.";
            } else {
                estimate.value = (await response.json()) as Estimate;
                error.value = null;
            }
        } catch (e) {
            if ((e as Error).name !== 'AbortError') {
                error.value =
                    "Couldn't load the price right now. Try again in a moment.";
            }
        } finally {
            if (controller === current) {
                loading.value = false;
            }
        }
    }

    const debouncedLoad = useDebounceFn(load, 250);

    watch(input, (data) => void debouncedLoad(data), {
        deep: true,
        immediate: true,
    });

    onBeforeUnmount(() => controller?.abort());

    return { estimate, loading, error };
}
