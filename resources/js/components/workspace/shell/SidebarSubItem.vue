<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import treeLast from '@/components/dash/assets/tree-last.svg?raw';
import treeMiddle from '@/components/dash/assets/tree-middle.svg?raw';
import { useDashboardDesign } from '@/composables/useDashboardDesign';

const {
    label,
    href,
    current = false,
    last = false,
} = defineProps<{
    label: string;
    href: string;
    current?: boolean;
    last?: boolean;
}>();

// The next dashboard drops the tree lines: sub-pages sit in line with their parent's label, and
// the current one gets the same short bar as a top-level row.
const { isNext } = useDashboardDesign();
</script>

<template>
    <Link
        :href="href"
        prefetch
        :cache-for="['15s', '60s']"
        class="group/sub relative flex w-full shrink-0 items-center pr-2.5 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
        :class="[
            isNext ? 'h-7 rounded-[8px] pl-10' : 'h-[30px] pl-[39px]',
            current
                ? ['bg-surface-raised', { 'rounded-[6px]': !isNext }]
                : ['hover:bg-surface-hover', { 'rounded-[8px]': !isNext }],
        ]"
        :aria-current="current ? 'page' : undefined"
    >
        <span
            v-if="isNext && current"
            class="absolute top-1/2 left-0 h-4 w-1 -translate-y-1/2 rounded-[3px] bg-(--dash-blue)"
            aria-hidden="true"
        />
        <span
            v-if="!isNext"
            class="pointer-events-none absolute top-[-10px] left-0 flex size-10 text-(--dash-tree)"
            aria-hidden="true"
            v-html="last ? treeLast : treeMiddle"
        />
        <span
            class="truncate"
            :class="[
                isNext ? 'text-[14px]/5' : 'text-[13px]/5 tracking-[-0.005em]',
                current
                    ? 'text-fg-primary'
                    : 'text-fg-secondary transition-colors group-hover/sub:text-fg-primary',
            ]"
            >{{ label }}</span
        >
    </Link>
</template>
