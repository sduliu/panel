<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Plus, Pencil, Network } from '@lucide/vue';
import { workspacePath } from '@/lib/workspaceRoute';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import { answerError } from '@/components/integrations/cloudflare';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import { statusLook } from '@/components/monitors/monitors';
import type { MonitorStatus } from '@/components/monitors/monitors';
import WebsiteMonitorAction from '@/components/websites/WebsiteMonitorAction.vue';
import WebsiteEditor from '@/components/websites/WebsiteEditor.vue';
import WebsiteDomains from '@/components/websites/WebsiteDomains.vue';
import WebsiteIcon from '@/components/websites/WebsiteIcon.vue';
import {
    addWebsiteMonitor,
    canAddMonitor,
    groupWebsites,
    websiteKey as keyOf,
} from '@/components/websites/websites';
import type {
    WebsiteMachine,
    WebsiteMonitorSettings,
    WebsiteRow,
} from '@/components/websites/websites';
import WorkspacePage from '@/components/workspace/WorkspacePage.vue';

const props = defineProps<{
    websites: WebsiteRow[];
    machines: WebsiteMachine[];
    canManage: boolean;
    tailscale: boolean;
    websiteMonitorSettings: WebsiteMonitorSettings;
}>();
const query = ref('');
const machine = ref<number | 'all'>('all');
const source = ref<'all' | WebsiteRow['source']>('all');
const status = ref<MonitorStatus | 'none' | 'all'>('all');
const sources = computed(() => [
    { value: 'all' as const, label: trans('All sources') },
    { value: 'discovered' as const, label: trans('Discovered') },
    { value: 'manual' as const, label: trans('Manual') },
]);
const editing = ref<WebsiteRow | null>();
const summary = computed(() => {
    const monitored = props.websites.filter((row) => row.monitor);
    return [
        {
            label: trans('Online machines'),
            value:
                props.machines.filter((item) => item.online).length +
                '/' +
                props.machines.length,
        },
        { label: trans('Sites'), value: groupWebsites(props.websites).size },
        { label: trans('Addresses'), value: props.websites.length },
        { label: trans('Monitored'), value: monitored.length },
        {
            label: trans('Up'),
            value: monitored.filter((row) => row.monitor?.status === 'up')
                .length,
            color: statusLook.up.text,
        },
        {
            label: trans('Down'),
            value: monitored.filter((row) => row.monitor?.status === 'down')
                .length,
            color: statusLook.down.text,
        },
        {
            label: trans('Not monitored'),
            value: props.websites.length - monitored.length,
        },
    ];
});
const rows = computed(() => {
    const search = query.value.trim().toLowerCase();
    return props.websites.filter(
        (row) =>
            (machine.value === 'all' || machine.value === row.machineId) &&
            (source.value === 'all' || source.value === row.source) &&
            (status.value === 'all' ||
                status.value === (row.monitor?.status ?? 'none')) &&
            [
                row.url,
                row.name,
                row.note,
                row.serviceName,
                row.machineName,
            ].some((value) => value?.toLowerCase().includes(search)),
    );
});

const selected = ref<string[]>([]);
const running = ref(false);
let iconRefresh: ReturnType<typeof setTimeout>;
let refreshAttempts = 0;
watch(
    () => props.websites,
    (websites) => {
        clearTimeout(iconRefresh);
        if (!websites.some((website) => website.iconPending)) {
            refreshAttempts = 0;
            return;
        }
        if (refreshAttempts >= 4) return;
        iconRefresh = setTimeout(() => {
            if (!running.value) router.reload({ only: ['websites'] });
        }, 3000 * ++refreshAttempts);
    },
    { immediate: true },
);
onBeforeUnmount(() => clearTimeout(iconRefresh));
const progress = ref('');
const failures = ref<string[]>([]);
const skipped = ref(0);
const activeGroup = ref<string | null>(null);
const statuses: MonitorStatus[] = ['down', 'up', 'pending', 'paused'];
const tones = {
    up: 'live',
    down: 'down',
    paused: 'stopped',
    pending: 'deploying',
} as const;
const visibleRows = computed(() =>
    Array.from(groupWebsites(rows.value), ([key, group]) => {
        const candidates = group.filter(canAddMonitor).map(keyOf);
        const picked = candidates.filter((id) =>
            selected.value.includes(id),
        ).length;
        const counts = statuses
            .map((state) => ({
                state,
                count: group.filter((item) => item.monitor?.status === state)
                    .length,
            }))
            .filter(({ count }) => count > 0);
        return {
            key,
            group,
            row: group[0],
            candidates,
            picked,
            counts,
            monitored: group.filter((item) => item.monitor).length,
            publicCount: group.filter((item) => item.canMonitor).length,
        };
    }),
);
const eligible = computed(() => rows.value.filter(canAddMonitor));
function toggleGroup(candidates: string[], checked: boolean) {
    selected.value = checked
        ? [...new Set([...selected.value, ...candidates])]
        : selected.value.filter((id) => !candidates.includes(id));
}
const chosen = computed(() =>
    eligible.value.filter((row) => selected.value.includes(keyOf(row))),
);
const allSelected = computed(
    () =>
        chosen.value.length > 0 &&
        chosen.value.length === eligible.value.length,
);
watch(eligible, () => {
    selected.value = chosen.value.map(keyOf);
});

