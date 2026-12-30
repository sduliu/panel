<script setup lang="ts">
import { computed } from 'vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import { useDashboardDesign } from '@/composables/useDashboardDesign';

const {
    icon,
    width,
    first = false,
    fill = false,
    sortable = false,
    sortDir = null,
} = defineProps<{
    icon?: FilledIconName;
    width?: number;
    first?: boolean;
    fill?: boolean;
    /** The column can be sorted by clicking its header. */
    sortable?: boolean;
    /** Set when this is the sorted column; the header shows the arrow and aria-sort. */
    sortDir?: 'asc' | 'desc' | null;
}>();

const emit = defineEmits<{ sort: [] }>();

defineSlots<{
    default?: () => unknown;
    lead?: () => unknown;
    trail?: () => unknown;
}>();

// The next dashboard's headers: 12px names at 40% white over a 20% rule, no column lines and
// no icons.
const { isNext } = useDashboardDesign();
const label = computed(() =>
    isNext.value
        ? 'text-[12px]/[18px] font-normal'
        : 'text-[13px]/5 font-medium tracking-[-0.01em]',
);
</script>

<template>
    <th
        scope="col"
        class="h-10 p-0 align-middle font-normal"
        :class="
            isNext
                ? 'border-b border-b-edge-strong'
                : 'border-r-[0.5px] border-b-[0.5px] border-r-edge-cell border-b-edge'
        "
        :aria-sort="
            sortable
                ? sortDir === 'asc'
                    ? 'ascending'
                    : sortDir === 'desc'
                      ? 'descending'
                      : 'none'
                : undefined
        "
        :style="
            width && !fill
                ? { width: `${width}px`, minWidth: `${width}px` }
                : undefined
        "
    >
        <div
            class="flex h-10 items-center pr-3"
            :class="first ? 'gap-3 pl-5' : 'gap-2 pl-3.5'"
        >
            <slot name="lead" />
            <button
                v-if="sortable"
                type="button"
                class="flex h-full min-w-0 cursor-pointer items-center gap-2 rounded-[5px] text-left hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                @click="emit('sort')"
            >
                <FilledIcon
                    v-if="icon && !isNext"
                    :name="icon"
                    class="text-fg-muted"
                />
                <span
                    class="truncate whitespace-nowrap"
                    :class="[
                        label,
                        sortDir !== null
                            ? 'text-fg-primary'
                            : isNext
                              ? 'text-fg-muted'
                              : 'text-fg-secondary',
                    ]"
                >
                    <slot />
                </span>
                <FilledIcon
                    :name="
                        sortDir === 'asc'
                            ? 'chevron-up'
                            : sortDir === 'desc'
                              ? 'chevron-down'
                              : 'chevrons-up-down'
                    "
                    :size="13"
                    class="shrink-0"
                    :class="
                        sortDir !== null
                            ? 'text-fg-primary'
                            : 'text-fg-muted/60'
                    "
                />
            </button>
            <template v-else>
                <FilledIcon
                    v-if="icon && !isNext"
                    :name="icon"
                    class="text-fg-muted"
                />
                <span
                    class="truncate whitespace-nowrap"
                    :class="[
                        label,
                        isNext ? 'text-fg-muted' : 'text-fg-secondary',
                    ]"
                >
                    <slot />
                </span>
            </template>
            <span v-if="$slots.trail" class="ml-auto flex items-center">
                <slot name="trail" />
            </span>
        </div>
    </th>
</template>
