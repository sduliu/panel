<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { Component } from 'vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import { useDashboardDesign } from '@/composables/useDashboardDesign';

const {
    label,
    icon,
    href,
    external = false,
    current = false,
    bright = false,
    badge = null,
    group = null,
    collapsed = false,
    expanded = null,
} = defineProps<{
    label: string;
    icon: FilledIconName | Component;
    /** Without one the row is a button that emits `select`. */
    href?: string;
    external?: boolean;
    current?: boolean;
    bright?: boolean;
    badge?: number | null;
    group?: 'open' | 'closed' | null;
    collapsed?: boolean;
    /** For a button that opens and closes something. */
    expanded?: boolean | null;
}>();

const emit = defineEmits<{ toggle: []; select: [] }>();

// The next dashboard's rows: 28px, 14px type in full white, and a short bar at the left of the
// current one.
const { isNext } = useDashboardDesign();
</script>

<template>
    <div
        class="group/item relative flex w-full shrink-0 items-center rounded-[8px] transition-colors duration-150"
        :class="[
            isNext ? 'h-7' : 'h-8',
            current
                ? 'bg-surface-raised'
                : 'hover:bg-surface-hover has-focus-visible:bg-surface-hover',
        ]"
    >
        <span
            v-if="isNext && current && !collapsed"
            class="absolute top-1/2 left-0 h-4 w-1 -translate-y-1/2 rounded-[3px] bg-(--dash-blue)"
            aria-hidden="true"
        />
        <component
            :is="!href ? 'button' : external ? 'a' : Link"
            :type="href ? undefined : 'button'"
            :href="href"
            :prefetch="href && !external ? true : undefined"
            :cache-for="href && !external ? ['15s', '60s'] : undefined"
            :target="external ? '_blank' : undefined"
            :rel="external ? 'noopener' : undefined"
            class="flex h-full min-w-0 flex-1 items-center rounded-[8px] focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
            :class="[
                collapsed ? 'justify-center px-0' : 'px-2.5',
                isNext ? 'gap-2' : 'gap-[11px]',
                { 'cursor-pointer text-left': !href },
            ]"
            :aria-current="href && current ? 'page' : undefined"
            :aria-expanded="href ? undefined : (expanded ?? undefined)"
            @click="!href && emit('select')"
            :aria-label="collapsed ? label : undefined"
            :title="collapsed ? label : undefined"
        >
            <FilledIcon
                v-if="typeof icon === 'string'"
                :name="icon"
                :size="isNext ? 20 : 18"
                :class="
                    bright || isNext ? 'text-fg-primary' : 'text-fg-tertiary'
                "
            />
            <component
                :is="icon"
                v-else
                class="shrink-0"
                :class="
                    isNext
                        ? 'size-5 text-fg-primary'
                        : 'size-[18px] text-fg-tertiary'
                "
                :stroke-width="1.6"
            />
            <span
                v-if="!collapsed"
                class="min-w-0 flex-1 truncate"
                :class="[
                    isNext
                        ? 'text-[14px]/5 text-fg-primary'
                        : 'text-[13px]/5 tracking-[-0.01em]',
                    !isNext &&
                        (current
                            ? 'font-medium text-fg-primary'
                            : 'text-fg-tertiary transition-colors group-hover/item:text-fg-secondary'),
                ]"
                >{{ label }}</span
            >
            <span
                v-if="badge && !collapsed"
                class="flex h-[18px] min-w-5 shrink-0 items-center justify-center rounded-[5px] border-[0.5px] border-edge-strong bg-surface-badge px-1 text-[11px]/3.5 font-medium text-fg-secondary tabular-nums"
                :aria-label="$t(':count left', { count: String(badge) })"
                >{{ badge }}</span
            >
        </component>
        <button
            v-if="group && !collapsed"
            type="button"
            class="mr-2 flex size-5 shrink-0 cursor-pointer items-center justify-center rounded-[5px] text-fg-tertiary transition-colors hover:bg-surface-raised hover:text-fg-secondary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            :aria-expanded="group === 'open'"
            :aria-label="
                group === 'open'
                    ? $t('Hide :name', { name: label })
                    : $t('Show :name', { name: label })
            "
            @click="emit('toggle')"
        >
            <FilledIcon
                :name="group === 'open' ? 'chevron-up' : 'chevron-down'"
            />
        </button>
    </div>
</template>
