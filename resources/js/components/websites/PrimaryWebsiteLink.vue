<script setup lang="ts">
import { ArrowUpRight } from '@lucide/vue';

defineProps<{ website: { url: string; count: number } }>();
</script>

<template>
    <a
        :href="website.url"
        target="_blank"
        rel="noopener noreferrer"
        :title="website.url"
        :aria-label="$t('Open :name', { name: website.url })"
        class="relative z-10 inline-flex shrink-0 items-center gap-0.5 rounded text-xs text-fg-secondary hover:text-fg-primary focus-visible:outline-2"
        @click.stop
    >
        <ArrowUpRight class="size-3.5" aria-hidden="true" />
        <span v-if="website.count > 1">+{{ website.count - 1 }}</span>
    </a>
</template>
