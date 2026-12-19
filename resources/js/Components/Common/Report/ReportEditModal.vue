<script setup lang="ts">
import TextInput from '../../../packages/ui/src/Input/TextInput.vue';
import SecondaryButton from '../../../packages/ui/src/Buttons/SecondaryButton.vue';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import { computed, ref, watch } from 'vue';
import PrimaryButton from '../../../packages/ui/src/Buttons/PrimaryButton.vue';
import { Field, FieldLabel } from '@/packages/ui/src/field';
import type { UpdateReportBody } from '@/packages/api/src';
import { useMutation, useQueryClient } from '@tanstack/vue-query';
import { getCurrentOrganizationId, getCurrentUserId } from '@/utils/useUser';
import { api } from '@/packages/api/src';
import { Checkbox } from '@/packages/ui/src';
import DatePicker from '@/packages/ui/src/Input/DatePicker.vue';
import { useNotificationsStore } from '@/utils/notification';
import type { Report } from '@/packages/api/src';
import ReportVisibilityField from '@/Components/Common/Report/ReportVisibilityField.vue';
import { canCreateOrganizationReports } from '@/utils/permissions';
import { getDayJsInstance, getLocalizedDayJs } from '@/packages/ui/src/utils/time';

const show = defineModel('show', { default: false });
const saving = ref(false);
const queryClient = useQueryClient();

const updateReportMutation = useMutation({
    mutationFn: async (report: UpdateReportBody) => {
        const organizationId = getCurrentOrganizationId();
        if (organizationId === null) {
            throw new Error('No current organization id - update report');
        }
        return await api.updateReport(report, {
            params: {
                organization: organizationId,
                report: props.originalReport.id,
            },
        });
    },
    onSuccess: () => {
        queryClient.invalidateQueries({
            queryKey: ['reports'],
        });
    },
});

const props = defineProps<{
    originalReport: Report;
}>();

function reportFormValues(original: Report) {
    return {
        name: original.name,
        description: original.description,
        visibility: original.visibility,
        is_public: original.is_public,
        public_until: original.public_until,
    };
}

const report = ref<UpdateReportBody & Required<Pick<UpdateReportBody, 'visibility' | 'is_public'>>>(
    reportFormValues(props.originalReport)
);

// Only the creator can make a report private (otherwise nobody could see it anymore)
const canChangeVisibility = computed(
    () =>
        canCreateOrganizationReports() &&
        (props.originalReport.visibility === 'private' ||
            props.originalReport.user_id === getCurrentUserId())
);

watch(
    () => props.originalReport,
    () => {
        report.value = reportFormValues(props.originalReport);
    }
);

// Intermediate local variable for DatePicker (converts between UTC and localized)
const localPublicUntil = computed({
    get: () => {
        if (!report.value.public_until) return null;
        return getLocalizedDayJs(report.value.public_until).format();
    },
    set: (value: string | null) => {
        report.value.public_until = value ? getDayJsInstance()(value).utc().format() : null;
    },
});

const { handleApiRequestNotifications } = useNotificationsStore();

async function submit() {
    // public_until is already in UTC format from the computed setter
    await handleApiRequestNotifications(
        () => updateReportMutation.mutateAsync(report.value),
        'Success',
        'Error',
        () => {
            show.value = false;
        }
    );
}
</script>

<template>
    <DialogModal closeable :show="show" @close="show = false" @submit="submit">
        <template #title>
            <div class="flex space-x-2">
                <span> Edit Report </span>
            </div>
        </template>

        <template #content>
            <div class="items-center space-y-4 w-full">
                <Field class="w-full">
                    <FieldLabel for="name">Name</FieldLabel>
                    <TextInput id="name" v-model="report.name" class="w-full"></TextInput>
                </Field>
                <Field>
                    <FieldLabel for="description">Description</FieldLabel>
                    <TextInput
                        id="description"
                        v-model="report.description"
                        class="w-full"></TextInput>
                </Field>
                <ReportVisibilityField
                    v-if="canChangeVisibility"
                    v-model:visibility="report.visibility"
                    v-model:is-public="report.is_public" />
                <Field
                    v-else-if="originalReport.visibility === 'organization'"
                    orientation="horizontal">
                    <Checkbox id="is_public" v-model:checked="report.is_public"></Checkbox>
                    <FieldLabel for="is_public">Public (shareable link)</FieldLabel>
                </Field>
                <Field v-if="report.is_public" orientation="horizontal">
                    <FieldLabel for="public_until">Expires at</FieldLabel>
                    <DatePicker v-model="localPublicUntil" clearable></DatePicker>
                </Field>
            </div>
        </template>
        <template #footer>
            <SecondaryButton @click="show = false"> Cancel</SecondaryButton>
            <PrimaryButton
                class="ms-3"
                :class="{ 'opacity-25': saving }"
                :disabled="saving"
                @click="submit">
                Update Report
            </PrimaryButton>
        </template>
    </DialogModal>
</template>

<style scoped></style>
