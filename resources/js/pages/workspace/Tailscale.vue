<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    Check,
    ChevronDown,
    Copy,
    Download,
    ExternalLink,
    RefreshCw,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import { ms, statusLook } from '@/components/monitors/monitors';
import WebsiteMonitorAction from '@/components/websites/WebsiteMonitorAction.vue';
import type {
    Website,
    WebsiteMonitor,
    WebsiteMonitorSettings,
} from '@/components/websites/websites';
import WorkspacePage from '@/components/workspace/WorkspacePage.vue';
import { workspacePath } from '@/lib/workspaceRoute';

type Device = {
    id: string;
    name: string;
    machineId: number | null;
    owner: string | null;
    dns: string | null;
    ips: string[];
    subnets: string[];
    os: string | null;
    version: string | null;
    online: boolean;
    lastSeen: string | null;
    reportedAt: number;
};
type Probe = {
    id: number;
    monitor: WebsiteMonitor | null;
    code: number | null;
    checked: string | null;
};
type Target = Omit<Website, 'monitor'> & {
    name: string;
    machineId: number;
    machineName: string;
    probes: Probe[];
};
const props = defineProps<{
    devices: Device[];
    sources: { id: number; name: string }[];
    targets: Target[];
    websiteMonitorSettings: WebsiteMonitorSettings;
}>();
const tab = ref<'devices' | 'checks'>(
    usePage().url.includes('tab=checks') ? 'checks' : 'devices',
);
const tabs = computed(() => [
    {
        value: 'devices' as const,
        label: trans('Devices'),
        count: props.devices.length,
    },
    {
        value: 'checks' as const,
        label: trans('Cross-node monitoring'),
        count: props.targets.reduce(
            (n, t) => n + t.probes.filter((p) => p.monitor).length,
            0,
        ),
    },
]);
const query = ref('');
const search = ref('');
const status = ref<'all' | 'online' | 'offline'>('all');
const system = ref('');
const systems = computed(() =>
    [
        ...new Set(
            props.devices.map((d) => d.os).filter((os): os is string => !!os),
        ),
    ].sort(),
);
const online = computed(() => props.devices.filter((d) => d.online).length);
const filters = computed(() => [
    { value: 'all' as const, label: trans('All'), count: props.devices.length },
    {
        value: 'online' as const,
        label: trans('Connected'),
        count: online.value,
    },
    {
        value: 'offline' as const,
        label: trans('Offline'),
        count: props.devices.length - online.value,
    },
]);
const devices = computed(() =>
    props.devices
        .filter(
            (d) =>
                (!system.value || d.os === system.value) &&
                (status.value === 'all' ||
                    d.online === (status.value === 'online')) &&
                [
                    d.name,
                    d.dns,
                    d.owner,
                    d.version,
                    d.os,
                    ...d.ips,
                    ...d.subnets,
                ]
                    .join(' ')
                    .toLowerCase()
                    .includes(query.value.trim().toLowerCase()),
        )
        .sort(
            (a, b) =>
                Number(b.online) - Number(a.online) ||
                a.name.localeCompare(b.name),
        ),
);
const sourceId = ref<number>();
const sources = computed(() =>
    props.sources
        .map((source) => {
            const routes = props.targets.filter((t) =>
                t.probes.some((p) => p.id === source.id),
            );
            const monitored = routes.filter((t) =>
                t.probes.some((p) => p.id === source.id && p.monitor),
            ).length;
            return { ...source, count: routes.length, monitored };
        })
        .filter((s) => s.count)
        .sort((a, b) => b.monitored - a.monitored || b.count - a.count),
);
const source = computed(
    () =>
        sources.value.find((s) => s.id === sourceId.value) ?? sources.value[0],
);
const monitoredOnly = ref(false);
const checks = computed(() =>
    props.targets
        .flatMap((target) => {
            const probe = target.probes.find((p) => p.id === source.value?.id);
            if (!probe || (monitoredOnly.value && !probe.monitor)) return [];
            if (
                ![target.name, target.machineName, target.url]
                    .join(' ')
                    .toLowerCase()
                    .includes(search.value.trim().toLowerCase())
            )
                return [];
            return [{ ...target, ...probe }];
        })
        .sort(
            (a, b) =>
                Number(!!b.monitor) - Number(!!a.monitor) ||
                a.name.localeCompare(b.name),
        ),
);
const refreshed = computed(() =>
    Math.max(0, ...props.devices.map((device) => device.reportedAt)),
);
const date = (value: string | number) =>
    new Date(value).toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
const addresses = (device: Device) =>
    [...device.ips, device.dns, ...device.subnets].filter(
        (item): item is string => !!item,
    );
