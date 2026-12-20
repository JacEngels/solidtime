<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useQuery } from '@tanstack/vue-query';
import { ComputerDesktopIcon, MagnifyingGlassIcon, XMarkIcon } from '@heroicons/vue/20/solid';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageTitle from '@/Components/Common/PageTitle.vue';
import DateRangeNavigator from '@/packages/ui/src/Input/DateRangeNavigator.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import { TimeEntryCreateModal, LoadingSpinner } from '@/packages/ui/src';
import { Tabs, TabsList, TabsTrigger } from '@/packages/ui/src/tabs';
import ActivityTimeline, {
    type TimelineEntry,
} from '@/packages/ui/src/Activity/ActivityTimeline.vue';
import ActivityGroupList from '@/packages/ui/src/Activity/ActivityGroupList.vue';
import {
    buildSegments,
    buildTimelineBlocks,
    clipSegments,
    filterGroups,
    groupSegments,
    mergeIntervals,
    mergeIntoSpans,
    totalSeconds,
    type ActivityGroup,
    type ActivityGroupKind,
    type Span,
} from '@/packages/ui/src/Activity/activityTimeline';
import {
    formatHumanReadableDuration,
    getDayJsInstance,
    getLocalizedDayJs,
} from '@/packages/ui/src/utils/time';
import { getUserTimezone } from '@/packages/ui/src/utils/settings';
import type {
    Client,
    CreateClientBody,
    CreateProjectBody,
    CreateTimeEntryBody,
    Project,
} from '@/packages/api/src';
import { useActivitiesQuery, useActivitySettingsQuery } from '@/utils/useActivity';
import {
    createCalendarQueryKey,
    fetchAllCalendarEntries,
} from '@/utils/useTimeEntriesCalendarQuery';
import { useTimeEntriesMutations } from '@/utils/useTimeEntriesMutations';
import { useProjectsQuery } from '@/utils/useProjectsQuery';
import { useTasksQuery } from '@/utils/useTasksQuery';
import { useClientsQuery } from '@/utils/useClientsQuery';
import { useTagsQuery } from '@/utils/useTagsQuery';
import { useTagsStore } from '@/utils/useTags';
import { useProjectsStore } from '@/utils/useProjects';
import { useClientsStore } from '@/utils/useClients';
import { getCurrentMembershipId, getCurrentOrganizationId } from '@/utils/useUser';
import { isAllowedToPerformPremiumAction } from '@/utils/billing';
import { getOrganizationCurrencyString } from '@/utils/money';
import { canCreateProjects } from '@/utils/permissions';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';

// Gaps up to this long between activity of a group still count as one block
const BLOCK_GAP_MS = 5 * 60_000;
// Gaps up to this long are bridged when highlighting a group in the timeline
const HIGHLIGHT_GAP_MS = 60_000;

const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);

// The shown day, as the start of that day in the user's timezone
const initialDate = new URLSearchParams(window.location.search).get('date');
const day = ref(
    (initialDate
        ? getDayJsInstance().tz(`${initialDate}T00:00:00`, getUserTimezone())
        : getLocalizedDayJs()
    ).startOf('day')
);
function utc(ms: number): string {
    return getDayJsInstance().utc(ms).format();
}

const dayStart = computed(() => day.value.valueOf());
const dayEnd = computed(() => day.value.add(1, 'day').valueOf());
// The API wants UTC without milliseconds (Y-m-d\TH:i:s\Z)
const startIso = computed(() => utc(dayStart.value));
const endIso = computed(() => utc(dayEnd.value));

const { settings } = useActivitySettingsQuery();
const { data: activityData, isLoading } = useActivitiesQuery(startIso, endIso);

const { data: timeEntryData } = useQuery({
    queryKey: computed(() =>
        createCalendarQueryKey(startIso.value, endIso.value, getCurrentOrganizationId())
    ),
    enabled: computed(() => !!getCurrentOrganizationId()),
    placeholderData: (previous) => previous,
    queryFn: () =>
        fetchAllCalendarEntries(
            getCurrentOrganizationId() || '',
            getCurrentMembershipId(),
            startIso.value,
            endIso.value
        ),
});

