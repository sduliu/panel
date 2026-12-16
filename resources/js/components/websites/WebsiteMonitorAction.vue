<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import { answerError, sendJson } from '@/components/integrations/cloudflare';
import { statusLook } from '@/components/monitors/monitors';
import type {
    Website,
    WebsiteMonitor,
    WebsiteMonitorSettings,
} from './websites';
import { workspacePath } from '@/lib/workspaceRoute';

const props = defineProps<{
    website: Website;
    machineId: number;
    serviceName: string;
    settings: WebsiteMonitorSettings;
}>();

const busy = ref(false);
const error = ref('');
const saved = ref<WebsiteMonitor | null>(null);
const monitor = computed(() => props.website.monitor ?? saved.value);
const tones = {
    up: 'live',
    down: 'down',
    paused: 'stopped',
    pending: 'deploying',
} as const;

watch(
    () => props.website,
    () => {
        saved.value = null;
        error.value = '';
    },
);

async function add(): Promise<void> {
    if (
        busy.value ||
        monitor.value ||
        !props.settings.canCreate ||
        !props.website.canMonitor
    )
        return;
    busy.value = true;
    error.value = '';
    try {
        const answer = await sendJson<{ monitor: WebsiteMonitor }>(
            'POST',
            workspacePath('/monitors'),
            {
                name: Array.from(props.serviceName || props.website.host)
                    .slice(0, 80)
                    .join(''),
                machine_id: props.machineId,
                type: 'http',
                url: props.website.url.split('#')[0],
                interval: props.settings.interval,
                timeout: 10,
                alerts: true,
            },
        );
        if (answer.ok && answer.data.monitor) {
            saved.value = answer.data.monitor;
            router.reload({ only: ['websites', 'websiteMonitorSettings'] });
        } else {
            error.value = answerError(answer, trans('Could not add monitor.'));
        }
    } catch {
        error.value = trans('Could not add monitor.');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Link
        v-if="monitor"
        :href="monitor.href"
        :title="monitor.name"
        :aria-label="`${monitor.name}: ${statusLook[monitor.status].label}`"
    >
        <StatusBadge
            :status="tones[monitor.status]"
            :label="statusLook[monitor.status].label"
        />
    </Link>
    <div
        v-else-if="website.canMonitor && settings.canCreate"
        class="flex flex-wrap items-center gap-1.5"
    >
        <DashButton
            size="sm"
            :label="$t('Add to monitors')"
            :loading="busy"
            @click="add"
        />
        <span
            v-if="error"
            role="alert"
            class="max-w-64 text-xs whitespace-normal text-status-down"
            >{{ error }}</span
        >
    </div>
    <span v-else class="text-xs text-fg-muted">{{ $t('Not monitored') }}</span>
</template>
