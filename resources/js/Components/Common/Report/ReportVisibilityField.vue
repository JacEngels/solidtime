<script setup lang="ts">
import { computed } from 'vue';
import { Field, FieldDescription, FieldLabel } from '@/packages/ui/src/field';
import { TabBar, TabBarItem } from '@/packages/ui/src';
import type { ReportVisibility } from '@/packages/api/src';
import { canCreateOrganizationReports } from '@/utils/permissions';

/**
 * Visibility of a report in one choice:
 * - private: only visible for the creator inside the app
 * - organization: visible for everyone in the organization that can view reports
 * - public: visible for the organization and via an external share link
 */
export type ReportVisibilityMode = 'private' | 'organization' | 'public';

const visibility = defineModel<ReportVisibility>('visibility', { required: true });
const isPublic = defineModel<boolean>('isPublic', { required: true });

// Members that can only create their own reports, can only create private reports
const canChoose = canCreateOrganizationReports();

const mode = computed<ReportVisibilityMode>({
    get: () =>
        visibility.value === 'private' ? 'private' : isPublic.value ? 'public' : 'organization',
    set: (value) => {
        visibility.value = value === 'private' ? 'private' : 'organization';
        isPublic.value = value === 'public';
    },
});

const descriptions: Record<ReportVisibilityMode, string> = {
    private: 'Only visible for you.',
    organization: 'Visible for everyone in the organization that can view reports.',
    public: 'Visible for the organization and for everyone with the shareable link.',
};
</script>

<template>
    <Field>
        <FieldLabel>Visibility</FieldLabel>
        <TabBar v-if="canChoose" v-model="mode" data-testid="report_visibility">
            <TabBarItem value="private">Private</TabBarItem>
            <TabBarItem value="organization">Organization</TabBarItem>
            <TabBarItem value="public">Public</TabBarItem>
        </TabBar>
        <FieldDescription>{{ descriptions[mode] }}</FieldDescription>
    </Field>
</template>