const { projects } = useProjectsQuery();
const { tasks } = useTasksQuery();
const { clients } = useClientsQuery();
const { tags } = useTagsQuery();

const idle = computed<Span[]>(() =>
    mergeIntervals(
        (activityData.value?.idle_periods ?? []).map((period) => [
            Date.parse(period.start),
            Date.parse(period.end),
        ])
    ).map(([start, end]) => ({ start, end }))
);

const segments = computed(() =>
    buildSegments(
        activityData.value?.activities ?? [],
        activityData.value?.idle_periods ?? [],
        dayStart.value,
        dayEnd.value
    )
);
const blocks = computed(() => buildTimelineBlocks(segments.value));

const entries = computed<TimelineEntry[]>(() =>
    (timeEntryData.value?.data ?? [])
        .map((entry) => {
            const project = projects.value.find((p) => p.id === entry.project_id);
            return {
                id: entry.id,
                start: Date.parse(entry.start),
                end: entry.end ? Date.parse(entry.end) : Date.now(),
                label: entry.description || project?.name || 'No description',
                color: project?.color ?? '#94a3b8',
            };
        })
        .filter((entry) => entry.end > dayStart.value && entry.start < dayEnd.value)
);

// Selection: a dragged range, a group (within the range, if any), or both
const range = ref<Span | null>(null);
const groupKind = ref<ActivityGroupKind>('app');
const selectedKey = ref<string | null>(null);
const search = ref('');

const scopeSegments = computed(() =>
    range.value ? clipSegments(segments.value, range.value) : segments.value
);
const allGroups = computed(() => groupSegments(scopeSegments.value, groupKind.value));
const groups = computed(() => filterGroups(allGroups.value, search.value));
const selectedGroup = computed<ActivityGroup | null>(
    () => allGroups.value.find((group) => group.key === selectedKey.value) ?? null
);
const highlighted = computed(() =>
    selectedGroup.value ? mergeIntoSpans(selectedGroup.value.segments, HIGHLIGHT_GAP_MS) : []
);

watch([day, groupKind], () => (selectedKey.value = null));
watch(day, () => (range.value = null));

function selectRange(span: Span) {
    range.value = span;
    selectedKey.value = null;
}

function clearSelection() {
    range.value = null;
    selectedKey.value = null;
}

function toggleGroup(group: ActivityGroup) {
    selectedKey.value = selectedKey.value === group.key ? null : group.key;
}

function onKeydown(event: KeyboardEvent) {
    if (event.key === 'Escape' && !showCreateModal.value) clearSelection();
}
onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));

// What a new time entry would cover
const MINUTE = 60_000;
function toMinutes(span: Span): Span {
    return {
        start: Math.floor(span.start / MINUTE) * MINUTE,
        end: Math.max(
            Math.ceil(span.end / MINUTE) * MINUTE,
            Math.floor(span.start / MINUTE) * MINUTE + MINUTE
        ),
    };
}

const entrySpans = computed<Span[]>(() => {
    if (selectedGroup.value) {
        return mergeIntoSpans(selectedGroup.value.segments, BLOCK_GAP_MS).map(toMinutes);
    }
    return range.value ? [toMinutes(range.value)] : [];
});
const splitPerBlock = ref(false);
const outerSpan = computed<Span | null>(() => {
    const spans = entrySpans.value;
    if (!spans.length) return null;
    return { start: spans[0]!.start, end: spans[spans.length - 1]!.end };
});
const selectionSeconds = computed(() =>
    selectedGroup.value ? selectedGroup.value.seconds : totalSeconds(scopeSegments.value)
);

const timeFormat = computed(() => organization.value?.time_format ?? null);
function clock(ms: number): string {
    const format = timeFormat.value === '12-hours' ? 'h:mm A' : 'HH:mm';
    return getLocalizedDayJs(new Date(ms).toISOString()).format(format);
}

