import { defineStore } from 'pinia';
import { computed, ref, watch } from 'vue';
import { api } from '@/packages/api/src';
import type { TimeEntry } from '@/packages/api/src';
import dayjs, { Dayjs } from 'dayjs';
import utc from 'dayjs/plugin/utc';
import {
    getCurrentMembershipId,
    getCurrentOrganizationId,
    getCurrentUserId,
} from '@/utils/useUser';
import { useLocalStorage } from '@vueuse/core';
import { useNotificationsStore } from '@/utils/notification';
import { useQueryClient } from '@tanstack/vue-query';

dayjs.extend(utc);

const emptyTimeEntry = {
    id: '',
    description: '',
    user_id: '',
    start: '',
    end: null,
    duration: null,
    task_id: null,
    project_id: null,
    tags: [],
    billable: false,
    type: 'work',
    organization_id: '',
} as TimeEntry;

export type ResumeTimeEntryContext = {
    description: string | null;
    project_id: string | null;
    task_id: string | null;
    tags: string[];
    billable: boolean;
};

export type StopDetails = Pick<TimeEntry, 'description' | 'project_id' | 'task_id' | 'billable'>;

/**
 * A work timer can only be stopped with a project and a description (also enforced by the API).
 * Breaks can not have a project, so they can always be stopped.
 */
export function isMissingStopDetails(
    timeEntry: Pick<TimeEntry, 'type' | 'description' | 'project_id'>
): boolean {
    return timeEntry.type !== 'break' && (!timeEntry.project_id || !timeEntry.description?.trim());
}

/**
 * Time entries are loaded newest-first. Ignore scheduled entries so resuming after a break
 * always uses the latest work entry that has actually started.
 */
export function getLastWorkTimeEntry(
    timeEntries: TimeEntry[],
    currentTime: Dayjs = dayjs().utc()
): TimeEntry | null {
    return (
        timeEntries.find(
            (entry) => entry.type === 'work' && !dayjs(entry.start).utc().isAfter(currentTime)
        ) ?? null
    );
}

