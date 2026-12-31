<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    Check,
    ChevronDown,
    Copy,
    Download,
    ExternalLink,
    Plus,
    RefreshCw,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashCheckbox from '@/components/dash/DashCheckbox.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import ToolbarButton from '@/components/dash/ToolbarButton.vue';
import { answerError, sendJson } from '@/components/integrations/cloudflare';
import { ms, statusLook } from '@/components/monitors/monitors';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { SelectMenu } from '@/components/ui/select';
import type { SelectMenuOption } from '@/components/ui/select';
import {
    nextSortState,
    sortItems,
    tailscaleCheckNaturalDir,
    tailscaleCheckSortValue,
    tailscaleDeviceNaturalDir,
    tailscaleDeviceSortValue,
} from '@/components/websites/tableSort';
import type {
    SortState,
    TailscaleCheckSortKey,
    TailscaleDeviceSortKey,
} from '@/components/websites/tableSort';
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
    machineId: number | null;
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
const deviceSort = ref<SortState<TailscaleDeviceSortKey>>({
    key: 'lastSeen',
    dir: 'desc',
});
const checkSort = ref<SortState<TailscaleCheckSortKey>>({
    key: 'status',
    dir: 'asc',
});
const tones = {
    up: 'live',
    down: 'down',
    paused: 'stopped',
    pending: 'deploying',
} as const;
const systems = computed(() =>
    [
        ...new Set(
            props.devices.map((d) => d.os).filter((os): os is string => !!os),
        ),
    ].sort(),
);
const systemLabel = computed(() => system.value || trans('Operating system'));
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
function deviceSortDirOf(key: TailscaleDeviceSortKey) {
    return deviceSort.value.key === key ? deviceSort.value.dir : null;
}
function toggleDeviceSort(key: TailscaleDeviceSortKey) {
    deviceSort.value = nextSortState(
        deviceSort.value,
        key,
        tailscaleDeviceNaturalDir,
    );
}
const devices = computed(() =>
    sortItems(
        props.devices.filter(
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
        ),
        (device) => tailscaleDeviceSortValue(device, deviceSort.value.key),
        (device) => device.name,
        deviceSort.value.dir,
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
const sourceLabel = computed(() =>
    source.value
        ? `${source.value.name} · ${source.value.monitored}/${source.value.count}`
        : trans('Probe machine'),
);
const monitoredOnly = ref(false);
function checkSortDirOf(key: TailscaleCheckSortKey) {
    return checkSort.value.key === key ? checkSort.value.dir : null;
}
function toggleCheckSort(key: TailscaleCheckSortKey) {
    checkSort.value = nextSortState(
        checkSort.value,
        key,
        tailscaleCheckNaturalDir,
    );
}
const checks = computed(() =>
    sortItems(
        props.targets.flatMap((target) => {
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
        }),
        (row) => tailscaleCheckSortValue(row, checkSort.value.key),
        (row) => row.name,
        checkSort.value.dir,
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

const addOpen = ref(false);
const addBusy = ref(false);
const addProbeId = ref<number | null>(null);
const addDeviceId = ref<string | null>(null);
const addUrl = ref('');
const addName = ref('');
const addNameTouched = ref(false);
const addErrors = ref<{
    probe_id?: string;
    url?: string;
    name?: string;
    general?: string;
}>({});
const addProbeOptions = computed<SelectMenuOption<number>[]>(() =>
    props.sources.map((item) => ({ value: item.id, label: item.name })),
);
const unmanagedDevices = computed(() =>
    props.devices.filter(
        (d) =>
            d.machineId === null &&
            ((d.dns && d.dns.endsWith('.ts.net')) || d.ips.length > 0),
    ),
);
const addDeviceOptions = computed<SelectMenuOption<string | null>[]>(() => [
    { value: null, label: trans('Custom URL') },
    ...unmanagedDevices.value.map((d) => ({
        value: d.id,
        label: d.dns ? `${d.name} (${d.dns})` : d.name,
    })),
]);
function suggestAddName(): void {
    if (addNameTouched.value) return;
    const probeName = props.sources.find(
        (item) => item.id === addProbeId.value,
    )?.name;
    const device = unmanagedDevices.value.find(
        (item) => item.id === addDeviceId.value,
    );
    let label = device?.name ?? '';
    if (!label && addUrl.value) {
        try {
            label = new URL(addUrl.value).hostname;
        } catch {
            label = '';
        }
    }
    if (!label) {
        addName.value = '';
        return;
    }
    addName.value = Array.from(probeName ? `${probeName} · ${label}` : label)
        .slice(0, 80)
        .join('');
}
watch(addOpen, (isOpen) => {
    if (!isOpen) return;
    addErrors.value = {};
    addProbeId.value = source.value?.id ?? props.sources[0]?.id ?? null;
    addDeviceId.value = null;
    addUrl.value = '';
    addName.value = '';
    addNameTouched.value = false;
});
watch(addDeviceId, (id) => {
    const device = unmanagedDevices.value.find((item) => item.id === id);
    if (!device) return;
    addUrl.value =
        device.dns && device.dns.endsWith('.ts.net')
            ? `https://${device.dns}`
            : `http://${device.ips[0]}`;
    suggestAddName();
});
watch([addProbeId, addUrl], suggestAddName);
async function submitAdd(): Promise<void> {
    if (addBusy.value || !addProbeId.value) return;
    addBusy.value = true;
    addErrors.value = {};
    try {
        const answer = await sendJson<{ monitor: WebsiteMonitor }>(
            'POST',
            workspacePath('/monitors'),
            {
                name: Array.from(addName.value.trim()).slice(0, 80).join(''),
                type: 'http',
                url: addUrl.value.trim(),
                local: true,
                probe_id: addProbeId.value,
                interval: 300,
                timeout: 5,
                alerts: true,
            },
        );
        if (answer.ok) {
            sourceId.value = addProbeId.value;
            addOpen.value = false;
            router.reload({ only: ['targets', 'websiteMonitorSettings'] });
        } else {
            const fields = answer.data?.errors ?? {};
            addErrors.value = {
                probe_id: fields.probe_id?.[0],
                url: fields.url?.[0],
                name: fields.name?.[0],
            };
            if (
                !addErrors.value.probe_id &&
                !addErrors.value.url &&
                !addErrors.value.name
            ) {
                addErrors.value.general = answerError(
                    answer,
                    trans('Could not add monitor.'),
                );
            }
        }
    } catch {
        addErrors.value.general = trans('Could not add monitor.');
    } finally {
        addBusy.value = false;
    }
}
let timer: ReturnType<typeof setInterval>;
onMounted(() => {
    timer = setInterval(refresh, 60000);
});
onBeforeUnmount(() => clearInterval(timer));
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
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <ToolbarButton
                            icon="filter-fill"
                            :label="systemLabel"
                            :active="system !== ''"
                            menu
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        class="max-h-80 min-w-44 overflow-y-auto font-ui"
                        align="start"
                    >
                        <DropdownMenuItem @select="system = ''">
                            {{ $t('All') }}
                            <Check
                                v-if="system === ''"
                                class="ml-auto size-3.5"
                            />
                        </DropdownMenuItem>
                        <DropdownMenuSeparator v-if="systems.length" />
                        <DropdownMenuItem
                            v-for="os in systems"
                            :key="os"
                            @select="system = os"
                        >
                            <span class="capitalize">{{ os }}</span>
                            <Check
                                v-if="system === os"
                                class="ml-auto size-3.5"
                            />
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
            <DashTable v-if="devices.length" class="border-t border-edge">
                <template #head>
                    <DashTh
                        first
                        icon="machines-fill"
                        sortable
                        :sort-dir="deviceSortDirOf('name')"
                        @sort="toggleDeviceSort('name')"
                    >
                        {{ $t('Machine') }}
                    </DashTh>
                    <DashTh
                        icon="globe-fill"
                        sortable
                        :sort-dir="deviceSortDirOf('address')"
                        @sort="toggleDeviceSort('address')"
                    >
                        {{ $t('Addresses') }}
                    </DashTh>
                    <DashTh
                        icon="code-fill"
                        sortable
                        :sort-dir="deviceSortDirOf('version')"
                        @sort="toggleDeviceSort('version')"
                    >
                        {{ $t('Version') }}
                    </DashTh>
                    <DashTh
                        icon="activity-fill"
                        sortable
                        :sort-dir="deviceSortDirOf('lastSeen')"
                        class="border-r-0!"
                        @sort="toggleDeviceSort('lastSeen')"
                    >
                        {{ $t('Last seen') }}
                    </DashTh>
                </template>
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
            <div class="flex flex-wrap items-center gap-2 text-[13px]">
                <div class="flex items-center gap-2">
                    <span class="text-fg-muted">{{ $t('Probe machine') }}</span>
                    <DropdownMenu v-if="sources.length">
                        <DropdownMenuTrigger as-child>
                            <ToolbarButton
                                icon="machines-fill"
                                :label="sourceLabel"
                                active
                                menu
                            />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent
                            class="max-h-80 min-w-52 overflow-y-auto font-ui"
                            align="start"
                        >
                            <DropdownMenuItem
                                v-for="s in sources"
                                :key="s.id"
                                @select="sourceId = s.id"
                            >
                                {{ s.name }} · {{ s.monitored }}/{{ s.count }}
                                <Check
                                    v-if="source?.id === s.id"
                                    class="ml-auto size-3.5"
                                />
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
                <SearchWell
                    v-model="search"
                    class="min-w-48 grow"
                    :placeholder="$t('Search websites')"
                />
                <label
                    class="flex cursor-pointer items-center gap-2 text-fg-secondary hover:text-fg-primary"
                >
                    <DashCheckbox
                        v-model="monitoredOnly"
                        :label="$t('Monitored')"
                    />
                    <span>{{ $t('Monitored') }}</span>
                </label>
                <DashButton
                    v-if="
                        props.sources.length && websiteMonitorSettings.canCreate
                    "
                    size="sm"
                    :icon="Plus"
                    :label="$t('Add monitor')"
                    @click="addOpen = true"
                />
            </div>
            <p class="text-xs text-fg-muted">
                {{ $t('Checked across Tailscale every 5 minutes.') }}
            </p>
            <DashTable
                v-if="checks.length && source"
                class="border-t border-edge"
            >
                <template #head>
                    <DashTh
                        first
                        icon="globe-fill"
                        sortable
                        :sort-dir="checkSortDirOf('name')"
                        @sort="toggleCheckSort('name')"
                    >
                        {{ $t('Website') }}
                    </DashTh>
                    <DashTh
                        icon="machines-fill"
                        sortable
                        :sort-dir="checkSortDirOf('target')"
                        @sort="toggleCheckSort('target')"
                    >
                        {{ $t('Target') }}
                    </DashTh>
                    <DashTh
                        icon="monitors-fill"
                        sortable
                        :sort-dir="checkSortDirOf('status')"
                        @sort="toggleCheckSort('status')"
                    >
                        {{ $t('Status') }}
                    </DashTh>
                    <DashTh
                        icon="sort-fill"
                        sortable
                        :sort-dir="checkSortDirOf('response')"
                        @sort="toggleCheckSort('response')"
                    >
                        {{ $t('Response time') }}
                    </DashTh>
                    <DashTh
                        icon="history"
                        sortable
                        :sort-dir="checkSortDirOf('checked')"
                        @sort="toggleCheckSort('checked')"
                    >
                        {{ $t('Last check') }}
                    </DashTh>
                    <DashTh class="border-r-0!">{{ $t('Actions') }}</DashTh>
                </template>
                <DashTr
                    v-for="row in checks"
                    :key="
                        row.id +
                        ':' +
                        (row.machineId ?? 'tailnet') +
                        ':' +
                        row.url
                    "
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
                    <DashTd :height="64">
                        <template v-if="row.monitor">
                            <Link :href="row.monitor.href">
                                <StatusBadge
                                    :status="tones[row.monitor.status]"
                                    :label="
                                        statusLook[row.monitor.status].label
                                    "
                                />
                            </Link>
                            <span
                                v-if="row.code"
                                class="text-xs text-fg-muted tabular-nums"
                                >{{ row.code }}</span
                            >
                        </template>
                        <span v-else class="text-xs text-fg-muted">{{
                            $t('Not monitored')
                        }}</span>
                    </DashTd>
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
                    props.sources.length
                        ? $t('No matching websites.')
                        : $t(
                              'Two machines with Tailscale and a private website are required.',
                          )
                }}
            </p>
        </template>
    </WorkspacePage>
    <Dialog v-model:open="addOpen">
        <DialogContent
            class="workspace-panel ds-modal max-h-[90dvh] gap-0 overflow-y-auto p-0 font-ui text-foreground sm:max-w-lg"
        >
            <form class="flex flex-col" @submit.prevent="submitAdd">
                <div class="flex flex-col gap-1 px-5 pt-5">
                    <DialogTitle class="text-base/6 font-semibold">
                        {{ $t('Add monitor') }}
                    </DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                    >
                        {{ $t('Checked across Tailscale every 5 minutes.') }}
                    </DialogDescription>
                </div>
                <div class="flex flex-col gap-4 p-5">
                    <div class="flex flex-col gap-1.5">
                        <label
                            for="tailscale-probe"
                            class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                            >{{ $t('Probe machine') }}</label
                        >
                        <SelectMenu
                            id="tailscale-probe"
                            v-model="addProbeId"
                            :options="addProbeOptions"
                            class="ds-raised-button h-9 text-[13px]"
                        />
                        <InputError :message="addErrors.probe_id" />
                    </div>
                    <div
                        v-if="unmanagedDevices.length"
                        class="flex flex-col gap-1.5"
                    >
                        <label
                            for="tailscale-device"
                            class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                            >{{ $t('Tailscale device') }}</label
                        >
                        <SelectMenu
                            id="tailscale-device"
                            v-model="addDeviceId"
                            :options="addDeviceOptions"
                            class="ds-raised-button h-9 text-[13px]"
                        />
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label
                            for="tailscale-url"
                            class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                            >{{ $t('URL') }}</label
                        >
                        <Input
                            id="tailscale-url"
                            v-model="addUrl"
                            type="url"
                            inputmode="url"
                            placeholder="https://homeassistant.tail123456.ts.net"
                            autocomplete="off"
                            spellcheck="false"
                            class="font-ui-mono text-[13px]"
                            required
                        />
                        <InputError :message="addErrors.url" />
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label
                            for="tailscale-name"
                            class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                            >{{ $t('Name') }}</label
                        >
                        <Input
                            id="tailscale-name"
                            v-model="addName"
                            maxlength="80"
                            placeholder="Home Assistant"
                            autocomplete="off"
                            required
                            @input="addNameTouched = true"
                        />
                        <InputError :message="addErrors.name" />
                    </div>
                    <InputError :message="addErrors.general" />
                </div>
                <div
                    class="flex items-center justify-end gap-2 border-t border-(--ds-border) px-4 py-3"
                >
                    <DashButton
                        :label="$t('Cancel')"
                        @click="addOpen = false"
                    />
                    <DashButton
                        type="submit"
                        variant="primary"
                        :loading="addBusy"
                        :label="addBusy ? $t('Saving…') : $t('Add monitor')"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
