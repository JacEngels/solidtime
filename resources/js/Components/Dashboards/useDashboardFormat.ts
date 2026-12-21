import { inject, type ComputedRef } from 'vue';
import { useStorage } from '@vueuse/core';
import type { Organization } from '@/packages/api/src';
import { formatCents } from '@/packages/ui/src/utils/money';
import { formatHumanReadableDuration } from '@/packages/ui/src/utils/time';
import { getOrganizationCurrencyString } from '@/utils/money';

/** Money and durations in the formats of the organization */
export function useDashboardFormat() {
    const organization = inject<ComputedRef<Organization> | undefined>('organization', undefined);

    function money(cents: number): string {
        return (
            formatCents(
                cents,
                getOrganizationCurrencyString(),
                organization?.value?.currency_format,
                organization?.value?.currency_symbol,
                organization?.value?.number_format
            ) ?? ''
        );
    }

    function duration(seconds: number): string {
        return formatHumanReadableDuration(
            seconds,
            organization?.value?.interval_format,
            organization?.value?.number_format
        );
    }

    return { money, duration };
}

/** Members left out of the totals (e.g. an intern), remembered in this browser */
export function useExcludedMembers() {
    const excluded = useStorage<string[]>('solidtime:dashboards:excluded-members', []);

    function toggle(memberId: string) {
        excluded.value = excluded.value.includes(memberId)
            ? excluded.value.filter((id) => id !== memberId)
            : [...excluded.value, memberId];
    }

    return { excluded, toggle };
}