function toggleAll() {
    selected.value = allSelected.value ? [] : eligible.value.map(keyOf);
}

async function monitorSelected() {
    if (
        running.value ||
        !props.websiteMonitorSettings.canCreate ||
        !chosen.value.length
    )
        return;
    const batch = chosen.value;
    running.value = true;
    failures.value = [];
    skipped.value = 0;
    const fallback = trans('Could not add monitor.');
    let completed = 0;
    for (const row of batch) {
        progress.value = completed + 1 + ' / ' + batch.length;
        const target = row.machineName + ' · ' + row.url + ' · ';
        try {
            const answer = await addWebsiteMonitor(
                row,
                row.name,
                row.machineId,
                props.websiteMonitorSettings.interval,
            );
            if (!answer.ok || !answer.data.monitor) {
                failures.value.push(target + answerError(answer, fallback));
                if ([403, 419, 429].includes(answer.status)) {
                    skipped.value = batch.length - completed - 1;
                    break;
                }
                continue;
            }
            selected.value = selected.value.filter((key) => key !== keyOf(row));
        } catch {
            failures.value.push(target + fallback);
        } finally {
            completed++;
        }
    }
    router.reload({
        only: ['websites', 'websiteMonitorSettings'],
        onFinish: () => {
            running.value = false;
        },
    });
}
</script>

