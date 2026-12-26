import { mount, flushPromises } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import { ref } from 'vue';
import type { TimeEntry } from '@/packages/api/src';
import { useCurrentTimeEntryStore } from '@/utils/useCurrentTimeEntry';
import StopTimerModal from './StopTimerModal.vue';
import TimeTrackerProjectTaskDropdown from '@/packages/ui/src/TimeTracker/TimeTrackerProjectTaskDropdown.vue';

const api = vi.hoisted(() => ({
    updateTimeEntry: vi.fn(),
    createTimeEntry: vi.fn(),
    getMyActiveTimeEntry: vi.fn(),
}));

vi.mock('@/packages/api/src', () => ({ api }));
vi.mock('@/utils/notification', () => ({
    useNotificationsStore: () => ({
        handleApiRequestNotifications: (request: () => Promise<unknown>) => request(),
    }),
}));
vi.mock('@/utils/useUser', () => ({
    getCurrentOrganizationId: () => 'org-1',
    getCurrentMembershipId: () => 'member-1',
    getCurrentUserId: () => 'user-1',
}));
vi.mock('@/utils/useOrganizationQuery', () => ({
    useOrganizationQuery: () => ({ organization: ref(null) }),
}));
vi.mock('@/utils/useProjectsQuery', () => ({
    useProjectsQuery: () => ({ projects: ref([{ id: 'p-1', name: 'P', is_billable: true }]) }),
}));
vi.mock('@/utils/useTasksQuery', () => ({ useTasksQuery: () => ({ tasks: ref([]) }) }));
vi.mock('@/utils/useClientsQuery', () => ({ useClientsQuery: () => ({ clients: ref([]) }) }));
vi.mock('@/utils/useProjects', () => ({ useProjectsStore: vi.fn() }));
vi.mock('@/utils/useClients', () => ({ useClientsStore: vi.fn() }));
vi.mock('@/utils/money', () => ({ getOrganizationCurrencyString: () => 'EUR' }));
vi.mock('@/utils/billing', () => ({ isAllowedToPerformPremiumAction: () => false }));
vi.mock('@/utils/permissions', () => ({ canCreateProjects: () => false }));

function running(overrides: Partial<TimeEntry> = {}): TimeEntry {
    return {
        id: 'te-1',
        description: '',
        start: '2026-07-14T09:00:00Z',
        end: null,
        duration: null,
        project_id: null,
        task_id: null,
        organization_id: 'org-1',
        user_id: 'user-1',
        tags: [],
        billable: false,
        type: 'work',
        ...overrides,
    } as TimeEntry;
}

function setup(timeEntry: TimeEntry) {
    const pinia = createPinia();
    setActivePinia(pinia);
    const wrapper = mount(StopTimerModal, {
        global: {
            plugins: [pinia, [VueQueryPlugin, { queryClient: new QueryClient() }]],
            stubs: {
                DialogModal: {
                    props: ['show'],
                    template:
                        '<div v-if="show"><slot name="content" /><slot name="footer" /></div>',
                },
                TimeTrackerProjectTaskDropdown: true,
            },
        },
    });
    const store = useCurrentTimeEntryStore();
    store.currentTimeEntry = timeEntry;
    const button = (text: string) => wrapper.findAll('button').find((b) => b.text() === text)!;
    return { wrapper, store, button };
}

describe('stopping a timer', () => {
    beforeEach(() => {
        localStorage.clear();
        vi.resetAllMocks();
        api.updateTimeEntry.mockResolvedValue({ data: {} });
    });

    it('asks for the missing details and stops with them', async () => {
        const { wrapper, store, button } = setup(running());

        const stopped = store.setActiveState(false);
        await flushPromises();
        expect(api.updateTimeEntry).not.toHaveBeenCalled();
        expect(button('Stop timer').attributes('disabled')).toBeDefined();

        await wrapper.find('input').setValue('Work');
        expect(button('Stop timer').attributes('disabled')).toBeDefined();
        wrapper.findComponent(TimeTrackerProjectTaskDropdown).vm.$emit('update:project', 'p-1');
        await flushPromises();
        await button('Stop timer').trigger('click');

        expect(await stopped).toBe(true);
        expect(api.updateTimeEntry.mock.calls[0]![0]).toMatchObject({
            description: 'Work',
            project_id: 'p-1',
            billable: true,
            end: expect.any(String),
        });
        expect(store.isActive).toBe(false);
    });

    it('keeps the timer running when the user cancels', async () => {
        const { store, button } = setup(running({ description: 'Work' }));

        const stopped = store.setActiveState(false);
        await flushPromises();
        await button('Keep running').trigger('click');

        expect(await stopped).toBe(false);
        expect(api.updateTimeEntry).not.toHaveBeenCalled();
        expect(store.isActive).toBe(true);
    });

    it('does not start a break when the user cancels', async () => {
        const { store, button } = setup(running());

        const started = store.startBreak();
        await flushPromises();
        await button('Keep running').trigger('click');
        await started;

        expect(api.createTimeEntry).not.toHaveBeenCalled();
        expect(store.currentTimeEntry.type).toBe('work');
    });

    it('asks for the missing details when an end time is set', async () => {
        const { store, button } = setup(running({ end: '2026-07-14T10:00:00Z' }));
        api.getMyActiveTimeEntry.mockResolvedValue({ data: running() });

        const updated = store.updateTimer();
        await flushPromises();
        expect(store.isActive).toBe(true);
        await button('Keep running').trigger('click');
        await updated;

        expect(api.updateTimeEntry).not.toHaveBeenCalled();
        expect(store.isActive).toBe(true);
    });

    it('stops complete timers and breaks directly', async () => {
        for (const entry of [
            running({ description: 'Work', project_id: 'p-1' }),
            running({ type: 'break' }),
        ]) {
            const { store } = setup(entry);
            expect(await store.setActiveState(false)).toBe(true);
            expect(store.isRequestingStopDetails).toBe(false);
        }
        expect(api.updateTimeEntry).toHaveBeenCalledTimes(2);
    });
});
