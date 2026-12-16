<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import { statusLook } from '@/components/monitors/monitors';
import type { MonitorStatus } from '@/components/monitors/monitors';
import WebsiteMonitorAction from '@/components/websites/WebsiteMonitorAction.vue';
import type {
    WebsiteMonitorSettings,
    WebsiteRow,
} from '@/components/websites/websites';
import WorkspacePage from '@/components/workspace/WorkspacePage.vue';

const props = defineProps<{
    websites: WebsiteRow[];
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
const machines = computed(
    () =>
        new Map(props.websites.map((row) => [row.machineId, row.machineName])),
);
const rows = computed(() => {
    const search = query.value.trim().toLowerCase();
    return props.websites.filter(
        (row) =>
            (machine.value === 'all' || machine.value === row.machineId) &&
            (source.value === 'all' || source.value === row.source) &&
            (status.value === 'all' ||
                status.value === (row.monitor?.status ?? 'none')) &&
            [row.url, row.serviceName, row.machineName].some((value) =>
                value.toLowerCase().includes(search),
            ),
    );
});
</script>

<template>
    <Head :title="$t('Website directory')" />
    <WorkspacePage :title="$t('Website directory')" toolbar>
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
                <option v-for="[id, name] in machines" :key="id" :value="id">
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
        </div>
        <DashTable class="border-t border-edge">
            <template #head>
                <DashTh first>{{ $t('Service') }}</DashTh>
                <DashTh>{{ $t('Machine') }}</DashTh>
                <DashTh>{{ $t('Website') }}</DashTh>
                <DashTh>{{ $t('Source') }}</DashTh>
                <DashTh>{{ $t('Monitor') }}</DashTh>
            </template>
            <DashTr
                v-for="row in rows"
                :key="JSON.stringify([row.serviceHref, row.url])"
            >
                <DashTd first>
                    <Link
                        :href="row.serviceHref"
                        class="max-w-56 truncate text-fg-primary hover:underline"
                        >{{ row.serviceName }}</Link
                    >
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
                <DashTd>{{
                    row.source === 'manual' ? $t('Manual') : $t('Discovered')
                }}</DashTd>
                <DashTd>
                    <WebsiteMonitorAction
                        :website="row"
                        :service-name="row.serviceName"
                        :machine-id="row.machineId"
                        :settings="websiteMonitorSettings"
                    />
                </DashTd>
            </DashTr>
            <tr v-if="rows.length === 0">
                <td colspan="5" class="p-6 text-center text-sm text-fg-muted">
                    {{
                        websites.length
                            ? $t('No matching websites.')
                            : $t('No websites yet.')
                    }}
                </td>
            </tr>
        </DashTable>
    </WorkspacePage>
</template>