const copied = ref('');
async function copy(value: string) {
    try {
        await navigator.clipboard.writeText(value);
        copied.value = value;
    } catch {
        window.prompt(trans('Copy'), value);
    }
}
function download() {
    const rows = devices.value.map((d) => [
        d.name,
        d.owner,
        d.ips.join(' '),
        d.dns,
        d.os,
        d.version,
        d.online ? trans('Connected') : d.lastSeen,
        d.subnets.join(' '),
    ]);
    rows.unshift([
        trans('Machine'),
        trans('Owner'),
        trans('Addresses'),
        'DNS',
        trans('Operating system'),
        trans('Version'),
        trans('Last seen'),
        trans('Subnets'),
    ]);
    const csv = rows
        .map((row) =>
            row
                .map((value) => {
                    const cell = (value ?? '').replace(/^\s*[=+@-]/, "'$&");
                    return '"' + cell.replaceAll('"', '""') + '"';
                })
                .join(','),
        )
        .join('\r\n');
    const link = document.createElement('a');
    link.href = URL.createObjectURL(
        new Blob(['\uFEFF', csv], { type: 'text/csv;charset=utf-8' }),
    );
    link.download = 'tailscale.csv';
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
}
const refreshing = ref(false);
function refresh() {
    if (refreshing.value || document.hidden) return;
    refreshing.value = true;
    router.reload({
        only: ['devices', 'sources', 'targets', 'websiteMonitorSettings'],
        onFinish: () => {
            refreshing.value = false;
        },
    });
}
let timer: ReturnType<typeof setInterval>;
onMounted(() => {
    timer = setInterval(refresh, 60000);
});
onBeforeUnmount(() => clearInterval(timer));
const selectClass =
    'h-8 rounded-lg border border-edge-field bg-surface-well px-2 text-[13px] text-fg-secondary';
</script>

