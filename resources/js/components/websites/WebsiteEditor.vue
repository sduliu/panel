<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import { answerError, sendJson } from '@/components/integrations/cloudflare';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { workspacePath } from '@/lib/workspaceRoute';
import type { WebsiteMachine, WebsiteRow } from './websites';

const props = defineProps<{
    machines: WebsiteMachine[];
    initialMachine: number;
    website: WebsiteRow | null;
}>();
const emit = defineEmits<{ close: [] }>();
const machineId = ref(props.website?.machineId ?? props.initialMachine);
const url = ref(props.website?.url ?? '');
const name = ref(props.website?.customName ?? '');
const note = ref(props.website?.note ?? '');
const removing = ref(false);
const busy = ref(false);
const error = ref('');

async function save() {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    const fallback = trans('Could not save website links.');
    try {
        const answer = await sendJson<{ saved: boolean }>(
            'PUT',
            workspacePath('/websites'),
            {
                action: removing.value
                    ? 'remove'
                    : props.website
                      ? 'edit'
                      : 'add',
                machineId: machineId.value,
                url: url.value.trim(),
                name: name.value.trim(),
                note: note.value.trim(),
            },
        );
        if (answer.ok && answer.data.saved) {
            router.reload({ only: ['websites', 'machines'] });
            emit('close');
        } else {
            error.value = answerError(answer, fallback);
        }
    } catch {
        error.value = fallback;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog :open="true" @update:open="!$event && !busy && emit('close')">
        <DialogContent
            :show-close-button="!busy"
            class="max-h-[90dvh] overflow-y-auto sm:max-w-md"
        >
            <DialogHeader>
                <DialogTitle>{{
                    removing
                        ? $t('Remove website')
                        : website
                          ? $t('Edit website')
                          : $t('Add website')
                }}</DialogTitle>
                <DialogDescription>{{
                    removing
                        ? $t(
                              'Remove this directory entry? The service and its monitors will keep running.',
                          )
                        : $t(
                              'Save existing website addresses here. This does not change DNS or proxy settings.',
                          )
                }}</DialogDescription>
            </DialogHeader>
            <form
                class="flex flex-col gap-4 text-[13px]/5"
                @submit.prevent="save"
            >
                <p v-if="removing" class="break-all">{{ url }}</p>
                <fieldset
                    v-else
                    class="flex min-w-0 flex-col gap-3"
                    :disabled="busy"
                >
                    <label
                        >{{ $t('Machine') }}
                        <select
                            v-model="machineId"
                            :disabled="!!website"
                            required
                        >
                            <option
                                v-for="item in machines"
                                :key="item.id"
                                :value="item.id"
                            >
                                {{ item.name }}
                            </option>
                        </select>
                    </label>
                    <label
                        >{{ $t('URL') }}
                        <input
                            v-model="url"
                            type="url"
                            :readonly="!!website"
                            required
                            maxlength="2048"
                            placeholder="https://example.com"
                        />
                    </label>
                    <label
                        >{{ $t('Name') }}
                        <input
                            v-model="name"
                            maxlength="80"
                            :placeholder="website?.name ?? $t('Optional')"
                        />
                    </label>
                    <label
                        >{{ $t('Note') }}
                        <textarea v-model="note" maxlength="300" rows="2" />
                    </label>
                </fieldset>
                <p v-if="error" role="alert" class="text-status-down">
                    {{ error }}
                </p>
                <div class="flex justify-end gap-2">
                    <DashButton
                        v-if="website?.standalone && !removing"
                        class="mr-auto"
                        :label="$t('Remove')"
                        :disabled="busy"
                        @click="removing = true"
                    />
                    <DashButton
                        :label="$t('Cancel')"
                        :disabled="busy"
                        @click="emit('close')"
                    />
                    <DashButton
                        type="submit"
                        :variant="removing ? 'danger' : 'primary'"
                        :loading="busy"
                        :label="removing ? $t('Remove') : $t('Save')"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>

<style scoped>
label {
    display: grid;
    gap: 0.375rem;
}
input,
select,
textarea {
    width: 100%;
    min-width: 0;
    border: 1px solid var(--color-edge-field);
    border-radius: 0.5rem;
    background: var(--color-surface-well);
    padding: 0.5rem 0.75rem;
}
</style>
