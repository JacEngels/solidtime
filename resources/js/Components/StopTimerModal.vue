<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import TimeTrackerProjectTaskDropdown from '@/packages/ui/src/TimeTracker/TimeTrackerProjectTaskDropdown.vue';
import {
    isMissingStopDetails,
    useCurrentTimeEntryStore,
    type StopDetails,
} from '@/utils/useCurrentTimeEntry';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';
import { useProjectsQuery } from '@/utils/useProjectsQuery';
import { useTasksQuery } from '@/utils/useTasksQuery';
import { useClientsQuery } from '@/utils/useClientsQuery';
import { useProjectsStore } from '@/utils/useProjects';
import { useClientsStore } from '@/utils/useClients';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { getOrganizationCurrencyString } from '@/utils/money';
import { isAllowedToPerformPremiumAction } from '@/utils/billing';
import { canCreateProjects } from '@/utils/permissions';

const store = useCurrentTimeEntryStore();
const { currentTimeEntry, isRequestingStopDetails } = storeToRefs(store);

const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);
const { projects } = useProjectsQuery();
const { tasks } = useTasksQuery();
const { clients } = useClientsQuery();
const activeClients = computed(() => clients.value.filter((client) => !client.is_archived));

const details = ref<StopDetails>({
    description: '',
    project_id: null,
    task_id: null,
    billable: false,
});
const descriptionInput = ref<HTMLInputElement | null>(null);

watch(
    isRequestingStopDetails,
    (show) => {
        if (!show) {
            return;
        }
        const { description, project_id, task_id, billable } = currentTimeEntry.value;
        details.value = { description: description ?? '', project_id, task_id, billable };
        nextTick(() => descriptionInput.value?.focus());
    },
    { immediate: true }
);

// Adopt the billable default when a project is picked, like the time tracker does
watch(
    () => details.value.project_id,
    (projectId) => {
        const project = projects.value.find((project) => project.id === projectId);
        if (project && projectId !== currentTimeEntry.value.project_id) {
            details.value.billable = project.is_billable;
        }
    }
);

const isIncomplete = computed(() => isMissingStopDetails({ type: 'work', ...details.value }));

function submit() {
    if (!isIncomplete.value) {
        store.answerStopDetails({ ...details.value });
    }
}

function cancel() {
    store.answerStopDetails(null);
}
</script>

<template>
    <DialogModal
        closeable
        max-width="lg"
        :show="isRequestingStopDetails"
        @close="cancel"
        @submit="submit">
        <template #title>Complete your time entry</template>
        <template #content>
            <div class="space-y-4" data-testid="stop_timer_modal">
                <p>Add a description and a project to stop the timer.</p>
                <TextInput
                    ref="descriptionInput"
                    v-model="details.description"
                    aria-label="Description"
                    placeholder="What did you work on?"
                    type="text"
                    class="block w-full"
                    @keydown.enter="submit" />
                <TimeTrackerProjectTaskDropdown
                    v-model:project="details.project_id"
                    v-model:task="details.task_id"
                    variant="input"
                    size="default"
                    empty-placeholder="Select a project"
                    :projects="projects"
                    :tasks="tasks"
                    :clients="activeClients"
                    :create-project="(project) => useProjectsStore().createProject(project)"
                    :create-client="(client) => useClientsStore().createClient(client)"
                    :can-create-project="canCreateProjects()"
                    :currency="getOrganizationCurrencyString()"
                    :enable-estimated-time="isAllowedToPerformPremiumAction()"
                    :organization-billable-rate="organization?.billable_rate ?? null" />
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="cancel">Keep running</SecondaryButton>
            <PrimaryButton class="ms-3" :disabled="isIncomplete" @click="submit">
                Stop timer
            </PrimaryButton>
        </template>
    </DialogModal>
</template>
