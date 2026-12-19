<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import ActionMessage from '@/Components/ActionMessage.vue';
import ActionSection from '@/Components/ActionSection.vue';
import ConfirmationModal from '@/Components/ConfirmationModal.vue';
import FormSection from '@/Components/FormSection.vue';
import SectionBorder from '@/Components/SectionBorder.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import DangerButton from '@/packages/ui/src/Buttons/DangerButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import TextareaInput from '@/packages/ui/src/Input/TextareaInput.vue';
import { Checkbox } from '@/packages/ui/src';
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/packages/ui/src/field';
import { formatDateTimeLocalized } from '@/packages/ui/src/utils/time';
import { getApiValidationFieldErrors } from '@/utils/apiValidation';
import {
    useActivityDevicesQuery,
    useActivitySettingsQuery,
    useDeleteActivitiesMutation,
    useDeleteActivityDeviceMutation,
    useUpdateActivitySettingsMutation,
} from '@/utils/useActivity';

const { settings } = useActivitySettingsQuery();
const updateSettings = useUpdateActivitySettingsMutation();
const { data: devices } = useActivityDevicesQuery();
const deleteDevice = useDeleteActivityDeviceMutation();
const deleteActivities = useDeleteActivitiesMutation();

const enabled = ref(false);
const retentionDays = ref(90);
const excludedApps = ref('');
const excludedDomains = ref('');
const recentlySaved = ref(false);
const deviceBeingRemoved = ref<{ id: string; name: string } | null>(null);
const confirmingDeleteAll = ref(false);

watch(
    settings,
    (current, previous) => {
        if (current && previous === undefined) {
            enabled.value = current.enabled;
            retentionDays.value = current.retention_days;
            excludedApps.value = current.excluded_apps.join('\n');
            excludedDomains.value = current.excluded_domains.join('\n');
        }
    },
    { immediate: true }
);

const isLoaded = computed(() => settings.value !== undefined);
const isSaveDisabled = computed(() => !isLoaded.value || updateSettings.isPending.value);
const fieldErrors = computed<Record<string, string>>(() =>
    getApiValidationFieldErrors(updateSettings.error.value)
);

function lines(value: string): string[] {
    return value
        .split('\n')
        .map((line) => line.trim())
        .filter((line) => line !== '');
}

async function save() {
    if (isSaveDisabled.value) return;
    try {
        const saved = await updateSettings.mutateAsync({
            enabled: enabled.value,
            retention_days: Number(retentionDays.value),
            excluded_apps: lines(excludedApps.value),
            excluded_domains: lines(excludedDomains.value),
        });
        excludedApps.value = saved.excluded_apps.join('\n');
        excludedDomains.value = saved.excluded_domains.join('\n');
        recentlySaved.value = true;
        setTimeout(() => (recentlySaved.value = false), 2000);
    } catch {
        // 422: field errors render below. Other errors: toast handled in the mutation.
    }
}

async function removeDevice() {
    if (!deviceBeingRemoved.value) return;
    try {
        await deleteDevice.mutateAsync(deviceBeingRemoved.value.id);
    } finally {
        deviceBeingRemoved.value = null;
    }
}

async function deleteAll() {
    try {
        await deleteActivities.mutateAsync(undefined);
    } finally {
        confirmingDeleteAll.value = false;
    }
}
</script>

