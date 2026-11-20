<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Wallet } from '@lucide/vue';
import { computed } from 'vue';
import { index as credits } from '@/routes/credits';

const balance = computed(() => usePage().props.auth.balance);
</script>

<template>
    <Link
        v-if="balance"
        :href="credits()"
        class="inline-flex items-center gap-2 rounded-full border px-3 py-1 text-sm hover:bg-accent"
        :title="`Balance ${balance.exact} — buy credits`"
    >
        <Wallet class="size-4 text-muted-foreground" />
        <span class="tabular-nums">{{ balance.display }}</span>
    </Link>
</template>
