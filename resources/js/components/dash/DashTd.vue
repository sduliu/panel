<script setup lang="ts">
import { useDashboardDesign } from '@/composables/useDashboardDesign';

const { first = false, height = 44 } = defineProps<{
    first?: boolean;
    height?: number;
}>();

defineSlots<{ default?: () => unknown; lead?: () => unknown }>();

// The next dashboard's cells: 12px type in full white, a faint rule under each row, and no
// column lines.
const { isNext } = useDashboardDesign();
</script>

<template>
    <td
        class="p-0 align-middle"
        :class="
            isNext
                ? 'border-b border-b-(--dash-next-row)'
                : 'border-r-[0.5px] border-b-[0.5px] border-r-edge-cell border-b-edge'
        "
    >
        <div
            class="flex min-w-0 items-center pr-3 whitespace-nowrap"
            :class="[
                first ? 'gap-3 pl-5' : 'gap-2 pl-3.5',
                isNext
                    ? 'text-[12px]/[18px] text-fg-primary'
                    : 'text-[13px]/5 text-fg-secondary',
            ]"
            :style="{ height: `${height}px` }"
        >
            <slot name="lead" />
            <slot />
        </div>
    </td>
</template>
