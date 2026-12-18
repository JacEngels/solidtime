import { computed } from 'vue';
import { defineStore } from 'pinia';
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import { api } from '@/packages/api/src';
import type {
    CreateCustomFieldBody,
    CustomField,
    CustomFieldEntityType,
    UpdateCustomFieldBody,
} from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';
import { useNotificationsStore } from '@/utils/notification';
import { canViewCustomFields } from '@/utils/permissions';

/**
 * Custom field definitions of the current organization (e.g. a debtor number for clients).
 */
export function useCustomFieldsQuery(entityType?: CustomFieldEntityType) {
    const organizationId = computed(() => getCurrentOrganizationId());

    const query = useQuery({
        queryKey: computed(() => ['customFields', organizationId.value]),
        queryFn: () =>
            api.getCustomFields({
                params: {
                    organization: organizationId.value!,
                },
            }),
        enabled: computed(() => !!organizationId.value && canViewCustomFields()),
        staleTime: 1000 * 60,
    });

    const customFields = computed<CustomField[]>(() => {
        const all = query.data.value?.data ?? [];
        return entityType ? all.filter((field) => field.entity_type === entityType) : all;
    });

    return { ...query, customFields };
}

export const useCustomFieldsStore = defineStore('customFields', () => {
    const { handleApiRequestNotifications } = useNotificationsStore();
    const queryClient = useQueryClient();

    function invalidate() {
        queryClient.invalidateQueries({ queryKey: ['customFields'] });
    }

    const { mutateAsync: createCustomField } = useMutation({
        mutationFn: async (body: CreateCustomFieldBody) => {
            const organization = getCurrentOrganizationId();
            if (!organization) {
                throw new Error(
                    'Failed to create custom field because organization ID is missing.'
                );
            }
            return handleApiRequestNotifications(
                () => api.createCustomField(body, { params: { organization } }),
                'Custom field created successfully',
                'Failed to create custom field'
            );
        },
        onSuccess: invalidate,
    });

    const { mutateAsync: updateCustomField } = useMutation({
        mutationFn: async ({ id, body }: { id: string; body: UpdateCustomFieldBody }) => {
            const organization = getCurrentOrganizationId();
            if (!organization) {
                throw new Error(
                    'Failed to update custom field because organization ID is missing.'
                );
            }
            return handleApiRequestNotifications(
                () => api.updateCustomField(body, { params: { organization, customField: id } }),
                'Custom field updated successfully',
                'Failed to update custom field'
            );
        },
        onSuccess: invalidate,
    });

    const { mutateAsync: deleteCustomField } = useMutation({
        mutationFn: async (id: string) => {
            const organization = getCurrentOrganizationId();
            if (!organization) {
                throw new Error(
                    'Failed to delete custom field because organization ID is missing.'
                );
            }
            return handleApiRequestNotifications(
                () =>
                    api.deleteCustomField(undefined, { params: { organization, customField: id } }),
                'Custom field deleted successfully',
                'Failed to delete custom field'
            );
        },
        onSuccess: () => {
            invalidate();
            // The values of the deleted field were removed from the clients
            queryClient.invalidateQueries({ queryKey: ['clients'] });
        },
    });

    return { createCustomField, updateCustomField, deleteCustomField };
});

/**
 * Derives a valid key (lowercase letters, numbers, underscores, starting with a letter) from a name.
 */
export function customFieldKeyFromName(name: string): string {
    const key = name
        .normalize('NFKD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^[^a-z]+/, '')
        .replace(/_+$/, '')
        .slice(0, 64);
    return key;
}
