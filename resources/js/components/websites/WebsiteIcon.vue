<script setup lang="ts">
import { computed, ref } from 'vue';
import type { WebsiteRow } from './websites';

const props = defineProps<{ website: WebsiteRow }>();
const failed = ref('');
const icon = computed(() => {
    const { iconUrl, url, canMonitor } = props.website;
    if (iconUrl) return iconUrl;
    if (!canMonitor || !url.startsWith('https://')) return '';
    return new URL('/favicon.ico?v=1', url).href;
});
const colors = [
    'bg-blue-500/15 text-blue-700 dark:text-blue-300',
    'bg-violet-500/15 text-violet-700 dark:text-violet-300',
    'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300',
    'bg-amber-500/15 text-amber-800 dark:text-amber-300',
    'bg-rose-500/15 text-rose-700 dark:text-rose-300',
];
const color = computed(() => {
    let hash = 0;
    for (const letter of props.website.name)
        hash = (hash * 31 + letter.charCodeAt(0)) >>> 0;
    return colors[hash % colors.length];
});
</script>

<template>
    <span
        aria-hidden="true"
        class="grid size-7 shrink-0 place-items-center rounded-lg text-sm font-semibold"
        :class="
            icon && icon !== failed
                ? 'border border-edge bg-surface-well'
                : color
        "
    >
        <img
            v-if="icon && icon !== failed"
            :key="icon"
            :src="icon"
            alt=""
            loading="lazy"
            referrerpolicy="no-referrer"
            class="size-5 rounded object-contain"
            @error="failed = icon"
        />
        <template v-else>{{
            Array.from(website.name)[0]?.toUpperCase()
        }}</template>
    </span>
</template>
