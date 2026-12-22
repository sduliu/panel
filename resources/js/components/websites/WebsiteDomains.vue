<script setup lang="ts">
import { ChevronDown, Pencil } from '@lucide/vue';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashCheckbox from '@/components/dash/DashCheckbox.vue';
import WebsiteMonitorAction from './WebsiteMonitorAction.vue';
import { canAddMonitor, websiteKey } from './websites';
import type { WebsiteMonitorSettings, WebsiteRow } from './websites';

const props = defineProps<{
    groupKey: string;
    websites: WebsiteRow[];
    settings: WebsiteMonitorSettings;
    canManage: boolean;
    running: boolean;
}>();
const active = defineModel<string | null>('active', { required: true });
const selected = defineModel<string[]>('selected', { required: true });
const emit = defineEmits<{ edit: [website: WebsiteRow] }>();
const open = computed(() => active.value === props.groupKey);
const pinned = ref(false);
let timer: ReturnType<typeof setTimeout>;

function setOpen(value: boolean) {
    clearTimeout(timer);
    if (value) {
        pinned.value = true;
        active.value = props.groupKey;
    } else if (open.value) {
        active.value = null;
    }
}

function hover(event: PointerEvent) {
    if (event.pointerType !== 'mouse') return;
    clearTimeout(timer);
    if (!open.value) {
        timer = setTimeout(() => {
            active.value = props.groupKey;
        }, 120);
    }
}

function leave(event: PointerEvent) {
    if (event.pointerType !== 'mouse') return;
    clearTimeout(timer);
    if (!pinned.value) timer = setTimeout(() => setOpen(false), 220);
}

function pinPreview(event: MouseEvent) {
    if (open.value && !pinned.value) {
        event.stopImmediatePropagation();
        pinned.value = true;
    }
}

function edit(website: WebsiteRow) {
    setOpen(false);
    emit('edit', website);
}

function toggleItem(key: string, checked: boolean) {
    selected.value = checked
        ? [...new Set([...selected.value, key])]
        : selected.value.filter((item) => item !== key);
}

watch(open, (value) => {
    if (!value) pinned.value = false;
});
onBeforeUnmount(() => setOpen(false));
</script>

<template>
    <PopoverRoot :open="open" @update:open="setOpen">
        <PopoverTrigger
            class="inline-flex shrink-0 items-center gap-1 rounded-md border border-edge px-1.5 py-1 text-xs text-fg-secondary hover:bg-surface-well data-[state=open]:bg-surface-well"
            @pointerenter="hover"
            @pointerleave="leave"
            @click.capture="pinPreview"
        >
            {{ $t(':count addresses', { count: String(websites.length) }) }}
            <ChevronDown class="size-3.5" :class="{ 'rotate-180': open }" />
        </PopoverTrigger>
        <PopoverPortal>
            <PopoverContent
                side="top"
                align="start"
                :collision-padding="12"
                :side-offset="7"
                hide-when-detached
                :aria-label="websites[0].name + ' · ' + $t('Addresses')"
                class="workspace-panel ds-modal z-50 max-h-[min(24rem,var(--reka-popover-content-available-height))] w-[min(32rem,calc(100vw-1.5rem))] overflow-y-auto overscroll-contain p-1.5 font-ui text-[13px] text-fg-primary"
                @open-auto-focus="!pinned && $event.preventDefault()"
                @close-auto-focus="!pinned && $event.preventDefault()"
                @pointerenter="hover"
                @pointerleave="leave"
            >
                <ul class="divide-y divide-edge">
                    <li
                        v-for="item in websites"
                        :key="websiteKey(item)"
                        class="flex items-center gap-2 rounded-md px-2 py-2.5 hover:bg-surface-hover"
                    >
                        <DashCheckbox
                            v-if="settings.canCreate"
                            :model-value="selected.includes(websiteKey(item))"
                            :label="$t('Select :name', { name: item.url })"
                            :disabled="running || !canAddMonitor(item)"
                            @update:model-value="
                                toggleItem(websiteKey(item), $event)
                            "
                        />
                        <div class="min-w-0 flex-1">
                            <a
                                :href="item.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-medium break-all hover:underline"
                                >{{ item.url }} ↗</a
                            >
                            <div class="text-xs text-fg-muted">
                                {{
                                    item.canMonitor
                                        ? $t('Public website')
                                        : $t('Private website')
                                }}
                                <template v-if="item.via === 'tailscale'">
                                    · Tailscale Serve</template
                                >
                                <template v-else-if="item.via === 'docker'">
                                    · Docker</template
                                >
                                <template v-else-if="item.via === 'cloudflare'">
                                    · Cloudflare Tunnel</template
                                >
                                <template
                                    v-if="
                                        !item.monitor &&
                                        settings.canCreate &&
                                        canAddMonitor(item)
                                    "
                                >
                                    · {{ $t('Not monitored') }}</template
                                >
                            </div>
                            <div
                                v-if="item.customName || item.note"
                                class="text-xs break-words text-fg-muted"
                            >
                                {{
                                    [item.customName, item.note]
                                        .filter(Boolean)
                                        .join(' · ')
                                }}
                            </div>
                        </div>
                        <div class="flex shrink-0 flex-col items-end gap-0.5">
                            <WebsiteMonitorAction
                                :website="item"
                                :service-name="item.name"
                                :machine-id="item.machineId"
                                :settings="settings"
                                :disabled="running"
                            />
                            <span
                                v-if="
                                    item.monitor?.lastResponseMs != null &&
                                    !item.monitor.paused
                                "
                                class="text-xs text-fg-muted tabular-nums"
                            >
                                {{ item.monitor.lastResponseMs }} ms
                            </span>
                        </div>
                        <DashButton
                            v-if="canManage"
                            size="sm"
                            :icon="Pencil"
                            :aria-label="$t('Edit website') + ' ' + item.host"
                            :disabled="running"
                            @click="edit(item)"
                        />
                    </li>
                </ul>
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