<template>
    <Head title="Tailscale" />
    <WorkspacePage title="Tailscale" toolbar>
        <template #tabs
            ><FilterPills v-model="tab" :options="tabs" label="Tailscale"
        /></template>
        <template #actions>
            <span v-if="refreshed" class="text-xs text-fg-muted"
                >{{ $t('Last report') }} · {{ date(refreshed * 1000) }}</span
            >
            <DashButton
                :icon="RefreshCw"
                :loading="refreshing"
                :aria-label="$t('Refresh')"
                :title="$t('Refresh')"
                @click="refresh"
            />
            <DashButton
                v-if="tab === 'devices'"
                :icon="Download"
                :aria-label="$t('Download CSV')"
                :title="$t('Download CSV')"
                :disabled="!devices.length"
                @click="download"
            />
            <DashButton
                variant="primary"
                external
                href="https://login.tailscale.com/admin/machines"
                :icon="ExternalLink"
                :label="$t('Manage devices')"
            />
        </template>
        <template v-if="tab === 'devices'">
            <div class="flex flex-wrap items-center gap-2">
                <SearchWell
                    v-model="query"
                    class="min-w-48 grow"
                    :placeholder="
                        $t('Search by device, account, address or version')
                    "
                />
                <FilterPills
                    v-model="status"
                    :options="filters"
                    :label="$t('Status')"
                />
                <select
                    v-model="system"
                    :class="selectClass"
                    :aria-label="$t('Operating system')"
                >
                    <option value="">{{ $t('Operating system') }}</option>
                    <option v-for="os in systems" :key="os" :value="os">
                        {{ os }}
                    </option>
                </select>
            </div>
            <DashTable v-if="devices.length">
                <template #head
                    ><DashTh first>{{ $t('Machine') }}</DashTh
                    ><DashTh>{{ $t('Addresses') }}</DashTh
                    ><DashTh>{{ $t('Version') }}</DashTh
                    ><DashTh>{{ $t('Last seen') }}</DashTh></template
                >
                <DashTr v-for="device in devices" :key="device.id">
                    <DashTd first :height="74">
                        <div class="flex flex-col gap-0.5">
                            <div
                                class="flex items-center gap-2 font-semibold text-fg-primary"
                            >
                                <Link
                                    v-if="device.machineId"
                                    :href="
                                        workspacePath(
                                            '/machines/' + device.machineId,
                                        )
                                    "
                                    class="hover:underline"
                                    >{{ device.name }}</Link
                                >
                                <span v-else>{{ device.name }}</span>
                                <span
                                    v-if="device.subnets.length"
                                    class="rounded bg-blue-500/15 px-1.5 text-[11px] font-medium text-blue-500"
                                    :title="device.subnets.join(', ')"
                                    >{{ $t('Subnets') }}</span
                                >
                            </div>
                            <span class="text-xs text-fg-muted">{{
                                device.owner
                            }}</span>
                        </div>
                    </DashTd>
                    <DashTd :height="74">
                        <PopoverRoot
                            v-if="device.ips.length"
                            @update:open="copied = ''"
                        >
                            <PopoverTrigger
                                class="flex items-center gap-1.5 font-ui-mono tabular-nums hover:text-fg-primary"
                                >{{ device.ips[0]
                                }}<ChevronDown class="size-3.5"
                            /></PopoverTrigger>
                            <PopoverPortal
                                ><PopoverContent
                                    align="start"
                                    :side-offset="6"
                                    :collision-padding="12"
                                    class="workspace-panel ds-modal z-50 max-h-72 max-w-[calc(100vw-1.5rem)] overflow-y-auto p-1.5"
                                >
                                    <button
                                        v-for="value in addresses(device)"
                                        :key="value"
                                        type="button"
                                        class="flex w-full items-center justify-between gap-3 rounded-md px-3 py-2 text-left font-ui-mono text-xs break-all hover:bg-surface-hover"
                                        :title="$t('Copy')"
                                        @click="copy(value)"
                                    >
                                        {{ value
                                        }}<Check
                                            v-if="copied === value"
                                            class="size-4 shrink-0 text-status-live"
                                        /><Copy
                                            v-else
                                            class="size-4 shrink-0 text-fg-muted"
                                        />
                                    </button> </PopoverContent
                            ></PopoverPortal>
                        </PopoverRoot>
                        <span v-else>{{ $t('Unknown') }}</span>
                    </DashTd>
                    <DashTd :height="74"
                        ><div class="flex flex-col gap-0.5">
                            <span class="tabular-nums">{{
                                device.version || $t('Unknown')
                            }}</span
                            ><span class="text-xs text-fg-muted capitalize">{{
                                device.os
                            }}</span>
                        </div></DashTd
                    >
                    <DashTd :height="74">
                        <span
                            class="size-2 rounded-full"
                            :class="
                                device.online
                                    ? 'bg-(--ds-green)'
                                    : 'bg-(--ds-text-faint)'
                            "
                        ></span>
                        <span :title="device.lastSeen || undefined">{{
                            device.online
                                ? $t('Connected')
                                : device.lastSeen
                                  ? date(device.lastSeen)
                                  : $t('Offline')
                        }}</span>
                    </DashTd>
                </DashTr>
            </DashTable>
            <p v-else class="py-12 text-center text-sm text-fg-muted">
                {{
                    props.devices.length
                        ? $t('No machines match your filters.')
                        : $t('Waiting for a Tailscale report.')
                }}
            </p>
        </template>
        <template v-else>
            <div class="flex flex-wrap items-center gap-3 text-[13px]">
                <label class="flex items-center gap-2"
                    >{{ $t('Probe machine') }}
                    <select
                        :value="source?.id"
                        :class="selectClass"
                        @change="
                            sourceId = Number(
                                ($event.target as HTMLSelectElement).value,
                            )
                        "
                    >
                        <option v-for="s in sources" :key="s.id" :value="s.id">
                            {{ s.name }} · {{ s.monitored }}/{{ s.count }}
                        </option>
                    </select>
                </label>
                <SearchWell
                    v-model="search"
                    class="grow"
                    :placeholder="$t('Search websites')"
                />
                <label class="flex items-center gap-2"
                    ><input v-model="monitoredOnly" type="checkbox" />{{
                        $t('Monitored')
                    }}</label
                >
            </div>
            <p class="text-xs text-fg-muted">
                {{ $t('Checked across Tailscale every 5 minutes.') }}
            </p>
            <DashTable v-if="checks.length && source">
                <template #head
                    ><DashTh first>{{ $t('Website') }}</DashTh
                    ><DashTh>{{ $t('Target') }}</DashTh
                    ><DashTh>{{ $t('Status') }}</DashTh
                    ><DashTh>{{ $t('Response time') }}</DashTh
                    ><DashTh>{{ $t('Last check') }}</DashTh
                    ><DashTh>{{ $t('Actions') }}</DashTh></template
                >
                <DashTr
                    v-for="row in checks"
                    :key="row.id + ':' + row.machineId + ':' + row.url"
                >
                    <DashTd first :height="64"
                        ><div class="flex min-w-0 flex-col gap-0.5">
                            <span class="font-medium text-fg-primary">{{
                                row.name
                            }}</span
                            ><a
                                :title="row.url"
                                :href="row.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="max-w-[min(58vw,23rem)] truncate text-xs text-fg-muted hover:underline"
                                >{{ row.url }}</a
                            >
                        </div></DashTd
                    >
                    <DashTd :height="64">{{ row.machineName }}</DashTd>
                    <DashTd :height="64"
                        ><Link
                            v-if="row.monitor"
                            :href="row.monitor.href"
                            :class="statusLook[row.monitor.status].text"
                            >{{ statusLook[row.monitor.status].label }}
                            {{ row.code }}</Link
                        ><span v-else class="text-fg-muted">{{
                            $t('Not monitored')
                        }}</span></DashTd
                    >
                    <DashTd :height="64">{{
                        ms(row.monitor?.lastResponseMs)
                    }}</DashTd>
                    <DashTd :height="64">{{
                        row.checked ? date(row.checked) : '—'
                    }}</DashTd>
                    <DashTd :height="64"
                        ><WebsiteMonitorAction
                            action-only
                            :website="row"
                            :machine-id="row.machineId"
                            :service-name="
                                source.name +
                                ' → ' +
                                row.machineName +
                                ' · ' +
                                row.name
                            "
                            :probe-id="row.id"
                            :settings="websiteMonitorSettings"
                    /></DashTd>
                </DashTr>
            </DashTable>
            <p v-else class="py-12 text-center text-sm text-fg-muted">
                {{
                    sources.length
                        ? $t('No matching websites.')
                        : $t(
                              'Two machines with Tailscale and a private website are required.',
                          )
                }}
            </p>
        </template>
    </WorkspacePage>
</template>