<template>
    <Head :title="$t('Website directory')" />
    <WorkspacePage :title="$t('Website directory')" toolbar>
        <template v-if="canManage && machines.length" #actions>
            <DashButton
                v-if="tailscale"
                :icon="Network"
                :label="$t('Cross-node monitoring')"
                :href="workspacePath('/tailscale') + '?tab=checks'"
            />
            <DashButton
                variant="primary"
                :icon="Plus"
                :label="$t('Add website')"
                :disabled="running"
                @click="editing = null"
            />
        </template>
        <dl
            class="grid grid-cols-4 gap-y-4 rounded-xl border border-edge py-4 @min-[800px]:grid-cols-7"
        >
            <div
                v-for="item in summary"
                :key="item.label"
                class="border-r border-edge px-2 last:border-0 sm:px-4"
            >
                <dt class="text-xs text-fg-muted">{{ item.label }}</dt>
                <dd
                    class="mt-1 text-xl font-semibold tabular-nums"
                    :class="item.color"
                >
                    {{ item.value }}
                </dd>
            </div>
        </dl>
        <div class="flex flex-wrap items-center gap-2">
            <SearchWell v-model="query" :placeholder="$t('Search websites')" />
            <FilterPills
                v-model="source"
                :options="sources"
                :label="$t('Source')"
            />
            <select
                v-model="machine"
                :aria-label="$t('Machine')"
                class="h-8 rounded-lg border border-edge-field bg-surface-well px-2 text-sm"
            >
                <option value="all">{{ $t('All machines') }}</option>
                <option v-for="{ id, name } in machines" :key="id" :value="id">
                    {{ name }}
                </option>
            </select>
            <select
                v-model="status"
                :aria-label="$t('Monitor status')"
                class="h-8 rounded-lg border border-edge-field bg-surface-well px-2 text-sm"
            >
                <option value="all">{{ $t('All statuses') }}</option>
                <option
                    v-for="(look, value) in statusLook"
                    :key="value"
                    :value="value"
                >
                    {{ look.label }}
                </option>
                <option value="none">{{ $t('Not monitored') }}</option>
            </select>
            <label
                v-if="websiteMonitorSettings.canCreate && eligible.length"
                class="flex items-center gap-2 text-sm sm:hidden"
            >
                <input
                    type="checkbox"
                    class="size-4"
                    :checked="allSelected"
                    :indeterminate="chosen.length > 0 && !allSelected"
                    :disabled="running"
                    @change="toggleAll"
                />
                {{ $t('Select all') }}
            </label>
            <div
                v-if="chosen.length || running"
                class="ml-auto flex items-center gap-2 text-sm"
                aria-live="polite"
            >
                <span>{{
                    running
                        ? progress
                        : $t(':count selected', {
                              count: String(chosen.length),
                          })
                }}</span>
                <DashButton
                    :label="$t('Monitor selected websites')"
                    :loading="running"
                    :disabled="!websiteMonitorSettings.canCreate"
                    @click="monitorSelected"
                />
                <DashButton
                    v-if="!running"
                    :label="$t('Cancel')"
                    @click="selected = []"
                />
            </div>
        </div>
        <div
            v-if="failures.length"
            class="flex items-start justify-between gap-4 text-sm text-status-down"
            role="alert"
        >
            <ul class="min-w-0 break-all">
                <li v-for="(message, index) in failures" :key="index">
                    {{ message }}
                </li>
                <li v-if="skipped">{{ $t('Skipped') }} · {{ skipped }}</li>
            </ul>
            <DashButton size="sm" :label="$t('Close')" @click="failures = []" />
        </div>
        <DashTable class="border-t border-edge">
            <template #head>
                <DashTh first>
                    <template v-if="websiteMonitorSettings.canCreate" #lead>
                        <input
                            type="checkbox"
                            class="size-4"
                            :aria-label="$t('Select all')"
                            :checked="allSelected"
                            :indeterminate="chosen.length > 0 && !allSelected"
                            :disabled="running || !eligible.length"
                            @change="toggleAll"
                        />
                    </template>
                    {{ $t('Name') }}
                </DashTh>
                <DashTh>{{ $t('Machine') }}</DashTh>
                <DashTh>{{ $t('Website') }}</DashTh>
                <DashTh>{{ $t('Source') }}</DashTh>
                <DashTh>{{ $t('Monitor status') }}</DashTh>
                <DashTh v-if="canManage" :width="156">{{
                    $t('Actions')
                }}</DashTh>
            </template>
            <DashTr
                v-for="{
                    key,
                    group,
                    row,
                    monitored,
                    counts,
                    publicCount,
                    candidates,
                    picked,
                } in visibleRows"
                :key="key"
                :selected="group.some((item) => selected.includes(keyOf(item)))"
            >
                <DashTd first :height="56">
                    <template v-if="websiteMonitorSettings.canCreate" #lead>
                        <input
                            type="checkbox"
                            class="size-4"
                            :aria-label="$t('Select :name', { name: row.url })"
                            :checked="
                                picked > 0 && picked === candidates.length
                            "
                            :indeterminate="
                                picked > 0 && picked < candidates.length
                            "
                            :disabled="running || !candidates.length"
                            @change="
                                toggleGroup(
                                    candidates,
                                    picked !== candidates.length,
                                )
                            "
                        />
                    </template>
                    <WebsiteIcon
                        :website="group.find((item) => item.iconUrl) ?? row"
                    />
                    <div class="flex max-w-52 min-w-0 flex-col">
                        <Link
                            v-if="row.serviceHref"
                            :href="row.serviceHref"
                            :title="row.serviceName ?? row.name"
                            class="truncate font-medium text-fg-primary hover:underline"
                            >{{ row.name }}</Link
                        >
                        <span
                            v-else
                            class="truncate font-medium text-fg-primary"
                            >{{ row.name }}</span
                        >
                        <span
                            v-if="row.note"
                            class="truncate text-xs text-fg-muted"
                            :title="row.note"
                            >{{ row.note }}</span
                        >
                    </div>
                    <WebsiteDomains
                        v-if="group.length > 1"
                        v-model:active="activeGroup"
                        v-model:selected="selected"
                        :group-key="key"
                        :websites="group"
                        :settings="websiteMonitorSettings"
                        :can-manage="canManage"
                        :running="running"
                        @edit="editing = $event"
                    />
                </DashTd>
                <DashTd>{{ row.machineName }}</DashTd>
                <DashTd>
                    <a
                        :href="row.url"
                        :title="row.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="max-w-80 truncate text-fg-primary underline decoration-fg-faint underline-offset-4 hover:decoration-current"
                        >{{ row.url }} ↗</a
                    >
                </DashTd>
                <DashTd>
                    <div
                        v-if="group.length > 1"
                        class="flex gap-1 text-xs tabular-nums"
                    >
                        <span v-if="publicCount"
                            >{{ publicCount }} {{ $t('Public website') }}</span
                        >
                        <span
                            v-if="publicCount && publicCount < group.length"
                            class="text-fg-muted"
                            >·</span
                        >
                        <span v-if="publicCount < group.length"
                            >{{ group.length - publicCount }}
                            {{ $t('Private website') }}</span
                        >
                        <span v-if="row.isApi"> · API</span>
                    </div>
                    <div v-else class="flex flex-col items-start gap-0.5">
                        <span v-if="row.via === 'cloudflare'"
                            >Cloudflare Tunnel</span
                        >
                        <span v-else-if="row.via === 'tailscale'"
                            >Tailscale Serve</span
                        >
                        <span v-else-if="row.via === 'docker'">Docker</span>
                        <span v-else>{{
                            row.source === 'manual'
                                ? $t('Manual')
                                : $t('Discovered')
                        }}</span>
                        <span class="text-xs text-fg-muted">
                            {{
                                row.canMonitor
                                    ? $t('Public website')
                                    : $t('Private website')
                            }}
                            <template v-if="row.isApi">
                                · {{ $t('API') }}</template
                            >
                        </span>
                    </div>
                </DashTd>
                <DashTd>
                    <span v-if="!monitored" class="text-xs text-fg-muted">{{
                        $t('Not monitored')
                    }}</span>
                    <div
                        v-else-if="group.length > 1"
                        class="flex flex-col text-xs tabular-nums"
                    >
                        <div class="flex gap-2">
                            <span
                                v-for="{ state, count } in counts"
                                :key="state"
                                :class="statusLook[state].text"
                                >{{ statusLook[state].label }} {{ count }}</span
                            >
                        </div>
                        <span class="text-fg-muted"
                            >{{ $t('Monitored') }} {{ monitored }}/{{
                                group.length
                            }}</span
                        >
                    </div>
                    <template v-else-if="row.monitor">
                        <Link :href="row.monitor.href">
                            <StatusBadge
                                :status="tones[row.monitor.status]"
                                :label="statusLook[row.monitor.status].label"
                            />
                        </Link>
                        <span
                            v-if="
                                row.monitor.lastResponseMs != null &&
                                !row.monitor.paused
                            "
                            class="text-xs text-fg-muted tabular-nums"
                            :title="$t('Response time')"
                            >{{ row.monitor.lastResponseMs }} ms</span
                        >
                    </template>
                </DashTd>
                <DashTd v-if="canManage">
                    <DashButton
                        v-if="group.length > 1"
                        size="sm"
                        :label="$t('Manage monitors')"
                        :disabled="running"
                        @click="activeGroup = activeGroup === key ? null : key"
                    />
                    <WebsiteMonitorAction
                        v-else-if="
                            row.monitor ||
                            (websiteMonitorSettings.canCreate &&
                                canAddMonitor(row))
                        "
                        action-only
                        :website="row"
                        :service-name="row.name"
                        :machine-id="row.machineId"
                        :settings="websiteMonitorSettings"
                        :disabled="running"
                    />
                    <span v-else class="text-xs text-fg-muted">{{
                        $t('Unavailable')
                    }}</span>
                    <DashButton
                        v-if="group.length === 1"
                        size="sm"
                        :icon="Pencil"
                        :aria-label="$t('Edit website') + ' ' + row.name"
                        :disabled="running"
                        @click="editing = row"
                    />
                </DashTd>
            </DashTr>
            <tr v-if="rows.length === 0">
                <td
                    :colspan="canManage ? 6 : 5"
                    class="p-6 text-center text-sm text-fg-muted"
                >
                    {{
                        websites.length
                            ? $t('No matching websites.')
                            : $t('No websites yet.')
                    }}
                </td>
            </tr>
        </DashTable>
        <WebsiteEditor
            v-if="editing !== undefined && machines.length"
            :website="editing"
            :machines="machines"
            :initial-machine="machine === 'all' ? machines[0].id : machine"
            @close="editing = undefined"
        />
    </WorkspacePage>
</template>
