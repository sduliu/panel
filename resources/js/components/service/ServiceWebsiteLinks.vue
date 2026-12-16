<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import { answerError, sendJson } from '@/components/integrations/cloudflare';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { onWorkspace } from '@/lib/workspaceRoute';
import WebsiteMonitorAction from '@/components/websites/WebsiteMonitorAction.vue';
import type {
    Website,
    WebsiteMonitorSettings,
} from '@/components/websites/websites';
import servicesRoutes from '@/routes/workspace/machines/services';

const props = defineProps<{
    urls: string[];
    websites: Website[];
    serviceName: string;
    monitorSettings: WebsiteMonitorSettings;
    workspaceSlug: string;
    machineId: number;
    serviceKey: string;
    canManage: boolean;
}>();
const links = ref([...props.urls]);
watch(
    () => props.urls,
    (urls) => {
        links.value = [...urls];
    },
);
const editing = ref(false);
const draft = ref('');
const busy = ref(false);
const error = ref('');

function edit(): void {
    draft.value = links.value.join('\n');
    error.value = '';
    editing.value = true;
}

async function save(): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        const answer = await sendJson<{ urls: string[] }>(
            'PUT',
            onWorkspace(
                servicesRoutes.links({
                    workspace: props.workspaceSlug,
                    machine: props.machineId,
                    service: props.serviceKey,
                }),
            ).url,
            {
                urls: draft.value
                    .split(/\r?\n/)
                    .map((url) => url.trim())
                    .filter(Boolean),
            },
        );
        if (answer.ok) {
            links.value = answer.data.urls;
            editing.value = false;
            router.reload({ only: ['websiteLinks', 'websites'] });
        } else {
            error.value = answerError(
                answer,
                trans('Could not save website links.'),
            );
        }
    } catch {
        error.value = trans('Could not save website links.');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="flex flex-col gap-2">
        <div class="flex items-center justify-between gap-2">
            <span class="text-[12px]/4 text-fg-muted">{{
                $t('Website links')
            }}</span>
            <DashButton
                v-if="canManage"
                size="sm"
                :label="
                    links.length
                        ? $t('Edit website links')
                        : $t('Add website links')
                "
                @click="edit"
            />
        </div>
        <div
            v-for="website in websites"
            :key="website.url"
            class="flex flex-wrap items-center gap-x-2 gap-y-1"
        >
            <a
                :href="website.url"
                target="_blank"
                rel="noopener noreferrer"
                :aria-label="$t('Open :name', { name: website.url })"
                class="text-[13px]/5 break-all text-fg-primary underline decoration-fg-faint underline-offset-4 hover:decoration-current focus-visible:outline-2 focus-visible:outline-offset-2"
                >{{ website.url }} ↗</a
            >
            <span class="text-xs text-fg-muted">{{
                website.source === 'manual' ? $t('Manual') : $t('Discovered')
            }}</span>
            <WebsiteMonitorAction
                :website="website"
                :machine-id="machineId"
                :service-name="serviceName"
                :settings="monitorSettings"
            />
        </div>
        <span
            v-if="websites.length === 0"
            class="text-[12px]/4 text-fg-muted"
            >{{ $t('No website links yet') }}</span
        >
    </div>
    <Dialog v-model:open="editing">
        <DialogContent
            class="sm:max-w-lg"
            :show-close-button="!busy"
            @interact-outside="busy && $event.preventDefault()"
            @escape-key-down="busy && $event.preventDefault()"
        >
            <DialogHeader>
                <DialogTitle>{{ $t('Website links') }}</DialogTitle>
                <DialogDescription>{{
                    $t(
                        'Save existing website addresses here. This does not change DNS or proxy settings.',
                    )
                }}</DialogDescription>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="save">
                <label class="flex flex-col gap-2 text-[13px]/5">
                    {{
                        $t(
                            'One full http:// or https:// address per line, up to 20.',
                        )
                    }}
                    <textarea
                        class="min-h-32 w-full rounded-lg border border-edge-tray-panel bg-transparent px-3 py-2 font-ui-mono text-[13px]/5 focus-visible:outline-2"
                        v-model="draft"
                        :disabled="busy"
                        :rows="5"
                        :aria-invalid="!!error"
                        :aria-describedby="
                            error ? 'website-links-error' : undefined
                        "
                        placeholder="https://example.com/"
                    />
                </label>
                <p
                    v-if="error"
                    id="website-links-error"
                    role="alert"
                    class="text-[13px]/5 text-status-pending"
                >
                    {{ error }}
                </p>
                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        :disabled="busy"
                        @click="editing = false"
                    />
                    <DashButton
                        type="submit"
                        variant="primary"
                        :label="$t('Save')"
                        :loading="busy"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
