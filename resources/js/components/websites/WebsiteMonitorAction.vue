<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import { answerError } from '@/components/integrations/cloudflare';
import { statusLook } from '@/components/monitors/monitors';
import type {
    Website,
    WebsiteMonitor,
    WebsiteMonitorSettings,
} from './websites';
import { addWebsiteMonitor, canAddMonitor } from './websites';

const props = defineProps<{
    website: Website;
    machineId: number | null;
    serviceName: string;
    settings: WebsiteMonitorSettings;
    disabled?: boolean;
    actionOnly?: boolean;
    probeId?: number;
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
        !canAddMonitor(props.website)
    )
        return;
    busy.value = true;
    error.value = '';
    try {
        const answer = await addWebsiteMonitor(
            props.website,
            props.serviceName,
            props.machineId,
            props.settings.interval,
            props.probeId,
        );
        if (answer.ok && answer.data.monitor) {
            saved.value = answer.data.monitor;
            router.reload({
                only: [
                    props.probeId ? 'targets' : 'websites',
                    'websiteMonitorSettings',
                ],
            });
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
    <DashButton
        v-if="monitor && actionOnly"
        :href="monitor.href"
        size="sm"
        :label="$t('Manage monitors')"
    />
    <Link
        v-else-if="monitor"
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
        v-else-if="canAddMonitor(website) && settings.canCreate"
        class="flex flex-wrap items-center gap-1.5"
    >
        <DashButton
            size="sm"
            :label="$t('Add to monitors')"
            :title="
                probeId
                    ? $t('Checked across Tailscale every 5 minutes.')
                    : website.localCheck
                      ? $t('Checked on this machine every 5 minutes.')
                      : undefined
            "
            :loading="busy"
            :disabled="disabled"
            @click="add"
        />
        <span
            v-if="error"
            role="alert"
            class="max-w-64 text-xs whitespace-normal text-status-down"
            >{{ error }}</span
        >
    </div>
    <span v-else-if="!actionOnly" class="text-xs text-fg-muted">{{
        $t('Not monitored')
    }}</span>
</template>
