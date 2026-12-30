<script setup lang="ts">
import { useDashboardDesign } from '@/composables/useDashboardDesign';

defineSlots<{ default?: () => unknown }>();

// The next dashboard titles a group in plain 14px type at 40% white, not small capitals.
const { isNext } = useDashboardDesign();
</script>

<template>
    <div class="flex h-7 shrink-0 items-end pb-1.5 pl-2.5">
        <span
            class="whitespace-nowrap"
            :class="
                isNext
                    ? 'text-[14px]/5 text-fg-muted'
                    : 'text-[11px]/3.5 font-medium tracking-[0.08em] text-fg-muted uppercase'
            "
        >
            <slot />
        </span>
    </div>
</template>
