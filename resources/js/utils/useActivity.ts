import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import axios from 'axios';
import { computed, type Ref } from 'vue';
import {
    api,
    type ActivityIndexResponse,
    type ActivitySettings,
    type UpdateActivitySettingsBody,
} from '@/packages/api/src';
import { useNotificationsStore } from '@/utils/notification';

const SETTINGS_KEY = ['activity', 'settings'] as const;
const DEVICES_KEY = ['activity', 'devices'] as const;

function errorMessage(error: unknown): string {
    return axios.isAxiosError(error)
        ? (error.response?.data?.message ?? 'Please try again later.')
        : 'Please try again later.';
}

export function useActivitySettingsQuery() {
    const query = useQuery({
        queryKey: SETTINGS_KEY,
        queryFn: async () => (await api.getMyActivitySettings()).data,
        staleTime: 1000 * 60,
    });
    const settings = computed<ActivitySettings | undefined>(() => query.data.value);
    return { ...query, settings };
}

export function useUpdateActivitySettingsMutation() {
    const queryClient = useQueryClient();
    const { addNotification } = useNotificationsStore();

    return useMutation({
        mutationFn: async (body: UpdateActivitySettingsBody): Promise<ActivitySettings> => {
            try {
                return (await api.updateMyActivitySettings(body)).data;
            } catch (error) {
                // Field errors are shown by the form
                if (!axios.isAxiosError(error) || error.response?.status !== 422) {
                    addNotification(
                        'error',
                        'Failed to update activity settings',
                        errorMessage(error)
                    );
                }
                throw error;
            }
        },
        onSuccess: (settings) => {
            queryClient.setQueryData(SETTINGS_KEY, settings);
        },
    });
}

/** Activity, idle periods and devices of the signed-in user overlapping [start, end) (UTC ISO) */
export function useActivitiesQuery(start: Ref<string | null>, end: Ref<string | null>) {
    return useQuery<ActivityIndexResponse>({
        queryKey: computed(() => ['activity', 'activities', start.value, end.value]),
        enabled: computed(() => !!start.value && !!end.value),
        placeholderData: (previous) => previous,
        queryFn: async () =>
            (
                await api.getMyActivities({
                    queries: { start: start.value!, end: end.value! },
                })
            ).data,
        staleTime: 1000 * 30,
    });
}

export function useActivityDevicesQuery() {
    return useQuery({
        queryKey: DEVICES_KEY,
        queryFn: async () => (await api.getMyActivityDevices()).data,
    });
}

export function useDeleteActivityDeviceMutation() {
    const queryClient = useQueryClient();
    const { addNotification } = useNotificationsStore();

    return useMutation({
        mutationFn: async (deviceId: string) => {
            try {
                await api.deleteMyActivityDevice(undefined, { params: { device: deviceId } });
            } catch (error) {
                addNotification('error', 'Failed to remove device', errorMessage(error));
                throw error;
            }
        },
        onSuccess: () => {
            addNotification('success', 'Device and its activity removed');
            queryClient.invalidateQueries({ queryKey: ['activity'] });
        },
    });
}

/** Deletes activity in [start, end), or all activity when no range is given */
export function useDeleteActivitiesMutation() {
    const queryClient = useQueryClient();
    const { addNotification } = useNotificationsStore();

    return useMutation({
        mutationFn: async (range?: { start: string; end: string }) => {
            try {
                return (await api.deleteMyActivities(range ?? {})).data.deleted;
            } catch (error) {
                addNotification('error', 'Failed to delete activity', errorMessage(error));
                throw error;
            }
        },
        onSuccess: (deleted) => {
            addNotification('success', `Deleted ${deleted} activity records`);
            queryClient.invalidateQueries({ queryKey: ['activity'] });
        },
    });
}
