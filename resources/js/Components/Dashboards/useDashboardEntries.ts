import { computed, type Ref } from 'vue';
import { keepPreviousData, useQuery } from '@tanstack/vue-query';
import { api } from '@/packages/api/src';
import { getCurrentOrganizationId } from '@/utils/useUser';

export type DashboardEntriesParams = {
    start?: string;
    end?: string;
    project_id?: string;
};

/** Time entries for a dashboard; null params means nothing is selected yet */
export function useDashboardEntries(params: Ref<DashboardEntriesParams | null>) {
    const query = useQuery({
        queryKey: computed(() => ['dashboardEntries', getCurrentOrganizationId(), params.value]),
        queryFn: async () => {
            const organization = getCurrentOrganizationId();
            if (!organization || !params.value) {
                throw new Error('Nothing selected');
            }
            return api.getDashboardEntries({
                params: { organization },
                queries: params.value,
            });
        },
        enabled: computed(() => !!getCurrentOrganizationId() && params.value !== null),
        placeholderData: keepPreviousData,
        staleTime: 1000 * 30,
    });

    const entries = computed(() => query.data.value?.data ?? []);

    return { ...query, entries };
}

/** Reads and writes view state in the query string, without reloading the page */
export function useQueryParam(name: string) {
    return {
        get(): string | null {
            return new URLSearchParams(window.location.search).get(name);
        },
        set(value: string | null) {
            const params = new URLSearchParams(window.location.search);
            if (value === null || value === '') {
                params.delete(name);
            } else {
                params.set(name, value);
            }
            const search = params.toString();
            window.history.replaceState(
                window.history.state,
                '',
                `${window.location.pathname}${search ? `?${search}` : ''}`
            );
        },
    };
}