export const useCurrentTimeEntryStore = defineStore('currentTimeEntry', () => {
    const currentTimeEntry = ref<TimeEntry>({ ...emptyTimeEntry });
    const { handleApiRequestNotifications } = useNotificationsStore();
    const queryClient = useQueryClient();
    useLocalStorage('solidtime/current-time-entry', currentTimeEntry, {
        deep: true,
    });

    function $reset() {
        currentTimeEntry.value = { ...emptyTimeEntry };
    }

    // While the user is asked for the missing project/description (see StopTimerModal)
    const isRequestingStopDetails = ref(false);
    let resolveStopDetails: ((details: StopDetails | null) => void) | null = null;

    function answerStopDetails(details: StopDetails | null) {
        isRequestingStopDetails.value = false;
        resolveStopDetails?.(details);
        resolveStopDetails = null;
    }

    /**
     * Asks the user for the project and description if the running timer does not have them yet.
     * @returns the entered details (empty if nothing was missing), or null if the user cancelled
     * and the timer has to keep running
     */
    async function requestMissingStopDetails(): Promise<Partial<StopDetails> | null> {
        if (!isMissingStopDetails(currentTimeEntry.value)) {
            return {};
        }
        answerStopDetails(null);
        const timeEntryId = currentTimeEntry.value.id;
        const details = await new Promise<StopDetails | null>((resolve) => {
            resolveStopDetails = resolve;
            isRequestingStopDetails.value = true;
        });
        // The timer could have been stopped somewhere else in the meantime
        return currentTimeEntry.value.id === timeEntryId ? details : null;
    }

    const now = ref<null | Dayjs>(null);
    const interval = ref<ReturnType<typeof setInterval> | null>(null);

    function startLiveTimer() {
        stopLiveTimer();
        now.value = dayjs().utc();
        interval.value = setInterval(() => {
            now.value = dayjs().utc();
        }, 1000);
    }

    function stopLiveTimer() {
        if (interval.value !== null) {
            clearInterval(interval.value);
        }
    }

    async function fetchCurrentTimeEntry() {
        const organizationId = getCurrentOrganizationId();
        if (organizationId) {
            try {
                const timeEntriesResponse = await api.getMyActiveTimeEntry({});
                if (timeEntriesResponse?.data) {
                    currentTimeEntry.value = timeEntriesResponse.data;
                } else if (currentTimeEntry.value.id !== '') {
                    // No active time entry on server
                    // Only reset if we had a previously started timer (has an ID)
                    // Don't reset if user is preparing a new time entry (no ID yet)
                    currentTimeEntry.value = { ...emptyTimeEntry };
                }
            } catch {
                // API error (e.g., 404 when no active time entry)
                // Only reset if we had a previously started timer (has an ID)
                // Don't reset if user is preparing a new time entry (no ID yet)
                if (currentTimeEntry.value.id !== '') {
                    currentTimeEntry.value = { ...emptyTimeEntry };
                }
            }
        } else {
            throw new Error(
                'Failed to fetch current time entry because organization ID is missing.'
            );
        }
    }

    async function startTimer() {
        const organization = getCurrentOrganizationId();
        const membership = getCurrentMembershipId();
        if (organization && membership) {
            const startTime =
                currentTimeEntry.value.start !== ''
                    ? currentTimeEntry.value.start
                    : dayjs().utc().format();
            const response = await handleApiRequestNotifications(
                () =>
                    api.createTimeEntry(
                        {
                            member_id: membership,
                            start: startTime,
                            description: currentTimeEntry.value?.description,
                            project_id: currentTimeEntry.value?.project_id,
                            task_id: currentTimeEntry.value?.task_id,
                            billable: currentTimeEntry.value.billable,
                            type: currentTimeEntry.value?.type ?? 'work',
                            tags: currentTimeEntry.value?.tags,
                        },
                        { params: { organization: organization } }
                    ),
                'Timer started!'
            );
            if (response?.data) {
                currentTimeEntry.value = response.data;
            }
        } else {
            throw new Error(
                'Failed to fetch current time entry because organization ID is missing.'
            );
        }
    }

    /**
     * @returns false if the timer keeps running because the user did not enter the missing details
     */
    async function stopTimer(endTime?: string): Promise<boolean> {
        const user = getCurrentUserId();
        const organization = getCurrentOrganizationId();
        if (organization) {
            // Taken before asking for missing details, so filling them in does not count as work
            const currentDateTime = endTime ?? dayjs().utc().format();
            const details = await requestMissingStopDetails();
            if (details === null) {
                return false;
            }
            stopLiveTimer();
            await handleApiRequestNotifications(
                () =>
                    api.updateTimeEntry(
                        {
                            user_id: user,
                            start: currentTimeEntry.value.start,
                            end: currentDateTime,
                            // The update of a just typed description could still be in flight
                            description: currentTimeEntry.value.description,
                            ...details,
                        },
                        {
                            params: {
                                organization: organization,
                                timeEntry: currentTimeEntry.value.id,
                            },
                        }
                    ),
                'Timer stopped!'
            );
            $reset();
            return true;
        } else {
            throw new Error('Failed to stop current timer because organization ID is missing.');
        }
    }

    async function startBreak() {
        const organization = getCurrentOrganizationId();
        const membership = getCurrentMembershipId();
        if (!organization || !membership) {
            throw new Error('Failed to start break because organization ID is missing.');
        }
        // One timestamp for both the work end and the break start, so the entries touch exactly
        const switchTime = dayjs().utc().format();
        if (isActive.value && currentTimeEntry.value.type !== 'break') {
            if (!(await stopTimer(switchTime))) {
                return;
            }
        }
        startLiveTimer();
        const response = await handleApiRequestNotifications(
            () =>
                api.createTimeEntry(
                    {
                        member_id: membership,
                        start: switchTime,
                        billable: false,
                        type: 'break',
                    },
                    { params: { organization: organization } }
                ),
            'Break started!',
            'Your timer was stopped, but the break could not be started.'
        );
        if (response?.data) {
            currentTimeEntry.value = response.data;
        } else {
            stopLiveTimer();
        }
        queryClient.invalidateQueries({ queryKey: ['timeEntries'] });
        queryClient.invalidateQueries({ queryKey: ['goals'] });
    }

    async function resumeWorkAfterBreak(context: ResumeTimeEntryContext) {
        if (isActive.value && currentTimeEntry.value.type === 'break') {
            await stopTimer();
        }
        currentTimeEntry.value = {
            ...emptyTimeEntry,
            description: context.description ?? '',
            project_id: context.project_id,
            task_id: context.task_id,
            tags: context.tags ?? [],
            billable: context.billable,
        };
        startLiveTimer();
        await startTimer();
        queryClient.invalidateQueries({ queryKey: ['timeEntries'] });
        queryClient.invalidateQueries({ queryKey: ['goals'] });
    }

    async function updateTimer() {
        const user = getCurrentUserId();
        const end = currentTimeEntry.value.end;
        if (end !== null && isMissingStopDetails(currentTimeEntry.value)) {
            // Setting an end stops the timer. Keep it running until the details are complete.
            currentTimeEntry.value.end = null;
            const details = await requestMissingStopDetails();
            if (details === null) {
                await fetchCurrentTimeEntry();
                return;
            }
            Object.assign(currentTimeEntry.value, details, { end });
        }
        const organization = getCurrentOrganizationId();
        if (organization) {
            const response = await handleApiRequestNotifications(
                () =>
                    api.updateTimeEntry(
                        {
                            description: currentTimeEntry.value.description,
                            user_id: user,
                            project_id: currentTimeEntry.value.project_id,
                            task_id: currentTimeEntry.value.task_id,
                            start: currentTimeEntry.value.start,
                            billable: currentTimeEntry.value.billable,
                            end: currentTimeEntry.value.end,
                            tags: currentTimeEntry.value.tags,
                        },
                        {
                            params: {
                                organization: organization,
                                timeEntry: currentTimeEntry.value.id,
                            },
                        }
                    ),
                'Time entry updated!'
            );
            if (response?.data) {
                if (response.data.end === null) {
                    currentTimeEntry.value = response.data;
                } else {
                    $reset();
                    stopLiveTimer();
                }
            }
            queryClient.invalidateQueries({ queryKey: ['goals'] });
        } else {
            throw new Error(
                'Failed to fetch current time entry because organization ID is missing.'
            );
        }
    }

    const isActive = computed(() => {
        if (currentTimeEntry.value) {
            return (
                currentTimeEntry.value.start !== '' &&
                currentTimeEntry.value.start !== null &&
                currentTimeEntry.value.end === null
            );
        }
        return false;
    });

    const isOnBreak = computed(() => {
        return isActive.value && currentTimeEntry.value.type === 'break';
    });

    watch(
        isActive,
        (active) => {
            if (active) {
                startLiveTimer();
            } else {
                stopLiveTimer();
            }
        },
        { immediate: true }
    );

    /**
     * @returns false if the timer was not stopped because the user cancelled
     */
    async function setActiveState(newState: boolean): Promise<boolean> {
        if (newState) {
            startLiveTimer();
            await startTimer();
        } else {
            if (!(await stopTimer())) {
                return false;
            }
        }
        queryClient.invalidateQueries({ queryKey: ['timeEntries'] });
        queryClient.invalidateQueries({ queryKey: ['goals'] });
        return true;
    }

    return {
        isRequestingStopDetails,
        answerStopDetails,
        currentTimeEntry,
        fetchCurrentTimeEntry,
        updateTimer,
        isActive,
        isOnBreak,
        startBreak,
        resumeWorkAfterBreak,
        startLiveTimer,
        stopLiveTimer,
        now,
        setActiveState,
        $reset,
    };
});