// Creating time entries
const showCreateModal = ref(false);
const { createTimeEntry: createTimeEntryMutation } = useTimeEntriesMutations();

const modalDefaults = computed(() =>
    selectedGroup.value ? { description: selectedGroup.value.label } : null
);

const isSplit = computed(() => splitPerBlock.value && entrySpans.value.length > 1);
const splitNote = computed(() =>
    isSplit.value
        ? `Creates ${entrySpans.value.length} time entries: ` +
          entrySpans.value.map((span) => `${clock(span.start)}–${clock(span.end)}`).join(', ')
        : null
);

async function createTimeEntry(entry: Omit<CreateTimeEntryBody, 'member_id'>): Promise<void> {
    if (isSplit.value) {
        for (const span of entrySpans.value) {
            await createTimeEntryMutation({ ...entry, start: utc(span.start), end: utc(span.end) });
        }
    } else {
        await createTimeEntryMutation(entry);
    }
    clearSelection();
}

async function createTag(name: string) {
    return await useTagsStore().createTag(name);
}
async function createProject(project: CreateProjectBody): Promise<Project | undefined> {
    return await useProjectsStore().createProject(project);
}
async function createClient(body: CreateClientBody): Promise<Client | undefined> {
    return await useClientsStore().createClient(body);
}

// Navigation
const dayLabel = computed(() => day.value.format('ddd D MMM YYYY'));
const totalActive = computed(() => totalSeconds(segments.value));
const hasActivity = computed(() => segments.value.length > 0);

const emptyTexts: Record<ActivityGroupKind, string> = {
    app: 'No app activity.',
    website: 'No websites visited.',
    document: 'No documents or windows.',
};
</script>