<template>
    <div>
        <FormSection data-testid="activity_settings" @submitted="save">
            <template #title>Activity tracking</template>

            <template #description>
                Let the solidtime desktop app upload which apps, windows and websites you use, so
                you can turn your day into time entries on the Activity page. Your activity is only
                visible to you, never to admins or other members.
            </template>

            <template #form>
                <div class="col-span-6 sm:col-span-4">
                    <Field orientation="horizontal">
                        <Checkbox
                            id="activity_enabled"
                            v-model:checked="enabled"
                            :disabled="!isLoaded" />
                        <FieldContent>
                            <FieldLabel for="activity_enabled">Enable activity tracking</FieldLabel>
                            <FieldDescription>
                                When disabled, uploads from the desktop app are refused. Activity
                                that was already uploaded stays until you delete it.
                            </FieldDescription>
                        </FieldContent>
                    </Field>
                </div>

                <div class="col-span-6 sm:col-span-4">
                    <Field>
                        <FieldLabel for="activity_retention_days"
                            >Keep activity for (days)</FieldLabel
                        >
                        <TextInput
                            id="activity_retention_days"
                            v-model="retentionDays"
                            type="number"
                            min="1"
                            max="365"
                            class="w-32"
                            :disabled="!isLoaded" />
                        <FieldDescription>
                            Older activity is deleted automatically every night (1–365 days).
                        </FieldDescription>
                        <FieldError v-if="fieldErrors.retention_days">
                            {{ fieldErrors.retention_days }}
                        </FieldError>
                    </Field>
                </div>

                <div class="col-span-6 sm:col-span-4">
                    <Field>
                        <FieldLabel for="activity_excluded_apps">Excluded apps</FieldLabel>
                        <TextareaInput
                            id="activity_excluded_apps"
                            v-model="excludedApps"
                            :rows="3"
                            placeholder="1Password&#10;Signal"
                            :disabled="!isLoaded" />
                        <FieldDescription>
                            One app name per line. Activity in these apps is never stored.
                        </FieldDescription>
                    </Field>
                </div>

                <div class="col-span-6 sm:col-span-4">
                    <Field>
                        <FieldLabel for="activity_excluded_domains">Excluded websites</FieldLabel>
                        <TextareaInput
                            id="activity_excluded_domains"
                            v-model="excludedDomains"
                            :rows="3"
                            placeholder="mybank.com&#10;mail.google.com"
                            :disabled="!isLoaded" />
                        <FieldDescription>
                            One domain per line; subdomains are excluded too.
                        </FieldDescription>
                    </Field>
                </div>
            </template>

            <template #actions>
                <ActionMessage :on="recentlySaved" class="me-3">Saved.</ActionMessage>
                <PrimaryButton :class="{ 'opacity-25': isSaveDisabled }" :disabled="isSaveDisabled">
                    Save
                </PrimaryButton>
            </template>
        </FormSection>

        <SectionBorder />

        <ActionSection data-testid="activity_data">
            <template #title>Activity data</template>
            <template #description>
                Devices that uploaded activity, and deleting what has been stored.
            </template>
            <template #content>
                <div v-if="devices && devices.length" class="space-y-3">
                    <div
                        v-for="device in devices"
                        :key="device.id"
                        class="flex items-center justify-between gap-4">
                        <div>
                            <div class="text-sm text-text-primary">{{ device.name }}</div>
                            <div class="text-xs text-text-tertiary">
                                {{ device.platform ?? 'Unknown platform' }}
                                <template v-if="device.last_seen_at">
                                    · last upload
                                    {{ formatDateTimeLocalized(device.last_seen_at) }}
                                </template>
                            </div>
                        </div>
                        <button
                            type="button"
                            class="text-sm text-red-500 hover:underline"
                            @click="deviceBeingRemoved = device">
                            Remove
                        </button>
                    </div>
                </div>
                <p v-else class="text-sm text-text-secondary">
                    No device has uploaded activity yet.
                </p>

                <div class="mt-6">
                    <DangerButton @click="confirmingDeleteAll = true">
                        Delete all activity
                    </DangerButton>
                </div>
            </template>
        </ActionSection>

        <ConfirmationModal :show="deviceBeingRemoved !== null" @close="deviceBeingRemoved = null">
            <template #title>Remove device</template>
            <template #content>
                Remove {{ deviceBeingRemoved?.name }} and delete all activity it uploaded? If the
                desktop app on this device is still connected, it will reappear on its next upload.
            </template>
            <template #footer>
                <SecondaryButton @click="deviceBeingRemoved = null">Cancel</SecondaryButton>
                <DangerButton
                    class="ms-3"
                    :disabled="deleteDevice.isPending.value"
                    @click="removeDevice">
                    Remove
                </DangerButton>
            </template>
        </ConfirmationModal>

        <ConfirmationModal :show="confirmingDeleteAll" @close="confirmingDeleteAll = false">
            <template #title>Delete all activity</template>
            <template #content>
                Delete all activity you have uploaded from every device? This cannot be undone. Your
                time entries are not affected.
            </template>
            <template #footer>
                <SecondaryButton @click="confirmingDeleteAll = false">Cancel</SecondaryButton>
                <DangerButton
                    class="ms-3"
                    :disabled="deleteActivities.isPending.value"
                    @click="deleteAll">
                    Delete
                </DangerButton>
            </template>
        </ConfirmationModal>
    </div>
</template>
