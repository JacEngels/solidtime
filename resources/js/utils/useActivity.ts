import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query';
import axios from 'axios';
import { computed, ref, type Ref } from 'vue';
import {
    api,
    type ActivityIndexResponse,
    type ActivityRule,
    type ActivityRuleBody,
    type ActivitySettings,
    type UpdateActivitySettingsBody,
} from '@/packages/api/src';
import { iconKey } from '@/packages/ui/src/Activity/activityTimeline';
import { useNotificationsStore } from '@/utils/notification';
import { getCurrentOrganizationId } from '@/utils/useUser';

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

/** Icons of apps and favicons of websites, keyed by iconKey(kind, name) */
export function useActivityIconsQuery() {
    return useQuery({
        queryKey: ['activity', 'icons'],
        queryFn: async () => {
            const icons: Record<string, string> = {};
            for (const icon of (await api.getMyActivityIcons()).data) {
                icons[iconKey(icon.kind === 'domain' ? 'domain' : 'app', icon.name)] = icon.icon;
            }
            return icons;
        },
        staleTime: 1000 * 60 * 10,
    });
}

const FAVICON_CHUNK = 5;
// Domains whose favicon was already requested in this browser session
const requestedFavicons = new Set<string>();

/**
 * Returns a function that asks the server to fetch the favicons of domains that have
 * no icon yet (each domain at most once per session) and adds them to the icons.
 */
export function useFetchMissingFavicons() {
    const queryClient = useQueryClient();
    return (domains: string[], icons: Record<string, string>) =>
        fetchMissingFavicons(queryClient, domains, icons);
}

async function fetchMissingFavicons(
    queryClient: ReturnType<typeof useQueryClient>,
    domains: string[],
    icons: Record<string, string>
): Promise<void> {
    const missing = [...new Set(domains)].filter(
        (domain) => !icons[iconKey('domain', domain)] && !requestedFavicons.has(domain)
    );
    if (!missing.length) return;
    missing.forEach((domain) => requestedFavicons.add(domain));
    // Small requests, so a slow website does not hold up the others for long
    for (let i = 0; i < missing.length; i += FAVICON_CHUNK) {
        try {
            const fetched = (
                await api.fetchMyActivityFavicons({ domains: missing.slice(i, i + FAVICON_CHUNK) })
            ).data;
            if (!fetched.length) continue;
            queryClient.setQueryData<Record<string, string>>(['activity', 'icons'], (current) => {
                const next = { ...(current ?? {}) };
                for (const icon of fetched) next[iconKey('domain', icon.name)] = icon.icon;
                return next;
            });
        } catch {
            // Favicons are optional; the list shows a coloured letter instead
        }
    }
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

function rulesKey(organizationId: string | null) {
    return ['activity', 'rules', organizationId] as const;
}

/** The user's activity rules in the current organization */
export function useActivityRulesQuery() {
    const organizationId = getCurrentOrganizationId();
    return useQuery({
        queryKey: rulesKey(organizationId),
        enabled: !!organizationId,
        queryFn: async () =>
            (await api.getMyActivityRules({ params: { organization: organizationId! } })).data,
    });
}

export function useSaveActivityRuleMutation() {
    const queryClient = useQueryClient();
    const { addNotification } = useNotificationsStore();

    return useMutation({
        mutationFn: async ({
            id,
            body,
        }: {
            id: string | null;
            body: ActivityRuleBody;
        }): Promise<ActivityRule> => {
            const organization = getCurrentOrganizationId()!;
            try {
                const response = id
                    ? await api.updateMyActivityRule(body, {
                          params: { organization, activityRule: id },
                      })
                    : await api.createMyActivityRule(body, { params: { organization } });
                return response.data;
            } catch (error) {
                if (!axios.isAxiosError(error) || error.response?.status !== 422) {
                    addNotification('error', 'Failed to save rule', errorMessage(error));
                }
                throw error;
            }
        },
        onSuccess: (_rule, { id }) => {
            addNotification('success', id ? 'Rule updated' : 'Rule created');
            queryClient.invalidateQueries({ queryKey: ['activity', 'rules'] });
        },
    });
}

export function useDeleteActivityRuleMutation() {
    const queryClient = useQueryClient();
    const { addNotification } = useNotificationsStore();

    return useMutation({
        mutationFn: async (id: string) => {
            try {
                await api.deleteMyActivityRule(undefined, {
                    params: { organization: getCurrentOrganizationId()!, activityRule: id },
                });
            } catch (error) {
                addNotification('error', 'Failed to delete rule', errorMessage(error));
                throw error;
            }
        },
        onSuccess: () => {
            addNotification('success', 'Rule deleted');
            queryClient.invalidateQueries({ queryKey: ['activity', 'rules'] });
        },
    });
}

const DISMISSED_KEY = 'solidtime.activity.dismissed-suggestions';
const MAX_DISMISSED = 500;

/** Keys of suggestions the user dismissed, kept in this browser */
export function useDismissedSuggestions() {
    const dismissed = ref<string[]>(readDismissed());

    function readDismissed(): string[] {
        try {
            const value = JSON.parse(localStorage.getItem(DISMISSED_KEY) ?? '[]');
            return Array.isArray(value) ? value.filter((v) => typeof v === 'string') : [];
        } catch {
            return [];
        }
    }

    function dismiss(key: string) {
        dismissed.value = [...dismissed.value.filter((k) => k !== key), key].slice(-MAX_DISMISSED);
        localStorage.setItem(DISMISSED_KEY, JSON.stringify(dismissed.value));
    }

    const dismissedSet = computed(() => new Set(dismissed.value));
    return { dismissed: dismissedSet, dismiss };
}