<template>
    <AppLayout
        title="Activity"
        data-testid="activity_view"
        main-class="p-0 min-h-0 overflow-hidden">
        <div class="flex h-full flex-col">
            <div
                class="flex items-center justify-between border-b border-default-background-separator px-4 py-3 sm:px-6">
                <div class="flex items-center gap-4">
                    <PageTitle :icon="ComputerDesktopIcon" title="Activity" />
                    <span v-if="hasActivity" class="text-sm text-text-secondary">
                        {{ formatHumanReadableDuration(totalActive) }} active
                    </span>
                </div>
                <DateRangeNavigator
                    :label="dayLabel"
                    trigger-test-id="activity_day"
                    trigger-aria-label="today"
                    @previous="day = day.subtract(1, 'day')"
                    @next="day = day.add(1, 'day')"
                    @select="day = getLocalizedDayJs().startOf('day')" />
            </div>

            <div
                v-if="settings && !settings.enabled && !hasActivity && !isLoading"
                class="m-6 max-w-xl rounded-lg border border-card-border bg-card-background p-6"
                data-testid="activity_disabled">
                <h3 class="font-semibold text-text-primary">Activity tracking is off</h3>
                <p class="mt-2 text-sm text-text-secondary">
                    Turn it on in your profile, then connect the solidtime desktop app. It uploads
                    which apps, windows and websites you use, so you can turn your day into time
                    entries here. Only you can see your activity.
                </p>
                <Link
                    :href="route('profile.show') + '#activity-tracking'"
                    class="mt-4 inline-block text-sm font-medium text-accent-400 hover:underline">
                    Go to activity settings
                </Link>
            </div>

            <div v-else class="flex min-h-0 flex-1">
                <!-- Timeline -->
                <div class="relative flex min-w-0 flex-1 flex-col">
                    <div
                        class="flex border-b border-default-background-separator pl-14 text-xs font-medium text-text-tertiary">
                        <div class="flex-1 px-2 py-1.5">Activity</div>
                        <div class="flex-1 px-2 py-1.5">Time entries</div>
                    </div>
                    <div
                        v-if="isLoading"
                        class="absolute inset-0 z-10 flex items-center justify-center">
                        <LoadingSpinner />
                    </div>
                    <ActivityTimeline
                        class="min-h-0 flex-1"
                        :day-start="dayStart"
                        :day-end="dayEnd"
                        :blocks="blocks"
                        :idle="idle"
                        :entries="entries"
                        :range="range"
                        :highlighted="highlighted"
                        :time-format="timeFormat"
                        @select-range="selectRange"
                        @clear-range="clearSelection" />
                </div>

                <!-- Selection and groups -->
                <aside
                    class="flex w-80 shrink-0 flex-col border-l border-default-background-separator xl:w-96">
                    <div
                        class="border-b border-default-background-separator p-3"
                        data-testid="activity_selection">
                        <template v-if="outerSpan">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-medium text-text-primary">
                                        {{ selectedGroup ? selectedGroup.label : 'Selected range' }}
                                    </div>
                                    <div class="text-xs text-text-secondary">
                                        {{ clock(outerSpan.start) }}–{{ clock(outerSpan.end) }} ·
                                        {{ formatHumanReadableDuration(selectionSeconds) }} active
                                        <template v-if="entrySpans.length > 1">
                                            · {{ entrySpans.length }} blocks
                                        </template>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    class="text-text-tertiary hover:text-text-primary"
                                    aria-label="Clear selection"
                                    @click="clearSelection">
                                    <XMarkIcon class="h-4 w-4" />
                                </button>
                            </div>
                            <label
                                v-if="entrySpans.length > 1"
                                class="mt-2 flex items-center gap-2 text-xs text-text-secondary">
                                <input
                                    v-model="splitPerBlock"
                                    type="checkbox"
                                    data-testid="activity_split"
                                    class="rounded border-input-border" />
                                One time entry per block ({{ entrySpans.length }} entries)
                            </label>
                            <PrimaryButton
                                class="mt-3 w-full justify-center"
                                data-testid="activity_create_entry"
                                @click="showCreateModal = true">
                                {{
                                    isSplit
                                        ? `Create ${entrySpans.length} time entries`
                                        : 'Create time entry'
                                }}
                            </PrimaryButton>
                        </template>
                        <p v-else class="text-xs text-text-tertiary">
                            Drag over the timeline to select a range, or pick an app, website or
                            document below to create a time entry from it.
                        </p>
                    </div>

                    <div class="space-y-2 border-b border-default-background-separator p-3">
                        <Tabs v-model="groupKind">
                            <TabsList class="w-full">
                                <TabsTrigger value="app" class="flex-1">Apps</TabsTrigger>
                                <TabsTrigger value="website" class="flex-1">Websites</TabsTrigger>
                                <TabsTrigger value="document" class="flex-1">Documents</TabsTrigger>
                            </TabsList>
                        </Tabs>
                        <div class="relative">
                            <MagnifyingGlassIcon
                                class="pointer-events-none absolute left-2 top-1/2 h-4 w-4 -translate-y-1/2 text-text-tertiary" />
                            <TextInput
                                v-model="search"
                                size="sm"
                                class="w-full pl-7"
                                placeholder="Filter"
                                data-testid="activity_filter" />
                        </div>
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto">
                        <ActivityGroupList
                            :groups="groups"
                            :selected-key="selectedKey"
                            :empty-text="
                                hasActivity ? emptyTexts[groupKind] : 'No activity on this day.'
                            "
                            @select="toggleGroup" />
                    </div>
                </aside>
            </div>
        </div>

        <TimeEntryCreateModal
            v-model:show="showCreateModal"
            :enable-estimated-time="isAllowedToPerformPremiumAction()"
            :create-time-entry="createTimeEntry"
            :create-client="createClient"
            :create-project="createProject"
            :create-tag="createTag"
            :currency="getOrganizationCurrencyString()"
            :can-create-project="canCreateProjects()"
            :organization-billable-rate="organization?.billable_rate ?? null"
            :tags="tags"
            :projects="projects"
            :tasks="tasks"
            :clients="clients"
            :start="outerSpan ? utc(outerSpan.start) : undefined"
            :end="outerSpan ? utc(outerSpan.end) : undefined"
            :defaults="modalDefaults"
            :time-range-note="splitNote" />
    </AppLayout>
</template>
