<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronLeft, Menu, Moon, Search, Sun } from '@lucide/vue';
import { computed } from 'vue';
import DashBreadcrumb from '@/components/dash/DashBreadcrumb.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import WorkspaceMenu from '@/components/workspace/WorkspaceMenu.vue';
import { useAutoCrumbs } from '@/components/workspace/shell/useAutoCrumbs';
import { useAppearance } from '@/composables/useAppearance';
import { useCommandPalette } from '@/composables/useCommandPalette';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { useDashShell } from '@/composables/useDashShell';
import { useMobileLayout } from '@/composables/useMobileLayout';
import { forcedAppearance } from '@/lib/workspaceTheme';
import type { WorkspaceTheme } from '@/lib/workspaceTheme';

const { menu = true, inPanel = false } = defineProps<{
    menu?: boolean;
    /** At the top of the new dashboard's panel: the top bar has the workspace, menu and search. */
    inPanel?: boolean;
}>();

const emit = defineEmits<{ menu: [] }>();

const shell = useDashShell();
const auto = useAutoCrumbs();
const palette = useCommandPalette();

const crumbs = computed(() => shell.crumbs.value ?? auto.value);

// The phone layout, under 768px: the page's name with a way back to the page above it, as a
// phone app's header has, in place of the breadcrumb trail.
const phone = useMobileLayout();
const title = computed(() => crumbs.value.at(-1)?.label ?? '');
const back = computed(
    () => crumbs.value.slice(0, -1).findLast((crumb) => !!crumb.href) ?? null,
);

// The next dashboard's header: 72px, with search and a light and dark switch on the right. The
// switch steps aside when the workspace's theme decides the mode.
const { isNext } = useDashboardDesign();
const { resolvedAppearance, updateAppearance } = useAppearance();
const page = usePage<{ workspaceTheme?: WorkspaceTheme | null }>();
const forced = computed(() =>
    forcedAppearance(page.props.workspaceTheme?.css ?? null),
);

function toggleAppearance(): void {
    updateAppearance(resolvedAppearance.value === 'dark' ? 'light' : 'dark');
}

const iconButton =
    'flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[8px] text-fg-tertiary transition-colors hover:bg-surface-hover hover:text-fg-secondary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <header
        class="flex shrink-0 items-center gap-2.5 border-b-[0.5px] border-edge bg-surface-main pr-4 font-ui"
        :class="
            inPanel
                ? 'h-12 pl-5 max-lg:pl-4 max-sm:h-auto max-sm:min-h-12 max-sm:flex-wrap max-sm:gap-y-2 max-sm:py-2'
                : isNext
                  ? 'h-[72px] pl-7 max-lg:pl-3 lg:pr-7'
                  : 'h-14 pl-5 max-lg:pl-3'
        "
    >
        <button
            v-if="menu && !inPanel"
            type="button"
            class="-ml-1 lg:hidden"
            :class="iconButton"
            :aria-label="$t('Open navigation')"
            @click="emit('menu')"
        >
            <Menu class="size-[18px]" :stroke-width="1.6" />
        </button>
        <div
            v-if="phone && inPanel && title"
            class="-ml-2 flex min-w-0 items-center gap-0.5 md:hidden"
            data-test="mobile-header"
        >
            <Link
                v-if="back?.href"
                :href="back.href"
                class="flex size-9 shrink-0 items-center justify-center rounded-full text-fg-secondary transition-colors focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring) active:bg-surface-hover"
                :aria-label="$t('Back to :page', { page: back.label })"
            >
                <ChevronLeft class="size-5" :stroke-width="1.9" />
            </Link>
            <span
                class="min-w-0 truncate font-semibold tracking-[-0.02em] text-fg-primary"
                :class="back?.href ? 'text-[17px]/6' : 'pl-2 text-[21px]/7'"
                >{{ title }}</span
            >
        </div>
        <nav
            :aria-label="$t('Breadcrumb')"
            class="flex min-w-0 items-center gap-2.5 overflow-hidden"
            :class="{ 'max-md:hidden': phone && inPanel && title }"
        >
            <WorkspaceMenu v-if="!inPanel" variant="crumb" class="shrink-0" />
            <DashBreadcrumb
                :crumbs="crumbs"
                :leading="!inPanel"
                :class="{ 'max-sm:hidden': !inPanel }"
            />
        </nav>
        <div
            id="dash-header-meta"
            class="flex min-w-0 items-center gap-2 empty:hidden max-md:hidden"
        />
        <span class="min-w-0 flex-1" />
        <div
            id="dash-header-actions"
            class="flex shrink-0 items-center gap-2 empty:hidden max-sm:min-w-0 max-sm:shrink max-sm:flex-wrap"
        />
        <template v-if="isNext && !inPanel">
            <button
                type="button"
                class="flex h-7 w-40 shrink-0 cursor-pointer items-center gap-1 rounded-[8px] bg-surface-field px-1.5 text-left transition-colors hover:bg-surface-raised focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring) max-md:hidden"
                aria-haspopup="dialog"
                data-test="header-search"
                @click="palette.show()"
            >
                <FilledIcon
                    name="search-fill"
                    :size="16"
                    class="text-fg-muted"
                />
                <span
                    class="min-w-0 flex-1 truncate text-[14px]/5 text-fg-muted"
                    >{{ $t('Search') }}</span
                >
                <kbd
                    class="shrink-0 text-[12px]/4 text-fg-faint pointer-coarse:hidden"
                    aria-hidden="true"
                    >⌘K</kbd
                >
            </button>
            <button
                v-if="!forced"
                type="button"
                :class="iconButton"
                :aria-label="
                    resolvedAppearance === 'dark'
                        ? $t('Switch to light mode')
                        : $t('Switch to dark mode')
                "
                data-test="header-appearance"
                @click="toggleAppearance"
            >
                <Sun
                    v-if="resolvedAppearance === 'dark'"
                    class="size-5 text-fg-primary"
                    :stroke-width="1.6"
                />
                <Moon
                    v-else
                    class="size-5 text-fg-primary"
                    :stroke-width="1.6"
                />
            </button>
        </template>
        <button
            v-if="!inPanel"
            type="button"
            class="md:hidden"
            :class="iconButton"
            :aria-label="$t('Search')"
            aria-haspopup="dialog"
            @click="palette.show()"
        >
            <Search class="size-4" :stroke-width="1.6" />
        </button>
    </header>
</template>
